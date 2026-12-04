<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The pharmacy's rules and data access. Same shape as the POS service: plain SQL, one method per
 * action the API exposes, and every rule that protects stock or money lives here rather than in a
 * controller.
 *
 * Money is integer piasters. Quantities are whole units. Timestamps are local wall-clock strings
 * in the app timezone (Africa/Cairo), so a day report is a date prefix.
 */
class Pharmacy
{
    /** permission => roles allowed */
    public const PERMS = [
        'sell' => ['admin', 'pharmacist', 'cashier'],
        'return_customer' => ['admin', 'pharmacist', 'cashier'],
        'return_supplier' => ['admin', 'pharmacist'],
        'purchase' => ['admin', 'pharmacist'],
        'drugs_edit' => ['admin', 'pharmacist'],
        'adjust' => ['admin', 'pharmacist'],
        'reports' => ['admin', 'pharmacist'],
        'users' => ['admin'],
        'customers_edit' => ['admin', 'pharmacist'],
        'suppliers_edit' => ['admin', 'pharmacist'],
    ];

    public const ROLES = ['admin', 'pharmacist', 'cashier'];

    /** The roles that may see cost and profit, and change a price away from the official one. */
    public const COST_ROLES = ['admin', 'pharmacist'];

    /** Default discount limit for everyone below admin, until the admin sets another one. */
    public const DEFAULT_MAX_DISCOUNT_PCT = 10;

    public const MOVEMENT_TYPES = ['purchase', 'sale', 'customer_return', 'supplier_return', 'adjustment'];

    /** Loyalty: one point for every 10 EGP paid, and a point is worth 25 piasters when redeemed. */
    public const POINTS_PER_EGP = 10;
    public const POINT_VALUE_CENTS = 25;

    public static function now(): string
    {
        return now()->format('Y-m-d H:i:s');
    }

    /** The clock on the wall: what the pharmacy reads, and where its day and shift end. */
    public static function tz(): \DateTimeZone
    {
        if (self::$tz instanceof \DateTimeZone) return self::$tz;
        $name = (string) (DB::selectOne("SELECT value FROM ph_settings WHERE key='timezone'")->value ?? '');
        if ($name === '' || !in_array($name, \DateTimeZone::listIdentifiers(), true)) $name = 'Africa/Cairo';

        return self::$tz = new \DateTimeZone($name);
    }

    /** The setting changed (or a test starts over): forget the clock we were using. */
    public static function resetTz(): void
    {
        self::$tz = null;
    }

    /** A stored UTC wall clock as the clock on the wall. */
    public static function toLocal(?string $utc): ?string
    {
        if ($utc === null || $utc === '') return $utc;
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($utc, 0, 19), new \DateTimeZone('UTC'));
        if (!$d) return $utc;

        return $d->setTimezone(self::tz())->format('Y-m-d H:i:s');
    }

    /** The clock on the wall back to the UTC string we store. */
    public static function toUtc(?string $local): ?string
    {
        if ($local === null || $local === '') return $local;
        $d = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', substr($local, 0, 19), self::tz());
        if (!$d) return $local;

        return $d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** The day as the pharmacy counts it, not as the server does. */
    public static function today(): string
    {
        return (new \DateTimeImmutable('now', self::tz()))->format('Y-m-d');
    }

    /** A local calendar day as the stored UTC window [start, end), so a day's sales land on that day. */
    public static function dayBounds(string $localDay): array
    {
        $from = new \DateTimeImmutable($localDay . ' 00:00:00', self::tz());
        $to = $from->modify('+1 day');
        $utc = new \DateTimeZone('UTC');

        return [$from->setTimezone($utc)->format('Y-m-d H:i:s'), $to->setTimezone($utc)->format('Y-m-d H:i:s')];
    }

    /** Decimal text ("12.5", "1,250.00") into integer piasters, without ever touching a float. */
    public static function money($value): int
    {
        if (is_int($value)) {
            $text = (string) $value;
        } elseif (is_float($value)) {
            $text = number_format($value, 2, '.', '');
        } else {
            $text = trim((string) $value);
        }
        if ($text === '') return 0;
        $text = str_replace([',', ' ', '٫'], ['', '', '.'], $text);
        if (!preg_match('/^(-)?(\d+)(?:\.(\d{1,9}))?$/', $text, $m)) {
            throw new PharmacyException('المبلغ مش صحيح: ' . $value, 422);
        }
        $sign = ($m[1] ?? '') === '-' ? -1 : 1;
        $frac = (int) substr(str_pad($m[3] ?? '', 2, '0'), 0, 2);

        return $sign * ((int) $m[2] * 100 + $frac);
    }

    /** What a fresh install starts with. Anything saved in ph_settings wins over these. */
    private static ?\DateTimeZone $tz = null;

    public const SETTING_DEFAULTS = [
        'near_expiry_days' => '90',
        'max_discount_pct' => '10',
        'pharmacy_name' => 'الصيدلية',
        'pharmacy_address' => '',
        'pharmacy_phone' => '',
        'receipt_footer' => 'شكرًا لزيارتكم',
        'low_stock_days' => '14',
        'shift_max_hours' => '12',
        'shift_count_cash' => '1',
        // Rows are stored as UTC wall clocks; this is the clock people read and the day boundary they work to.
        'timezone' => 'Africa/Cairo',
        // What a tax invoice needs from the seller, and the rate it charges. Medicines are usually exempt.
        'tax_id' => '',
        'commercial_register' => '',
        'vat_pct' => '0',
    ];

    public function settings(): array
    {
        $out = self::SETTING_DEFAULTS;
        foreach (DB::select('SELECT key, value FROM ph_settings') as $r) {
            $out[$r->key] = (string) $r->value;
        }

        return $out;
    }

    public function settingsSave(array $b, array $me = []): array
    {
        $changes = [];
        if (array_key_exists('timezone', $b)) {
            $name = trim((string) $b['timezone']);
            if (!in_array($name, \DateTimeZone::listIdentifiers(), true)) {
                throw new PharmacyException('التوقيت مش معروف', 422);
            }
            $this->setSetting('timezone', $name);
            self::resetTz();
            $changes[] = 'timezone=' . $name;
        }
        if (array_key_exists('near_expiry_days', $b)) {
            $d = (int) $b['near_expiry_days'];
            if ($d < 1 || $d > 730) throw new PharmacyException('أيام قرب الانتهاء لازم تكون من ١ لـ٧٣٠', 422);
            $this->setSetting('near_expiry_days', (string) $d);
            $changes[] = 'near_expiry_days=' . $d;
        }
        if (array_key_exists('max_discount_pct', $b)) {
            $raw = trim((string) $b['max_discount_pct']);
            if ($raw === '' || !preg_match('/^\d{1,3}$/', $raw) || (int) $raw > 100) {
                throw new PharmacyException('أقصى خصم لازم يكون من ٠ لـ١٠٠', 422);
            }
            $this->setSetting('max_discount_pct', (string) (int) $raw);
            $changes[] = 'max_discount_pct=' . (int) $raw;
        }
        foreach (['tax_id' => 30, 'commercial_register' => 30] as $key => $max) {
            if (!array_key_exists($key, $b)) continue;
            $v = trim((string) $b[$key]);
            if (mb_strlen($v) > $max) throw new PharmacyException($key . ' is too long (max ' . $max . ')', 422);
            if ($v !== '' && !preg_match('/^[0-9A-Za-z\-\/]{3,30}$/', $v)) {
                throw new PharmacyException($key . ' must be digits and letters only', 422);
            }
            $this->setSetting($key, $v);
            $changes[] = $key . '=' . $v;
        }
        if (array_key_exists('vat_pct', $b)) {
            $raw = trim((string) $b['vat_pct']);
            if ($raw === '' || !preg_match('/^\d{1,3}$/', $raw) || (int) $raw > 100) {
                throw new PharmacyException('نسبة الضريبة لازم تكون من ٠ لـ١٠٠', 422);
            }
            $this->setSetting('vat_pct', (string) (int) $raw);
            $changes[] = 'vat_pct=' . (int) $raw;
        }
        // What goes on the head and the foot of every printed slip.
        foreach (['pharmacy_name' => 80, 'pharmacy_address' => 160, 'pharmacy_phone' => 40, 'receipt_footer' => 200] as $key => $max) {
            if (!array_key_exists($key, $b)) continue;
            $v = trim((string) $b[$key]);
            if (mb_strlen($v) > $max) throw new PharmacyException($key . ' is too long (max ' . $max . ')', 422);
            if ($key === 'pharmacy_name' && $v === '') throw new PharmacyException('اسم الصيدلية مطلوب', 422);
            $this->setSetting($key, $v);
            $changes[] = $key . '=' . $v;
        }
        if (array_key_exists('low_stock_days', $b)) {
            $d = (int) $b['low_stock_days'];
            if ($d < 0 || $d > 180) throw new PharmacyException('أيام المخزون الواطي لازم تكون من ٠ لـ١٨٠', 422);
            $this->setSetting('low_stock_days', (string) $d);
            $changes[] = 'low_stock_days=' . $d;
        }
        if (array_key_exists('shift_max_hours', $b)) {
            $h = (int) $b['shift_max_hours'];
            if ($h < 1 || $h > 48) throw new PharmacyException('أقصى مدة وردية لازم تكون من ١ لـ٤٨ ساعة', 422);
            $this->setSetting('shift_max_hours', (string) $h);
            $changes[] = 'shift_max_hours=' . $h;
        }
        if (array_key_exists('shift_count_cash', $b)) {
            $on = ((int) $b['shift_count_cash']) ? '1' : '0';
            $this->setSetting('shift_count_cash', $on);
            $changes[] = 'shift_count_cash=' . $on;
        }
        if ($changes) {
            $this->audit(isset($me['id']) ? (int) $me['id'] : null, 'settings', implode(' ', $changes));
        }

        return $this->settings();
    }

    private function setSetting(string $key, string $value): void
    {
        if (DB::selectOne('SELECT key FROM ph_settings WHERE key=?', [$key])) {
            DB::update('UPDATE ph_settings SET value=? WHERE key=?', [$value, $key]);
        } else {
            DB::insert('INSERT INTO ph_settings(key,value) VALUES(?,?)', [$key, $value]);
        }
    }

    public function can(array $user, string $perm): bool
    {
        return in_array($user['role'], self::PERMS[$perm] ?? [], true);
    }

    /** Cost and profit are for the owner and the pharmacist. A cashier never sees them. */
    public function seesCost(array $user): bool
    {
        return in_array($user['role'] ?? '', self::COST_ROLES, true);
    }

    /** The admin's discount limit, in basis points (10% = 1000). */
    public function maxDiscountBp(): int
    {
        $pct = (int) ($this->settings()['max_discount_pct'] ?? self::DEFAULT_MAX_DISCOUNT_PCT);

        return max(0, min(100, $pct)) * 100;
    }

    /**
     * The official selling prices of one drug: the box, and the strip when the box holds more
     * than one. A cashier may sell at these and nothing else.
     */
    public function officialPrices(array $drug): array
    {
        $prices = [(int) $drug['price']];
        $spb = (int) ($drug['strips_per_box'] ?? 0);
        if ($spb > 1) $prices[] = intdiv((int) $drug['price'] + intdiv($spb, 2), $spb);

        return array_values(array_unique($prices));
    }

    /** "10" for 1000 basis points, "12.5" for 1250: a percentage as people read it. */
    public static function pct(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.') ?: '0';
    }

    /** Remove every money figure a cashier is not allowed to see. */
    public static function withoutCost(array $row): array
    {
        unset($row['unit_cost'], $row['cost_price'], $row['cost_value'], $row['cost'], $row['profit'],
            $row['margin_pct'], $row['profit_cents'], $row['cost_cents']);

        return $row;
    }

    // ---------------------------------------------------------------- users

    public function authenticate(string $username, string $password): ?array
    {
        if ($username === '' || $password === '') return null;
        $u = DB::selectOne('SELECT * FROM ph_users WHERE username=? AND active=1', [$username]);
        if (!$u || !password_verify($password, $u->password_hash)) return null;

        return (array) $u;
    }

    public function publicUser(array $u): array
    {
        return ['id' => (int) $u['id'], 'username' => $u['username'], 'full_name' => $u['full_name'], 'role' => $u['role']];
    }

    public function users(): array
    {
        return array_map(fn ($r) => ['id' => (int) $r->id, 'username' => $r->username, 'full_name' => $r->full_name,
            'role' => $r->role, 'active' => (int) $r->active, 'at' => self::toLocal($r->at)], DB::select('SELECT * FROM ph_users ORDER BY id'));
    }

    public function userSave(array $b, array $me): array
    {
        $id = (int) ($b['id'] ?? 0);
        $username = trim((string) ($b['username'] ?? ''));
        $role = (string) ($b['role'] ?? '');
        $fullName = trim((string) ($b['full_name'] ?? ''));
        $password = (string) ($b['password'] ?? '');
        $active = array_key_exists('active', $b) ? ((int) $b['active'] ? 1 : 0) : 1;
        if (!in_array($role, self::ROLES, true)) throw new PharmacyException('الدور مش معروف', 422);

        if ($id) {
            $u = DB::selectOne('SELECT * FROM ph_users WHERE id=?', [$id]);
            if (!$u) throw new PharmacyException('المستخدم مش موجود', 404);
            if ($username === '') throw new PharmacyException('اسم المستخدم مطلوب', 422);
            $other = DB::selectOne('SELECT id FROM ph_users WHERE username=? AND id<>?', [$username, $id]);
            if ($other) throw new PharmacyException('اسم المستخدم موجود بالفعل', 409);
            if ($u->role === 'admin' && $role !== 'admin' && $this->activeAdmins() <= 1) {
                throw new PharmacyException('ده آخر مدير شغال: اعمل مدير تاني الأول', 409);
            }
            DB::update('UPDATE ph_users SET username=?, full_name=?, role=?, active=? WHERE id=?',
                [$username, $fullName, $role, $active, $id]);
            if ($password !== '') {
                $this->setPassword($id, $password);
            }
            $this->audit(isset($me['id']) ? (int) $me['id'] : null, 'user_edit', sprintf(
                '%s role %s -> %s active=%d%s', $username, $u->role, $role, $active,
                $password !== '' ? ' password_reset' : ''));

            return ['id' => $id];
        }

        if ($username === '' || mb_strlen($username) < 3) throw new PharmacyException('اسم المستخدم لازم ٣ حروف على الأقل', 422);
        if (DB::selectOne('SELECT id FROM ph_users WHERE username=?', [$username])) {
            throw new PharmacyException('اسم المستخدم موجود بالفعل', 409);
        }
        $this->setPassword(0, $password, $username, $fullName, $role);
        $newId = (int) DB::getPdo()->lastInsertId();
        $this->audit(isset($me['id']) ? (int) $me['id'] : null, 'user_add', sprintf('%s role=%s', $username, $role));

        return ['id' => $newId];
    }

    private function activeAdmins(): int
    {
        return (int) DB::selectOne("SELECT COUNT(*) c FROM ph_users WHERE role='admin' AND active=1")->c;
    }

    public function changePassword(array $me, string $current, string $password): array
    {
        $u = DB::selectOne('SELECT * FROM ph_users WHERE id=?', [$me['id']]);
        if (!$u || !password_verify($current, $u->password_hash)) throw new PharmacyException('كلمة السر الحالية غلط', 422);
        $this->setPassword((int) $me['id'], $password);

        return ['ok' => true];
    }

    private function setPassword(int $id, string $password, string $username = '', string $fullName = '', string $role = ''): void
    {
        if (mb_strlen($password) < 8) throw new PharmacyException('كلمة السر لازم ٨ حروف على الأقل', 422);
        $hash = password_hash($password, PASSWORD_DEFAULT);
        if ($id) {
            DB::update('UPDATE ph_users SET password_hash=? WHERE id=?', [$hash, $id]);

            return;
        }
        DB::insert('INSERT INTO ph_users(username,full_name,password_hash,role,active,at) VALUES(?,?,?,?,1,?)',
            [$username, $fullName, $hash, $role, self::now()]);
    }

    public function createFirstAdmin(string $username, string $password): ?int
    {
        if ((int) DB::selectOne('SELECT COUNT(*) c FROM ph_users')->c > 0) return null;
        $this->setPassword(0, $password, $username, 'Administrator', 'admin');

        return (int) DB::getPdo()->lastInsertId();
    }

    public function audit(?int $userId, string $action, string $detail = ''): void
    {
        DB::insert('INSERT INTO audit_log(at,user_id,action,detail) VALUES(?,?,?,?)',
            [self::now(), $userId, $action, mb_substr($detail, 0, 255)]);
    }

    // -------------------------------------------------------------- catalog

    /** Search by name (Arabic or English), active ingredient, or barcode. Falls back to a loose key. */
    public function search(string $q = '', int $limit = 30, int $offset = 0): array
    {
        $limit = max(1, min($limit, 100));
        $offset = max(0, $offset);
        $rows = $this->searchRows($q, $limit, $offset, false);
        if (!$rows && $q !== '') {
            $rows = $this->searchRows($q, $limit, $offset, true);
        }

        return $rows;
    }

    private function searchRows(string $q, int $limit, int $offset, bool $loose): array
    {
        $sql = 'SELECT drugs.*, COALESCE((SELECT SUM(b.qty_on_hand) FROM batches b WHERE b.drug_id=drugs.id),0) qty FROM drugs WHERE active=1';
        $args = [];
        $terms = $q === '' ? [] : explode(' ', $loose ? Arabic::skeleton($q) : Arabic::key($q));
        foreach ($terms as $term) {
            if ($term === '') continue;
            $col = $loose ? 'skeleton' : 'search_key';
            $sql .= " AND ({$col} LIKE ? OR barcode = ?)";
            $args[] = '%' . $term . '%';
            $args[] = $term;
        }
        $sql .= ' ORDER BY name_en LIMIT ' . $limit . ' OFFSET ' . $offset;

        return array_map([$this, 'drugOut'], DB::select($sql, $args));
    }

    public function drugOut(object $r): array
    {
        return ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
            'active_ingredient' => $r->active_ingredient, 'manufacturer' => $r->manufacturer,
            'barcode' => $r->barcode, 'price' => (int) $r->price_cents, 'min_stock' => (int) $r->min_stock,
            'strips_per_box' => $r->strips_per_box === null ? null : (int) $r->strips_per_box,
            'form' => $r->dosage_form ?? null, 'pack_size' => $r->pack_size === null ? null : (int) $r->pack_size,
            'pack_unit' => $r->pack_unit ?? null, 'strength' => $r->strength ?? null,
            'route' => $r->route ?? null, 'release_type' => $r->release_type ?? null,
            'spec_verified' => ($r->spec_verified_at ?? null) !== null,
            'spec_verified_at' => $r->spec_verified_at ?? null,
            'controlled' => (int) ($r->controlled ?? 0),
            'qty' => isset($r->qty) ? (int) $r->qty : null,
            'active' => (int) $r->active];
    }

    public function drug(int $id): array
    {
        $r = DB::selectOne('SELECT * FROM drugs WHERE id=?', [$id]);
        if (!$r) throw new PharmacyException('الصنف مش موجود', 404);
        $out = $this->drugOut($r);
        $out['spec_proposal'] = $this->specProposal($out);

        return $out;
    }

    /**
     * What the item name suggests for the four specs. A starting point for the pharmacist to confirm,
     * never a fact: nothing here qualifies a match until a person saves it.
     */
    public function specProposal(array $drug): array
    {
        $name = (string) ($drug['name_en'] ?? '');
        $parsed = DrugName::parse($name);
        $form = trim((string) ($drug['form'] ?? '') ?: (string) ($parsed['dosage_form'] ?? ''));
        $strength = trim((string) ($drug['strength'] ?? '') ?: (string) ($parsed['strength'] ?? ''));
        $route = self::routeForForm($form);
        $release = self::releaseFromName($name);

        return ['strength' => $strength, 'form' => $form, 'route' => $route, 'release_type' => $release,
            'complete' => $strength !== '' && $form !== '' && $route !== '' && $release !== ''];
    }

    /** The route a form settles, and nothing where the form does not settle it. */
    private static function routeForForm(string $form): string
    {
        $map = ['tab' => 'oral', 'cap' => 'oral', 'syrup' => 'oral', 'susp' => 'oral', 'sachet' => 'oral',
            'powder' => 'oral', 'sol' => 'oral', 'granules' => 'oral',
            'cream' => 'topical', 'oint' => 'topical', 'gel' => 'topical', 'lotion' => 'topical',
            'shampoo' => 'topical', 'soap' => 'topical',
            'inj' => 'injection', 'amp' => 'injection', 'vial' => 'injection',
            'supp' => 'rectal', 'inhaler' => 'inhaled'];

        return $map[mb_strtolower(trim($form))] ?? '';
    }

    /** A slow-release name is a different medicine from the plain one, so it is read from the name. */
    private static function releaseFromName(string $name): string
    {
        // "E.C. TABS" and "EC TABS" are the same thing, so the dots go before the check.
        $n = str_replace(['.', '-'], '', mb_strtoupper($name));
        if (preg_match('/\b(SR|XR|CR|ER|MR|RETARD|SUSTAINED|EXTENDED)\b/', $n)) return 'extended';
        if (preg_match('/\b(EC|ENTERIC|DELAYED)\b/', $n)) return 'delayed';

        return 'immediate';
    }

    /** The drugs actually on the shelf whose specs nobody confirmed, with what their name suggests. */
    public function specReview(int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));
        $where = "d.active=1 AND d.spec_verified_at IS NULL
                  AND EXISTS (SELECT 1 FROM batches b WHERE b.drug_id=d.id AND b.qty_on_hand>0)";
        $rows = DB::select("SELECT d.id, d.name_en, d.name_ar, d.strength, d.dosage_form,
                COALESCE((SELECT SUM(b.qty_on_hand) FROM batches b WHERE b.drug_id=d.id),0) qty
            FROM drugs d WHERE " . $where . " ORDER BY qty DESC, d.name_en LIMIT " . $limit);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar, 'qty' => (int) $r->qty,
                'proposal' => $this->specProposal(['name_en' => $r->name_en, 'form' => $r->dosage_form,
                    'strength' => $r->strength])];
        }
        $total = (int) DB::selectOne('SELECT COUNT(*) c FROM drugs d WHERE ' . $where)->c;

        return ['rows' => $out, 'total' => $total, 'shown' => count($out),
            'ready' => count(array_filter($out, fn ($x) => $x['proposal']['complete']))];
    }

    /** Confirm the proposals the pharmacist approved. An incomplete proposal is never confirmed. */
    public function specApply(array $b, array $me): array
    {
        $ids = array_values(array_filter(array_map('intval', (array) ($b['ids'] ?? []))));
        if (!$ids) $ids = array_column($this->specReview(200)['rows'], 'id');
        $done = 0;
        $skipped = 0;
        foreach ($ids as $id) {
            $r = DB::selectOne('SELECT id, name_en, strength, dosage_form FROM drugs WHERE id=?', [$id]);
            if (!$r) { $skipped++; continue; }
            $p = $this->specProposal(['name_en' => $r->name_en, 'form' => $r->dosage_form, 'strength' => $r->strength]);
            if (!$p['complete']) { $skipped++; continue; }
            DB::update('UPDATE drugs SET strength=?, dosage_form=?, route=?, release_type=?, spec_verified_at=?, spec_verified_by=? WHERE id=?',
                [$p['strength'], $p['form'], $p['route'], $p['release_type'], self::now(), (int) $me['id'], (int) $r->id]);
            $done++;
        }
        $this->audit((int) $me['id'], 'spec_apply', $done . ' confirmed from the name, ' . $skipped . ' skipped');

        return ['confirmed' => $done, 'skipped' => $skipped];
    }

    /** Keep the price in the history, so "why is this 30 pounds now?" has an answer. */
    public function recordPrice(int $drugId, int $price, array $me, string $note = ''): void
    {
        DB::insert('INSERT INTO drug_prices(drug_id,price_cents,user_id,note,at) VALUES(?,?,?,?,?)',
            [$drugId, $price, isset($me['id']) ? (int) $me['id'] : null, mb_substr($note, 0, 120), self::now()]);
    }

    /** What this drug has cost the customer over time, newest first. */
    public function priceHistory(int $drugId): array
    {
        $this->drug($drugId);

        return array_map(fn ($r) => ['price' => (int) $r->price_cents, 'at' => self::toLocal($r->at), 'note' => $r->note,
            'by' => $r->full_name], DB::select('SELECT p.*, u.full_name FROM drug_prices p
                LEFT JOIN ph_users u ON u.id=p.user_id WHERE p.drug_id=? ORDER BY p.id DESC LIMIT 30', [$drugId]));
    }

    /** One spelling for a spec value, so "500 MG" and "500mg" are the same thing. */
    private static function specKey(?string $v): string
    {
        return (string) preg_replace('/\s+/u', '', mb_strtolower(trim((string) $v)));
    }

    /**
     * Catalogue matches for the pharmacist to review, never a substitution.
     *
     * A product only qualifies when its active ingredient, strength, dosage form, route and release
     * type are all recorded and identical to this one, on both sides, and a person confirmed them.
     * Anything else stays in a separate list marked as not a replacement: same ingredient alone is
     * not the same medicine.
     */
    public function alternatives(int $drugId, bool $withCost = true): array
    {
        $drug = $this->drug($drugId);
        $ingredient = trim((string) ($drug['active_ingredient'] ?? ''));
        $spec = ['strength' => (string) ($drug['strength'] ?? ''), 'form' => (string) ($drug['form'] ?? ''),
            'route' => (string) ($drug['route'] ?? ''), 'release' => (string) ($drug['release_type'] ?? '')];
        $missing = array_keys(array_filter($spec, fn ($v) => trim($v) === ''));
        $sourceVerified = (bool) ($drug['spec_verified'] ?? false);

        $out = ['rows' => [], 'others' => [], 'label' => 'مطابقات من الكتالوج لمراجعة الصيدلي',
            'source' => ['id' => (int) $drug['id'], 'name_en' => $drug['name_en'], 'strength' => $spec['strength'],
                'form' => $spec['form'], 'route' => $spec['route'], 'release_type' => $spec['release'],
                'verified' => $sourceVerified],
            'missing' => $missing, 'basis' => 'same_ingredient_same_specs'];
        if ($ingredient === '') {
            $out['basis'] = 'no_ingredient';

            return $out;
        }
        if ($missing !== [] || !$sourceVerified) {
            $out['basis'] = 'source_not_verified';
        }

        $rows = DB::select("SELECT d.id, d.name_en, d.name_ar, d.manufacturer, d.price_cents, d.strips_per_box, d.controlled,
                                   d.strength, d.dosage_form, d.route, d.release_type, d.spec_verified_at,
                                   COALESCE((SELECT SUM(b.qty_on_hand) FROM batches b WHERE b.drug_id=d.id),0) qty
                            FROM drugs d
                            WHERE d.id<>? AND d.active=1 AND d.active_ingredient<>''
                              AND LOWER(TRIM(d.active_ingredient))=LOWER(TRIM(?))
                            ORDER BY d.price_cents, d.name_en LIMIT 100", [$drugId, $ingredient]);

        $differs = ['strength' => 'التركيز', 'form' => 'الشكل', 'route' => 'طريقة الاستخدام', 'release' => 'نوع الإطلاق'];
        foreach ($rows as $r) {
            $row = ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
                'manufacturer' => $r->manufacturer, 'price' => (int) $r->price_cents, 'qty' => (int) $r->qty,
                'strips_per_box' => $r->strips_per_box === null ? null : (int) $r->strips_per_box,
                'strength' => (string) $r->strength, 'form' => (string) $r->dosage_form,
                'route' => (string) $r->route, 'release_type' => (string) $r->release_type,
                'verified' => $r->spec_verified_at !== null, 'in_stock' => (int) $r->qty > 0];
            if (!$withCost) $row = self::withoutCost($row);

            $why = [];
            $blank = [];
            $cand = ['strength' => (string) $r->strength, 'form' => (string) $r->dosage_form,
                'route' => (string) $r->route, 'release' => (string) $r->release_type];
            foreach ($cand as $k => $v) {
                if (trim($v) === '') { $blank[] = $differs[$k]; continue; }
                if (trim($spec[$k]) !== '' && self::specKey($v) !== self::specKey($spec[$k])) $why[] = $differs[$k] . ' مختلف';
            }
            // "not recorded" once for the whole row, not once per field
            if ($blank) $why[] = implode(' و', $blank) . ' مش مسجل';
            if ($r->spec_verified_at === null) $why[] = 'المواصفات مش مؤكدة';
            if ($why === [] && $sourceVerified && $missing === []) {
                $out['rows'][] = $row;
            } else {
                $row['differs'] = $why;
                $out['others'][] = $row;
            }
        }
        if ($out['basis'] === 'same_ingredient_same_specs' && $out['rows'] === []) $out['basis'] = 'no_same_specs';

        return $out;
    }

    /** The pharmacist records the spec and confirms it, which is what lets a match qualify later. */
    public function drugSpecSave(array $b, array $me): array
    {
        $id = (int) ($b['id'] ?? 0);
        $d = DB::selectOne('SELECT id, name_en FROM drugs WHERE id=?', [$id]);
        if (!$d) throw new PharmacyException('الصنف مش موجود', 404);
        $strength = mb_substr(trim((string) ($b['strength'] ?? '')), 0, 32);
        $form = mb_substr(trim((string) ($b['form'] ?? '')), 0, 16);
        $route = mb_substr(trim((string) ($b['route'] ?? '')), 0, 16);
        $release = mb_substr(trim((string) ($b['release_type'] ?? '')), 0, 16);
        $complete = $strength !== '' && $form !== '' && $route !== '' && $release !== '';
        $verified = !empty($b['verified']) && $complete;
        DB::update('UPDATE drugs SET strength=?, dosage_form=?, route=?, release_type=?, spec_verified_at=?, spec_verified_by=? WHERE id=?',
            [$strength ?: null, $form ?: null, $route ?: null, $release ?: null,
                $verified ? self::now() : null, $verified ? (int) $me['id'] : null, $id]);
        $this->audit((int) $me['id'], 'drug_spec', $id . ' ' . $strength . ' ' . $form . ' ' . $route . ' ' . $release
            . ($verified ? ' verified' : ' not verified'));

        return ['id' => $id, 'strength' => $strength, 'form' => $form, 'route' => $route,
            'release_type' => $release, 'verified' => $verified, 'complete' => $complete];
    }

    public function drugByBarcode(string $code): array
    {
        $r = DB::selectOne('SELECT * FROM drugs WHERE barcode=? AND active=1', [trim($code)]);
        if (!$r) throw new PharmacyException('مفيش صنف بالباركود ده: ' . $code, 404);

        return $this->drugOut($r);
    }

    public function drugSave(array $b, array $me): array
    {
        $id = (int) ($b['id'] ?? 0);
        $nameEn = mb_strtoupper(trim((string) ($b['name_en'] ?? '')));
        if ($nameEn === '') throw new PharmacyException('اسم الصنف مطلوب', 422);
        $nameAr = trim((string) ($b['name_ar'] ?? ''));
        $ingredient = trim((string) ($b['active_ingredient'] ?? ''));
        $manufacturer = trim((string) ($b['manufacturer'] ?? ''));
        $barcode = trim((string) ($b['barcode'] ?? ''));
        $barcode = $barcode === '' ? null : $barcode;
        $price = self::money($b['price'] ?? 0);
        $minStock = max(0, (int) ($b['min_stock'] ?? 5));
        $spb = $b['strips_per_box'] ?? null;
        $spb = ($spb === null || $spb === '') ? null : max(1, (int) $spb);
        $controlled = !empty($b['controlled']) ? 1 : 0;
        if ($price < 0) throw new PharmacyException('السعر ما ينفعش يكون بالسالب', 422);

        if ($barcode !== null) {
            $other = DB::selectOne('SELECT id, name_en FROM drugs WHERE barcode=? AND id<>?', [$barcode, $id]);
            if ($other) throw new PharmacyException('الباركود ده متسجل على: ' . $other->name_en, 409);
        }
        $dup = DB::selectOne('SELECT id FROM drugs WHERE name_en=? AND manufacturer=? AND id<>?', [$nameEn, $manufacturer, $id]);
        if ($dup) throw new PharmacyException('فيه صنف بنفس الاسم والشركة بالفعل', 409);

        $key = Arabic::searchKey($nameEn, $nameAr, $ingredient, $manufacturer);
        $skel = Arabic::skeletonKey($nameEn, $nameAr, $ingredient, $manufacturer);
        if ($id) {
            $before = $this->drug($id);
            DB::update('UPDATE drugs SET name_en=?, name_ar=?, active_ingredient=?, manufacturer=?, barcode=?, price_cents=?, min_stock=?, strips_per_box=?, controlled=?, search_key=?, skeleton=? WHERE id=?',
                [$nameEn, $nameAr, $ingredient, $manufacturer, $barcode, $price, $minStock, $spb, $controlled, $key, $skel, $id]);
            if ((int) ($before['controlled'] ?? 0) !== $controlled) {
                $this->audit((int) $me['id'], 'drug_controlled', $nameEn . ' ' . ($controlled ? 'marked controlled' : 'cleared'));
            }
            if ((int) $before['price'] !== $price) {
                $this->recordPrice($id, $price, $me, 'تعديل يدوي');
                $this->audit((int) $me['id'], 'price_change', sprintf('%s %s -> %s', $nameEn,
                    number_format($before['price'] / 100, 2, '.', ''), number_format($price / 100, 2, '.', '')));
            } else {
                $this->audit((int) $me['id'], 'drug_edit', $nameEn);
            }

            return ['id' => $id];
        }
        DB::insert('INSERT INTO drugs(name_en,name_ar,active_ingredient,manufacturer,barcode,price_cents,min_stock,strips_per_box,controlled,active,search_key,skeleton) VALUES(?,?,?,?,?,?,?,?,?,1,?,?)',
            [$nameEn, $nameAr, $ingredient, $manufacturer, $barcode, $price, $minStock, $spb, $controlled, $key, $skel]);
        $newId = (int) DB::getPdo()->lastInsertId();
        $this->recordPrice($newId, $price, $me, 'سعر أول مرة');
        $this->audit((int) $me['id'], 'drug_add', $nameEn);
        if ($controlled) $this->audit((int) $me['id'], 'drug_controlled', $nameEn . ' marked controlled');

        return ['id' => $newId];
    }

    public function drugSetActive(int $id, bool $active, array $me): array
    {
        $this->drug($id);
        DB::update('UPDATE drugs SET active=? WHERE id=?', [$active ? 1 : 0, $id]);
        $this->audit((int) $me['id'], $active ? 'drug_on' : 'drug_off', (string) $id);

        return ['ok' => true];
    }

    public function catalogCount(): int
    {
        return (int) DB::selectOne('SELECT COUNT(*) c FROM drugs')->c;
    }

    /** Load data/drug_catalog.csv.gz (or a plain .csv). Safe to re-run: known name+manufacturer is skipped. */
    public function importCatalog(string $path): int
    {
        $open = str_ends_with($path, '.gz') ? gzopen($path, 'r') : fopen($path, 'r');
        if (!$open) throw new PharmacyException('مش قادر أفتح ملف الكتالوج: ' . $path, 422);
        $head = str_ends_with($path, '.gz') ? gzgets($open) : fgets($open);
        $header = str_getcsv(trim((string) $head));
        $at = array_flip($header);
        $added = 0;
        $seen = [];
        foreach (DB::select('SELECT name_en, manufacturer FROM drugs') as $r) {
            $seen[$r->name_en . "\u{1}" . $r->manufacturer] = true;
        }
        $batch = [];
        while (($line = str_ends_with($path, '.gz') ? gzgets($open) : fgets($open)) !== false) {
            if (trim($line) === '') continue;
            $row = str_getcsv(trim($line));
            $nameEn = mb_strtoupper(trim((string) ($row[$at['name_en']] ?? '')));
            if ($nameEn === '') continue;
            $manufacturer = trim((string) ($row[$at['manufacturer']] ?? ''));
            $key = $nameEn . "\u{1}" . $manufacturer;
            if (isset($seen[$key])) continue;
            $seen[$key] = true;
            $nameAr = trim((string) ($row[$at['name_ar']] ?? ''));
            $ingredient = trim((string) ($row[$at['active_ingredient']] ?? ''));
            $price = self::money(preg_replace('/[^0-9.]/', '', (string) ($row[$at['price']] ?? '0')) ?: '0');
            $batch[] = [$nameEn, $nameAr, $ingredient, $manufacturer, max(0, $price),
                Arabic::searchKey($nameEn, $nameAr, $ingredient, $manufacturer),
                Arabic::skeletonKey($nameEn, $nameAr, $ingredient, $manufacturer)];
            $added++;
            if (count($batch) >= 500) {
                $this->insertCatalogBatch($batch);
                $batch = [];
            }
        }
        if ($batch) $this->insertCatalogBatch($batch);
        str_ends_with($path, '.gz') ? gzclose($open) : fclose($open);

        return $added;
    }

    private function insertCatalogBatch(array $rows): void
    {
        DB::transaction(function () use ($rows) {
            foreach ($rows as $r) {
                DB::insert('INSERT INTO drugs(name_en,name_ar,active_ingredient,manufacturer,price_cents,active,search_key,skeleton) VALUES(?,?,?,?,?,1,?,?)', $r);
            }
        });
    }

    // ------------------------------------------------------------ purchases

    public function purchaseSave(array $b, array $me): array
    {
        $supplierName = trim((string) ($b['supplier'] ?? ''));
        if ($supplierName === '') throw new PharmacyException('اسم المورد مطلوب', 422);
        $lines = $b['lines'] ?? [];
        if (!is_array($lines) || !$lines) throw new PharmacyException('الفاتورة محتاجة صنف واحد على الأقل', 422);
        $invoiceNo = trim((string) ($b['supplier_invoice_no'] ?? ''));
        $invoiceDate = trim((string) ($b['invoice_date'] ?? '')) ?: self::today();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $invoiceDate)) throw new PharmacyException('تاريخ الفاتورة لازم يكون سنة-شهر-يوم', 422);
        // An expired batch does not go on the shelf by accident. Only an admin can record one on purpose.
        $allowExpired = !empty($b['allow_expired']) && ($me['role'] ?? '') === 'admin';
        $today = self::today();

        return DB::transaction(function () use ($supplierName, $lines, $invoiceNo, $invoiceDate, $me, $allowExpired, $today) {
            $sup = DB::selectOne('SELECT * FROM suppliers WHERE name=?', [$supplierName]);
            $supplierId = $sup ? (int) $sup->id : (function () use ($supplierName) {
                DB::insert('INSERT INTO suppliers(name,phone) VALUES(?,?)', [$supplierName, '']);

                return (int) DB::getPdo()->lastInsertId();
            })();
            $ref = $this->nextRef('P');
            DB::insert('INSERT INTO purchases(ref,supplier_id,supplier_invoice_no,invoice_date,total_cents,created_by,at) VALUES(?,?,?,?,0,?,?)',
                [$ref, $supplierId, $invoiceNo, $invoiceDate, (int) $me['id'], self::now()]);
            $purchaseId = (int) DB::getPdo()->lastInsertId();
            $total = 0;
            foreach ($lines as $ln) {
                $drug = $this->drug((int) ($ln['drug_id'] ?? 0));
                $qty = (int) ($ln['qty'] ?? 0);
                $cost = self::money($ln['cost'] ?? 0);
                if ($qty <= 0) throw new PharmacyException('الكمية لازم تكون أكبر من صفر', 422);
                if ($cost <= 0) throw new PharmacyException('سعر التكلفة لازم يكون أكبر من صفر', 422);
                $expiry = self::expiry((string) ($ln['expiry'] ?? ''));
                if (!$allowExpired && $expiry < $today) {
                    throw new PharmacyException('الصلاحية ' . $expiry . ' عدّت، مش ينفع تدخل المخزون. راجع التاريخ، '
                        . 'ولو بتسجل تشغيلة قديمة بأثر رجعي المدير بس يقدر يسمح بها.', 422);
                }
                $batchNo = trim((string) ($ln['batch_no'] ?? '')) ?: '-';
                DB::insert('INSERT INTO batches(drug_id,batch_no,expiry,qty_on_hand,cost_cents) VALUES(?,?,?,?,?)',
                    [$drug['id'], $batchNo, $expiry, $qty, $cost]);
                $batchId = (int) DB::getPdo()->lastInsertId();
                if (isset($ln['sell_price']) && $ln['sell_price'] !== '' && $ln['sell_price'] !== null) {
                    DB::update('UPDATE drugs SET price_cents=? WHERE id=?', [self::money($ln['sell_price']), $drug['id']]);
                }
                $this->move('purchase', $drug['id'], $batchId, $qty, 0, $cost, $invoiceNo !== '' ? $invoiceNo : $ref,
                    $supplierName, '', $purchaseId, null, null, (int) $me['id']);
                $total += $cost * $qty;
            }
            DB::update('UPDATE purchases SET total_cents=? WHERE id=?', [$total, $purchaseId]);
            $this->supplierLedger($supplierId, 'invoice', $total, '', $ref, $purchaseId, '', $me);
            $this->audit((int) $me['id'], 'purchase', $ref . ' ' . $supplierName);

            return ['id' => $purchaseId, 'ref' => $ref, 'total' => $total];
        });
    }

    public function purchases(int $limit = 50): array
    {
        return array_map(fn ($r) => ['id' => (int) $r->id, 'ref' => $r->ref, 'supplier' => $r->supplier,
            'supplier_invoice_no' => $r->supplier_invoice_no, 'invoice_date' => $r->invoice_date,
            'total' => (int) $r->total_cents, 'at' => self::toLocal($r->at)],
            DB::select('SELECT p.*, s.name supplier FROM purchases p LEFT JOIN suppliers s ON s.id=p.supplier_id ORDER BY p.id DESC LIMIT ' . max(1, min($limit, 200))));
    }

    /** "YYYY-MM" or "YYYY-MM-DD" into the last day of that month (a drug expires through its printed month). */
    public static function expiry(string $text): string
    {
        $text = trim($text);
        if (!preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/', $text, $m)) {
            throw new PharmacyException('الصلاحية لازم تكون سنة-شهر (مثال 2027-06)', 422);
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        if ($month < 1 || $month > 12) throw new PharmacyException('شهر الصلاحية لازم يكون من ٠١ لـ١٢', 422);

        return sprintf('%04d-%02d-%02d', $year, $month, (int) date('t', mktime(0, 0, 0, $month, 1, $year)));
    }

    // ---------------------------------------------------------------- sales

    public function saleSave(array $b, array $me): array
    {
        $lines = $b['lines'] ?? [];
        if (!is_array($lines) || !$lines) throw new PharmacyException('الفاتورة محتاجة صنف واحد على الأقل', 422);
        $discountBp = (int) round((float) ($b['discount_pct'] ?? 0) * 100);
        if ($discountBp < 0 || $discountBp > 10000) throw new PharmacyException('الخصم لازم يكون بين ٠ و١٠٠', 422);
        $capBp = $this->maxDiscountBp();
        $isAdmin = ($me['role'] ?? '') === 'admin';
        if ($discountBp > $capBp && !$isAdmin) {
            throw new PharmacyException(sprintf('الخصم %s%% أكبر من أقصى خصم مسموح بيه (%s%%)',
                self::pct($discountBp), self::pct($capBp)), 422);
        }
        $mayChangePrice = $this->seesCost($me);
        $customer = trim((string) ($b['customer'] ?? ''));
        $today = self::today();
        $customerId = (int) ($b['customer_id'] ?? 0);
        $cust = $customerId > 0 ? $this->customer($customerId) : null;
        if ($cust) $customer = $cust['name'];
        $credit = !empty($b['credit']);
        $redeemPoints = max(0, (int) ($b['points_redeem'] ?? 0));
        if ($redeemPoints > 0 && !$cust) throw new PharmacyException('النقاط تحتاج عميل محدد', 422);
        $allergies = mb_substr(trim((string) ($b['allergies'] ?? '')), 0, 120);
        $pregnant = !empty($b['pregnant']);
        // The file is the memory: a known allergy or a pregnancy comes back without anyone retyping it.
        if ($cust) {
            if ($allergies === '' && (string) ($cust['allergies'] ?? '') !== '') $allergies = (string) $cust['allergies'];
            if (!$pregnant && (int) ($cust['pregnant'] ?? 0) === 1) $pregnant = true;
        }

        // A double click, a double tap or a retry after a slow screen must not make a second invoice.
        $requestKey = mb_substr(trim((string) ($b['request_key'] ?? '')), 0, 64);
        if ($requestKey !== '') {
            $already = DB::selectOne('SELECT id FROM sales WHERE request_key=?', [$requestKey]);
            if ($already) return $this->saleGet((int) $already->id, $this->seesCost($me));
        }

        $payMethod = (string) ($b['pay_method'] ?? 'cash');
        if (!in_array($payMethod, ['cash', 'card', 'mixed'], true)) throw new PharmacyException('طريقة الدفع مش معروفة', 422);
        $cardWanted = self::money($b['card_amount'] ?? 0);
        if ($cardWanted < 0) throw new PharmacyException('مبلغ الكارت مش ممكن يكون سالب', 422);

        try {
        return DB::transaction(function () use ($lines, $discountBp, $capBp, $mayChangePrice, $customer, $me, $today, $cust, $credit, $redeemPoints, $isAdmin, $allergies, $pregnant, $payMethod, $cardWanted, $requestKey) {
            $ref = $this->nextRef('S');
            DB::insert('INSERT INTO sales(ref,customer,discount_bp,gross_cents,net_cents,created_by,at,request_key) VALUES(?,?,?,0,0,?,?,?)',
                [$ref, $customer, $discountBp, (int) $me['id'], self::now(), $requestKey ?: null]);
            $saleId = (int) DB::getPdo()->lastInsertId();

            // total wanted per drug, so two lines of the same drug cannot oversell together
            $wanted = [];
            $lineMeta = [];
            foreach ($lines as $idx => $ln) {
                $row = $this->drug((int) ($ln['drug_id'] ?? 0));
                $spb = (int) ($row['strips_per_box'] ?? 0);
                // a box leaves the shelf as its strips, and is paid for as one box
                $pack = ((string) ($ln['unit'] ?? '') === 'b' && $spb > 1) ? $spb : 1;
                $raw = $ln['qty'] ?? 0;
                if (is_numeric($raw) && (float) $raw !== (float) (int) $raw) {
                    throw new PharmacyException('الكمية لازم تكون رقم صحيح: مفيش نص شريط ولا نص علبة', 422);
                }
                $lineMeta[$idx] = ['pack' => $pack, 'stock_qty' => (int) $raw * $pack];
                $wanted[(int) $ln['drug_id']] = ($wanted[(int) $ln['drug_id']] ?? 0) + $lineMeta[$idx]['stock_qty'];
            }
            $pool = [];
            foreach ($wanted as $drugId => $qty) {
                if ($qty <= 0) throw new PharmacyException('الكمية لازم تكون أكبر من صفر', 422);
                $rows = DB::select('SELECT id, expiry, qty_on_hand FROM batches WHERE drug_id=? AND qty_on_hand>0 ORDER BY expiry, id', [$drugId]);
                $pool[$drugId] = array_map(fn ($r) => ['batch_id' => (int) $r->id, 'expiry' => $r->expiry, 'qty' => (int) $r->qty_on_hand], $rows);
                // check the whole drug first, on a copy, so the real pool is untouched for the lines
                $probe = $pool[$drugId];
                $this->allocate($probe, $qty, $today, $drugId);
            }

            $gross = 0;
            $net = 0;
            $overrides = [];
            $controlledLines = [];
            $keep = 10000 - $discountBp;   // per-unit price is discounted, totals are the sum of line amounts
            foreach ($lines as $idx => $ln) {
                $drug = $this->drug((int) ($ln['drug_id'] ?? 0));
                $qty = (int) ($ln['qty'] ?? 0);
                $packQty = $lineMeta[$idx]['pack'];
                $stockQty = $lineMeta[$idx]['stock_qty'];
                $unitLabel = $packQty > 1 ? 'علبة' : ((int) ($drug['strips_per_box'] ?? 0) > 1 ? 'شريط' : '');
                // a controlled drug is handed over by the pharmacist, never by the cashier
                $isControlled = (int) ($drug['controlled'] ?? 0) === 1;
                if ($isControlled && !in_array((string) ($me['role'] ?? ''), ['pharmacist', 'admin'], true)) {
                    throw new PharmacyException('الصنف ' . $drug['name_en'] . ' دواء خاضع للرقابة: بيتباع من الصيدلي بس', 422);
                }
                if ($isControlled) $controlledLines[] = $drug['name_en'] . ' x' . $qty . ($unitLabel !== '' ? ' ' . $unitLabel : '');
                $official = $this->officialPrices($drug);
                // a box line is priced as a box, a strip line as a strip
                $wantPrice = $packQty > 1 ? $official[0] : (count($official) > 1 ? $official[1] : $official[0]);
                $price = (isset($ln['unit_price']) && $ln['unit_price'] !== '' && $ln['unit_price'] !== null)
                    ? self::money($ln['unit_price']) : $wantPrice;
                if ($price < 0) throw new PharmacyException('السعر ما ينفعش يكون بالسالب', 422);
                if ($price !== $wantPrice) {
                    if (!$mayChangePrice) {
                        throw new PharmacyException(sprintf('الكاشير ما ينفعش يغيّر سعر %s: السعر الرسمي %s',
                            $drug['name_en'], number_format($wantPrice / 100, 2, '.', '')), 422);
                    }
                    $overrides[] = $drug['name_en'] . ' ' . number_format($price / 100, 2, '.', '');
                }
                $netUnit = intdiv($price * $keep + 5000, 10000);
                $lineNet = $netUnit * $qty;
                $shares = $this->allocate($pool[$drug['id']], $stockQty, $today, $drug['id']);
                $given = 0;
                $lastShare = count($shares) - 1;
                foreach ($shares as $si => [$batchId, $take]) {
                    $batch = DB::selectOne('SELECT * FROM batches WHERE id=?', [$batchId]);
                    DB::update('UPDATE batches SET qty_on_hand=qty_on_hand-? WHERE id=?', [$take, $batchId]);
                    // the invoice money is split over the batches it came from, and lands exactly
                    $share = $si === $lastShare ? $lineNet - $given : intdiv($lineNet * $take, max(1, $stockQty));
                    $given += $share;
                    $this->move('sale', $drug['id'], $batchId, -$take, $netUnit, (int) $batch->cost_cents, $ref,
                        $customer, '', null, $saleId, null, (int) $me['id'], $share, $packQty, $unitLabel);
                }
                $gross += $price * $qty;
                $net += $netUnit * $qty;
            }
            // a 100% discount leaves a zero invoice: nothing to hand the customer and nothing in the drawer
            if ($net <= 0) {
                throw new PharmacyException('الفاتورة طلعت بصفر من الخصم: قلّل الخصم وسجّلها تاني', 422);
            }
            // points and credit, once the invoice total is known
            $pointsValue = 0;
            $total = $net;
            if ($redeemPoints > 0) {
                if ($redeemPoints > $cust['points']) {
                    throw new PharmacyException('العميل عنده ' . $cust['points'] . ' نقطة بس', 422);
                }
                $pointsValue = $redeemPoints * self::POINT_VALUE_CENTS;
                if ($pointsValue > $net) throw new PharmacyException('قيمة النقاط أكبر من قيمة الفاتورة', 422);
                if (!$isAdmin) {
                    $totalBp = $discountBp + intdiv($pointsValue * 10000, max(1, $gross));
                    if ($totalBp > $capBp) {
                        throw new PharmacyException('الخصم + النقاط أكبر من أقصى خصم مسموح بيه (' . self::pct($capBp) . '%)', 422);
                    }
                }
                $total = $net - $pointsValue;
            }
            $creditCents = 0;
            if ($credit) {
                if (!$cust) throw new PharmacyException('البيع بالآجل محتاج عميل محدد', 422);
                if ($cust['credit_limit'] <= 0) throw new PharmacyException('العميل ده مش مسموح له بالآجل', 422);
                if ($cust['balance'] + $total > $cust['credit_limit']) {
                    throw new PharmacyException('الآجل هيتعدى الحد: عليه ' . number_format($cust['balance'] / 100, 2, '.', '')
                        . ' والحد ' . number_format($cust['credit_limit'] / 100, 2, '.', '')
                        . ' والفاتورة ' . number_format($total / 100, 2, '.', ''), 422);
                }
                $creditCents = $total;
            }
            // Where the money came from: the drawer or the card machine. Credit goes on the customer's account.
            $due = $total - $creditCents;
            $cardPaid = $payMethod === 'card' ? $due : ($payMethod === 'mixed' ? $cardWanted : 0);
            if ($cardPaid > $due) {
                throw new PharmacyException('مبلغ الكارت أكبر من المطلوب (' . number_format($due / 100, 2, '.', '') . ')', 422);
            }
            $cashPaid = $due - $cardPaid;
            DB::update('UPDATE sales SET gross_cents=?, net_cents=?, customer_id=?, points_cents=?, credit_cents=?, paid_cash_cents=?, paid_card_cents=? WHERE id=?',
                [$gross, $total, $cust['id'] ?? null, $pointsValue, $creditCents, $cashPaid, $cardPaid, $saleId]);
            if ($cust) {
                if ($allergies !== (string) ($cust['allergies'] ?? '') || ($pregnant ? 1 : 0) !== (int) ($cust['pregnant'] ?? 0)) {
                    DB::update('UPDATE customers SET allergies=?, pregnant=? WHERE id=?', [$allergies, $pregnant ? 1 : 0, (int) $cust['id']]);
                    $this->audit((int) $me['id'], 'customer_allergy', (string) $cust['name'] . ' ' . $allergies . ($pregnant ? ' (حامل)' : ''));
                }
                if ($creditCents > 0) {
                    $this->ledger($cust['id'], 'charge', $creditCents, 0, $ref, $saleId, $me);
                    $this->audit((int) $me['id'], 'credit_sale', $ref . ' ' . number_format($creditCents / 100, 2, '.', '') . ' ' . $cust['name']);
                }
                if ($redeemPoints > 0) $this->ledger($cust['id'], 'points_redeem', 0, -$redeemPoints, $ref, $saleId, $me);
                $earned = intdiv($total, self::POINTS_PER_EGP * 100);
                if ($earned > 0) $this->ledger($cust['id'], 'points_earn', 0, $earned, $ref, $saleId, $me);
                if ($earned > 0 || $redeemPoints > 0) {
                    $this->audit((int) $me['id'], 'points', $ref . ' +' . $earned . ' -' . $redeemPoints . ' ' . $cust['name']);
                }
            }
            $this->audit((int) $me['id'], 'sale', $ref . ' ' . $net / 100);
            // every controlled sale is written down, with the invoice it went out on
            if ($controlledLines) {
                $this->audit((int) $me['id'], 'controlled_sale', $ref . ' ' . implode(' · ', $controlledLines));
            }
            if ($discountBp > $capBp) {
                $this->audit((int) $me['id'], 'discount_override', $ref . ' ' . self::pct($discountBp) . '% over cap');
            }
            if ($overrides) {
                $this->audit((int) $me['id'], 'price_override', $ref . ' ' . implode(', ', $overrides));
            }
            // What the pharmacist was warned about before handing this over, kept for the record.
            $rx = app(Interactions::class)->checkIds(array_keys($wanted), (string) ($allergies ?? ''), (bool) ($pregnant ?? false));
            if ($rx['warnings']) {
                $kinds = array_count_values(array_map(fn ($w) => $w['kind'] . ':' . $w['severity'], $rx['warnings']));
                $this->audit((int) $me['id'], 'rx_warning', $ref . ' ' . implode(' ', array_map(fn ($k, $v) => $k . '=' . $v, array_keys($kinds), $kinds)));
            }

            return $this->saleGet($saleId, $mayChangePrice);
        });
        } catch (\Illuminate\Database\QueryException $e) {
            // Two clicks that raced past the lookup: the unique key let only one of them through.
            if ($requestKey !== '' && self::isUniqueViolation($e)) {
                $already = DB::selectOne('SELECT id FROM sales WHERE request_key=?', [$requestKey]);
                if ($already) return $this->saleGet((int) $already->id, $mayChangePrice);
            }
            throw $e;
        }
    }

    /** SQLite, MySQL and Postgres each word it differently. */
    private static function isUniqueViolation(\Illuminate\Database\QueryException $e): bool
    {
        $m = $e->getMessage();

        return str_contains($m, 'UNIQUE constraint failed') || str_contains($m, 'Duplicate entry')
            || str_contains($m, 'duplicate key');
    }

    /**
     * First-expired-first-out. Expired batches are never sold and nothing is ever oversold.
     * Returns [[batch_id, qty], ...] and takes the quantities out of $pool.
     */
    private function allocate(array &$pool, int $qty, string $today, int $drugId): array
    {
        if ($qty <= 0) throw new PharmacyException('الكمية لازم تكون أكبر من صفر', 422);
        $sellable = array_values(array_filter($pool, fn ($b) => $b['qty'] > 0 && $b['expiry'] >= $today));
        $available = array_sum(array_column($sellable, 'qty'));
        if ($available < $qty) {
            $name = DB::selectOne('SELECT name_en FROM drugs WHERE id=?', [$drugId])->name_en ?? ('#' . $drugId);
            throw new PharmacyException(sprintf('المتاح للبيع %d وحدة من %s والمطلوب %d', $available, $name, $qty), 409);
        }
        $out = [];
        $need = $qty;
        foreach ($pool as $i => $b) {
            if ($need === 0) break;
            if ($b['qty'] <= 0 || $b['expiry'] < $today) continue;
            $take = min($need, $b['qty']);
            $out[] = [$b['batch_id'], $take];
            $pool[$i]['qty'] -= $take;
            $need -= $take;
        }

        return $out;
    }

    public function saleGet(int $id, bool $withCost = true): array
    {
        $s = DB::selectOne('SELECT s.*, u.full_name cashier FROM sales s LEFT JOIN ph_users u ON u.id=s.created_by WHERE s.id=?', [$id]);
        if (!$s) throw new PharmacyException('الفاتورة مش موجودة', 404);
        $lines = array_map(fn ($m) => $withCost ? $this->movementOut($m) : self::withoutCost($this->movementOut($m)),
            DB::select('SELECT m.*, d.name_en, d.name_ar, b.expiry, b.batch_no FROM stock_movements m
                        LEFT JOIN drugs d ON d.id=m.drug_id LEFT JOIN batches b ON b.id=m.batch_id
                        WHERE m.sale_id=? ORDER BY m.id', [$id]));
        $returned = [];
        foreach ($lines as $l) {
            // what can still come back, counted the way the cashier sold it (boxes for a box line)
            $left = $this->returnableQty($l['id']);
            $pack = max(1, (int) ($l['pack_qty'] ?? 1));
            $returned[$l['id']] = $pack > 1 ? intdiv($left, $pack) : $left;
        }

        return ['id' => (int) $s->id, 'ref' => $s->ref, 'customer' => $s->customer,
            'customer_id' => $s->customer_id === null ? null : (int) $s->customer_id,
            'discount_pct' => $s->discount_bp / 100, 'gross' => (int) $s->gross_cents, 'net' => (int) $s->net_cents,
            'points_cents' => (int) $s->points_cents, 'credit_cents' => (int) $s->credit_cents,
            'at' => self::toLocal($s->at), 'cashier' => $s->cashier, 'lines' => $lines, 'returnable' => $returned,
            'buyer_tax_id' => (string) ($s->buyer_tax_id ?? ''),
            'pay' => ['cash' => (int) ($s->paid_cash_cents ?? 0), 'card' => (int) ($s->paid_card_cents ?? 0),
                'credit' => (int) $s->credit_cents,
                'method' => (int) ($s->paid_card_cents ?? 0) === 0 ? 'cash' : ((int) ($s->paid_cash_cents ?? 0) === 0 ? 'card' : 'mixed')],
            'prescriptions' => $this->prescriptionGet((int) $s->id)['rows'],
            'labels' => $this->doseLabels((int) $s->id)['rows']];
    }

    /** Park the invoice in front of you so the next customer can be served. */
    public function holdSave(array $b, array $me): array
    {
        $lines = $b['lines'] ?? [];
        if (!is_array($lines) || !$lines) throw new PharmacyException('مفيش أصناف في الفاتورة تتعّلّق', 422);
        $clean = [];
        $total = 0;
        foreach ($lines as $ln) {
            $qty = (int) ($ln['qty'] ?? 0);
            $drugId = (int) ($ln['drug_id'] ?? 0);
            if ($drugId <= 0 || $qty <= 0) throw new PharmacyException('سطر في الفاتورة ناقص', 422);
            $price = self::money($ln['price'] ?? 0);
            $clean[] = ['drug_id' => $drugId, 'qty' => $qty, 'price' => $price,
                'name' => (string) ($ln['name'] ?? ''), 'name_ar' => (string) ($ln['name_ar'] ?? ''),
                'spb' => isset($ln['spb']) ? (int) $ln['spb'] : null, 'unit' => (string) ($ln['unit'] ?? '')];
            $total += $price * $qty;
        }
        $name = trim((string) ($b['name'] ?? ''));
        $id = (int) DB::table('held_invoices')->insertGetId([
            'name' => mb_substr($name !== '' ? $name : 'فاتورة معلّقة', 0, 60),
            'customer' => mb_substr(trim((string) ($b['customer'] ?? '')), 0, 120),
            'lines' => json_encode($clean, JSON_UNESCAPED_UNICODE),
            'total_cents' => $total, 'user_id' => (int) $me['id'], 'at' => self::now(),
        ]);
        $this->audit((int) $me['id'], 'hold', '#' . $id . ' ' . ($total / 100));

        return ['id' => $id, 'name' => $name !== '' ? $name : 'فاتورة معلّقة', 'total' => $total];
    }

    /** The invoices waiting for this user (an admin sees every one of them). */
    public function holds(array $me): array
    {
        $sql = 'SELECT h.*, u.full_name owner FROM held_invoices h LEFT JOIN ph_users u ON u.id=h.user_id';
        $args = [];
        if (!$this->can($me, 'users')) {
            $sql .= ' WHERE h.user_id=?';
            $args[] = (int) $me['id'];
        }
        $sql .= ' ORDER BY h.id DESC';

        return array_map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'customer' => $r->customer,
            'total' => (int) $r->total_cents, 'at' => self::toLocal($r->at), 'owner' => $r->owner,
            'count' => count(json_decode((string) $r->lines, true) ?: [])], DB::select($sql, $args));
    }

    /** Take a parked invoice back: the screen gets its lines and the hold is gone. */
    public function holdTake(int $id, array $me): array
    {
        $row = DB::selectOne('SELECT * FROM held_invoices WHERE id=?', [$id]);
        if (!$row) throw new PharmacyException('الفاتورة المعلّقة مش موجودة', 404);
        if ((int) $row->user_id !== (int) $me['id'] && !$this->can($me, 'users')) {
            throw new PharmacyException('الفاتورة دي مش بتاعتك', 403);
        }
        DB::delete('DELETE FROM held_invoices WHERE id=?', [$id]);
        $this->audit((int) $me['id'], 'hold_take', '#' . $id);

        return ['id' => $id, 'name' => $row->name, 'customer' => $row->customer,
            'lines' => json_decode((string) $row->lines, true) ?: []];
    }

    public function holdDelete(int $id, array $me): array
    {
        $row = DB::selectOne('SELECT * FROM held_invoices WHERE id=?', [$id]);
        if (!$row) throw new PharmacyException('الفاتورة المعلّقة مش موجودة', 404);
        if ((int) $row->user_id !== (int) $me['id'] && !$this->can($me, 'users')) {
            throw new PharmacyException('الفاتورة دي مش بتاعتك', 403);
        }
        DB::delete('DELETE FROM held_invoices WHERE id=?', [$id]);
        $this->audit((int) $me['id'], 'hold_delete', '#' . $id);

        return ['id' => $id, 'deleted' => true];
    }

    /**
     * What to order: every drug the shop actually carries that is at or under its minimum, with a
     * suggested quantity built from what actually sold in the last $days days, covering $coverDays
     * ahead. A drug with no batch and no movement has never been stocked here (the catalog is
     * 25,000 items), so it is not something to order.
     */
    public function reorderSuggest(?int $days = null, ?int $coverDays = null, bool $withCost = true): array
    {
        $days = max(1, min($days ?? 30, 365));
        $setting = (int) ($this->settings()['low_stock_days'] ?? 14);
        $coverDays = max(1, min($coverDays ?? ($setting > 0 ? $setting : 14), 120));
        [$since] = self::dayBounds(date('Y-m-d', strtotime(self::today() . ' -' . $days . ' days')));
        $rows = DB::select("SELECT * FROM (
                SELECT d.id, d.name_en, d.name_ar, d.min_stock, d.price_cents,
                       COALESCE((SELECT SUM(b.qty_on_hand) FROM batches b WHERE b.drug_id=d.id),0) qty,
                       COALESCE((SELECT SUM(-m.qty) FROM stock_movements m
                                 WHERE m.drug_id=d.id AND m.type='sale' AND m.at >= ?),0) sold,
                       (SELECT s.name FROM stock_movements m JOIN purchases p ON p.id=m.purchase_id
                          LEFT JOIN suppliers s ON s.id=p.supplier_id
                         WHERE m.drug_id=d.id AND m.type='purchase' AND m.purchase_id IS NOT NULL
                         ORDER BY m.id DESC LIMIT 1) supplier,
                       (SELECT m.unit_cost_cents FROM stock_movements m
                         WHERE m.drug_id=d.id AND m.type='purchase' ORDER BY m.id DESC LIMIT 1) cost,
                       (CASE WHEN EXISTS(SELECT 1 FROM batches cb WHERE cb.drug_id=d.id)
                              OR EXISTS(SELECT 1 FROM stock_movements cm WHERE cm.drug_id=d.id)
                             THEN 1 ELSE 0 END) carried
                FROM drugs d WHERE d.active=1) t
            WHERE t.qty <= t.min_stock AND t.carried=1
            ORDER BY (CAST(t.sold AS REAL) / t.min_stock) DESC, t.qty", [$since]);
        $out = [];
        foreach ($rows as $r) {
            $perDay = (int) $r->sold / $days;
            $need = (int) ceil($perDay * $coverDays) + (int) $r->min_stock - (int) $r->qty;
            if ($need <= 0) continue;   // enough on the shelf for the next two weeks
            $cost = (int) ($r->cost ?? 0);
            $row = ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
                'qty' => (int) $r->qty, 'min_stock' => (int) $r->min_stock, 'sold' => (int) $r->sold,
                'per_day' => round($perDay, 1), 'suggest' => $need, 'price' => (int) $r->price_cents,
                'value' => $need * (int) $r->price_cents, 'supplier' => (string) ($r->supplier ?? '')];
            if ($withCost) {
                $row['cost'] = $cost;
                $row['est_cost'] = $need * $cost;
            }
            $out[] = $row;
        }

        return ['rows' => $out, 'cover_days' => $coverDays, 'window_days' => $days];
    }

    /** The lowest shelf level before the item counts as short; the pharmacist sets it per item. */
    public function minStockSave(array $b, array $me): array
    {
        $drugId = (int) ($b['drug_id'] ?? 0);
        $min = (int) ($b['min_stock'] ?? -1);
        if ($min < 0 || $min > 100000) throw new PharmacyException('الحد الأدنى لازم يكون من 0 إلى 100000', 422);
        $d = DB::selectOne('SELECT id, name_en, min_stock FROM drugs WHERE id=?', [$drugId]);
        if (!$d) throw new PharmacyException('الصنف مش موجود', 404);
        DB::update('UPDATE drugs SET min_stock=? WHERE id=?', [$min, $drugId]);
        $this->audit((int) $me['id'], 'min_stock', $drugId . ' ' . $d->min_stock . ' -> ' . $min);

        return ['drug_id' => $drugId, 'min_stock' => $min, 'old' => (int) $d->min_stock];
    }

    // ------------------------------------------------------------- suppliers

    /** Each supplier with what is still owed, straight from the ledger. */
    public function supplierList(string $q = '', int $limit = 100): array
    {
        $limit = max(1, min($limit, 200));
        $sql = 'SELECT s.*,
                   COALESCE((SELECT SUM(l.amount_cents) FROM supplier_ledger l WHERE l.supplier_id=s.id),0) balance,
                   (SELECT COUNT(*) FROM purchases p WHERE p.supplier_id=s.id) invoices,
                   (SELECT MAX(p.at) FROM purchases p WHERE p.supplier_id=s.id) last_invoice
                FROM suppliers s';
        $args = [];
        if ($q !== '') {
            $sql .= ' WHERE s.name LIKE ? OR s.phone LIKE ?';
            $args = ['%' . $q . '%', '%' . $q . '%'];
        }

        return array_map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'phone' => $r->phone,
            'balance' => (int) $r->balance, 'invoices' => (int) $r->invoices, 'last_invoice' => $r->last_invoice],
            DB::select($sql . ' ORDER BY balance DESC, s.name LIMIT ' . $limit, $args));
    }

    private function supplier(int $id): array
    {
        $r = DB::selectOne('SELECT s.*,
                   COALESCE((SELECT SUM(l.amount_cents) FROM supplier_ledger l WHERE l.supplier_id=s.id),0) balance
                FROM suppliers s WHERE s.id=?', [$id]);
        if (!$r) throw new PharmacyException('المورد مش موجود', 404);

        return ['id' => (int) $r->id, 'name' => $r->name, 'phone' => $r->phone, 'balance' => (int) $r->balance];
    }

    private function supplierLedger(int $supplierId, string $kind, int $amount, string $method, string $ref,
                                    ?int $purchaseId, string $note, array $me): void
    {
        DB::insert('INSERT INTO supplier_ledger(supplier_id,at,kind,amount_cents,method,ref,purchase_id,note,user_id) VALUES(?,?,?,?,?,?,?,?,?)',
            [$supplierId, self::now(), $kind, $amount, $method, $ref, $purchaseId, mb_substr($note, 0, 255), (int) $me['id']]);
    }

    public function supplierSave(array $b, array $me): array
    {
        $id = (int) ($b['id'] ?? 0);
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '') throw new PharmacyException('اسم المورد مطلوب', 422);
        $phone = preg_replace('/\s+/', '', trim((string) ($b['phone'] ?? '')));
        if ($phone !== '' && !preg_match('/^[0-9+]{6,15}$/', $phone)) throw new PharmacyException('رقم التليفون مش صح', 422);

        if ($id > 0) {
            $this->supplier($id);
            DB::update('UPDATE suppliers SET name=?, phone=? WHERE id=?', [$name, $phone, $id]);
            $this->audit((int) $me['id'], 'supplier_edit', $name);

            return $this->supplier($id);
        }
        $dup = DB::selectOne('SELECT id FROM suppliers WHERE name=?', [$name]);
        if ($dup) throw new PharmacyException('المورد ده متسجل قبل كده', 409);
        DB::insert('INSERT INTO suppliers(name,phone) VALUES(?,?)', [$name, $phone]);
        $newId = (int) DB::getPdo()->lastInsertId();
        $this->audit((int) $me['id'], 'supplier_add', $name);

        return $this->supplier($newId);
    }

    /** A payment or a return credit against a supplier. A new ledger line, never an edit of an invoice. */
    public function supplierPay(array $b, array $me): array
    {
        $id = (int) ($b['supplier_id'] ?? 0);
        $s = $this->supplier($id);
        $amount = self::money($b['amount'] ?? 0);
        if ($amount <= 0) throw new PharmacyException('المبلغ لازم يكون أكبر من صفر', 422);
        $method = (string) ($b['method'] ?? 'cash');
        if (!in_array($method, ['cash', 'transfer', 'return'], true)) throw new PharmacyException('طريقة الدفع مش معروفة', 422);
        $note = trim((string) ($b['note'] ?? ''));
        if ($method === 'return' && $note === '') throw new PharmacyException('اكتب سبب المرتجع في الملاحظة', 422);

        $this->supplierLedger($id, $method === 'return' ? 'return' : 'payment', -$amount, $method, 'PAY', null, $note, $me);
        $this->audit((int) $me['id'], 'supplier_payment', $s['name'] . ' ' . number_format($amount / 100, 2, '.', '') . ' ' . $method);
        if ($amount > $s['balance'] && $s['balance'] > 0) {
            $this->audit((int) $me['id'], 'supplier_prepay', $s['name'] . ' paid over the balance');
        }

        return $this->supplier($id);
    }

    public function supplierStatement(int $id): array
    {
        $s = $this->supplier($id);
        $ledger = array_map(fn ($r) => ['id' => (int) $r->id, 'at' => self::toLocal($r->at), 'kind' => $r->kind,
            'amount' => (int) $r->amount_cents, 'method' => $r->method, 'ref' => $r->ref, 'note' => $r->note,
            'by' => $r->full_name],
            DB::select('SELECT l.*, u.full_name FROM supplier_ledger l LEFT JOIN ph_users u ON u.id=l.user_id
                        WHERE l.supplier_id=? ORDER BY l.id DESC LIMIT 300', [$id]));
        $purchases = array_map(fn ($r) => ['id' => (int) $r->id, 'ref' => $r->ref, 'total' => (int) $r->total_cents,
            'invoice_date' => $r->invoice_date, 'at' => self::toLocal($r->at)],
            DB::select('SELECT * FROM purchases WHERE supplier_id=? ORDER BY id DESC LIMIT 30', [$id]));

        return ['supplier' => $s, 'ledger' => $ledger, 'purchases' => $purchases];
    }

    /** What the pharmacy owes every supplier together, for the reports screen. */
    public function owedSuppliers(): array
    {
        $rows = $this->supplierList('', 200);
        $owed = array_values(array_filter($rows, fn ($r) => $r['balance'] > 0));
        $total = array_sum(array_map(fn ($r) => $r['balance'], $owed));

        return ['total' => $total, 'count' => count($owed), 'rows' => array_slice($owed, 0, 10)];
    }

    // ------------------------------------------------------------- customers

    public function customers(string $q = '', int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));
        $sql = 'SELECT c.*,
                   COALESCE((SELECT SUM(l.amount_cents) FROM customer_ledger l WHERE l.customer_id=c.id),0) balance,
                   COALESCE((SELECT SUM(l.points) FROM customer_ledger l WHERE l.customer_id=c.id),0) points
                FROM customers c WHERE c.active=1';
        $args = [];
        if ($q !== '') {
            $sql .= ' AND (c.name LIKE ? OR c.phone LIKE ?)';
            $args = ['%' . $q . '%', '%' . $q . '%'];
        }

        return array_map(fn ($r) => $this->customerOut($r), DB::select($sql . ' ORDER BY c.name LIMIT ' . $limit, $args));
    }

    private function customerOut(object $r): array
    {
        return ['id' => (int) $r->id, 'name' => $r->name, 'phone' => $r->phone, 'note' => $r->note,
            'allergies' => (string) ($r->allergies ?? ''), 'pregnant' => (int) ($r->pregnant ?? 0),
            'credit_limit' => (int) $r->credit_limit_cents, 'balance' => (int) ($r->balance ?? 0),
            'points' => (int) ($r->points ?? 0), 'at' => self::toLocal($r->at) ?? null];
    }

    public function customer(int $id): array
    {
        $r = DB::selectOne('SELECT c.*,
                   COALESCE((SELECT SUM(l.amount_cents) FROM customer_ledger l WHERE l.customer_id=c.id),0) balance,
                   COALESCE((SELECT SUM(l.points) FROM customer_ledger l WHERE l.customer_id=c.id),0) points
                FROM customers c WHERE c.id=?', [$id]);
        if (!$r) throw new PharmacyException('العميل مش موجود', 404);

        return $this->customerOut($r);
    }

    /** A new customer file, or an edit. The credit limit is a decision only the pharmacist makes. */
    public function customerSave(array $b, array $me): array
    {
        $id = (int) ($b['id'] ?? 0);
        $name = trim((string) ($b['name'] ?? ''));
        if ($name === '') throw new PharmacyException('اسم العميل مطلوب', 422);
        if (mb_strlen($name) > 120) {
            throw new PharmacyException('اسم العميل طويل أوي: ' . mb_strlen($name) . ' حرف والمسموح ١٢٠', 422);
        }
        $phone = preg_replace('/\s+/', '', trim((string) ($b['phone'] ?? '')));
        if ($phone !== '' && !preg_match('/^[0-9+]{7,15}$/', $phone)) {
            throw new PharmacyException('رقم التليفون لازم يكون أرقام بس (7 لـ15 رقم)', 422);
        }
        $note = mb_substr(trim((string) ($b['note'] ?? '')), 0, 255);
        $limit = self::money($b['credit_limit'] ?? 0);
        if ($limit < 0) throw new PharmacyException('حد الآجل ما ينفعش يكون بالسالب', 422);
        // The allergy and the pregnancy travel with the customer, so they are on the next invoice too.
        $hasAllergyField = array_key_exists('allergies', $b);
        $allergies = mb_substr(trim((string) ($b['allergies'] ?? '')), 0, 120);
        $hasPregnantField = array_key_exists('pregnant', $b);
        $pregnant = !empty($b['pregnant']) ? 1 : 0;

        if ($id > 0) {
            $this->customer($id);
            if ($phone !== '') {
                $dup = DB::selectOne('SELECT id, name FROM customers WHERE phone=? AND id<>?', [$phone, $id]);
                if ($dup) throw new PharmacyException('التليفون ده متسجل على: ' . $dup->name, 409);
            }
            $before = $this->customer($id);
            DB::update('UPDATE customers SET name=?, phone=?, note=?, credit_limit_cents=?, allergies=?, pregnant=? WHERE id=?',
                [$name, $phone, $note, $limit,
                    $hasAllergyField ? $allergies : (string) ($before['allergies'] ?? ''),
                    $hasPregnantField ? $pregnant : (int) ($before['pregnant'] ?? 0), $id]);
            if ($hasAllergyField && $allergies !== (string) ($before['allergies'] ?? '')) {
                $this->audit((int) $me['id'], 'customer_allergy', $name . ' ' . $allergies);
            }
            if ($hasPregnantField && $pregnant !== (int) ($before['pregnant'] ?? 0)) {
                $this->audit((int) $me['id'], 'customer_pregnant', $name . ' ' . ($pregnant ? 'yes' : 'no'));
            }
            $this->audit((int) $me['id'], 'customer_edit', $name . ' limit ' . number_format($limit / 100, 2, '.', ''));

            return $this->customer($id);
        }
        if ($phone !== '') {
            $dup = DB::selectOne('SELECT id, name FROM customers WHERE phone=?', [$phone]);
            if ($dup) throw new PharmacyException('التليفون ده متسجل على: ' . $dup->name, 409);
        }
        DB::insert('INSERT INTO customers(name,phone,note,credit_limit_cents,allergies,pregnant,active,created_by,at) VALUES(?,?,?,?,?,?,1,?,?)',
            [$name, $phone, $note, $limit, $allergies, $pregnant, (int) $me['id'], self::now()]);
        $newId = (int) DB::getPdo()->lastInsertId();
        $this->audit((int) $me['id'], 'customer_add', $name);

        return $this->customer($newId);
    }

    public function customerActive(array $b, array $me): array
    {
        $id = (int) ($b['id'] ?? 0);
        $c = $this->customer($id);
        $active = !empty($b['active']) ? 1 : 0;
        DB::update('UPDATE customers SET active=? WHERE id=?', [$active, $id]);
        $this->audit((int) $me['id'], 'customer_active', $c['name'] . ' ' . ($active ? 'on' : 'off'));

        return ['id' => $id, 'active' => $active];
    }

    /** A payment against what the customer owes. Never more than the balance. */
    public function customerPay(array $b, array $me): array
    {
        $id = (int) ($b['customer_id'] ?? 0);
        $c = $this->customer($id);
        $amount = self::money($b['amount'] ?? 0);
        if ($amount <= 0) throw new PharmacyException('المبلغ لازم يكون أكبر من صفر', 422);
        if ($amount > $c['balance']) {
            throw new PharmacyException('المبلغ أكبر من اللي عليه (' . number_format($c['balance'] / 100, 2, '.', '') . ' ج.م)', 422);
        }
        $note = mb_substr(trim((string) ($b['note'] ?? '')), 0, 255);
        DB::insert('INSERT INTO customer_ledger(customer_id,at,kind,amount_cents,points,ref,sale_id,note,user_id) VALUES(?,?,?,?,0,?,NULL,?,?)',
            [$id, self::now(), 'payment', -$amount, 'PAY', $note, (int) $me['id']]);
        $this->audit((int) $me['id'], 'customer_payment', $c['name'] . ' ' . number_format($amount / 100, 2, '.', ''));

        return $this->customer($id);
    }

    /** Everything that moved on this customer's account, newest first, for the printed statement. */
    public function customerStatement(int $id): array
    {
        $c = $this->customer($id);
        $ledger = array_map(fn ($r) => ['id' => (int) $r->id, 'at' => self::toLocal($r->at), 'kind' => $r->kind,
            'amount' => (int) $r->amount_cents, 'points' => (int) $r->points, 'ref' => $r->ref,
            'note' => $r->note, 'by' => $r->full_name],
            DB::select('SELECT l.*, u.full_name FROM customer_ledger l LEFT JOIN ph_users u ON u.id=l.user_id
                        WHERE l.customer_id=? ORDER BY l.id DESC LIMIT 200', [$id]));
        $sales = array_map(fn ($r) => ['id' => (int) $r->id, 'ref' => $r->ref, 'net' => (int) $r->net_cents,
            'credit' => (int) $r->credit_cents, 'at' => self::toLocal($r->at)],
            DB::select('SELECT * FROM sales WHERE customer_id=? ORDER BY id DESC LIMIT 30', [$id]));

        return ['customer' => $c, 'ledger' => $ledger, 'sales' => $sales];
    }

    private function ledger(int $customerId, string $kind, int $amount, int $points, string $ref, ?int $saleId, array $me): void
    {
        DB::insert('INSERT INTO customer_ledger(customer_id,at,kind,amount_cents,points,ref,sale_id,note,user_id) VALUES(?,?,?,?,?,?,?,?,?)',
            [$customerId, self::now(), $kind, $amount, $points, $ref, $saleId, '', (int) $me['id']]);
    }

    // -------------------------------------------------------------- barcodes

    /** Put a barcode on an item. Only the barcode moves: price, cost and stock stay as they are. */
    public function barcodeSave(array $b, array $me): array
    {
        $drugId = (int) ($b['drug_id'] ?? 0);
        $drug = $this->drug($drugId);
        $code = Barcode::sanitize((string) ($b['code'] ?? ''));
        $other = DB::selectOne('SELECT id, name_en FROM drugs WHERE barcode=? AND id<>?', [$code, $drugId]);
        if ($other) throw new PharmacyException('الباركود ده متسجل قبل كده على: ' . $other->name_en, 409);
        DB::update('UPDATE drugs SET barcode=? WHERE id=?', [$code, $drugId]);
        $this->audit((int) $me['id'], 'barcode', $drug['name_en'] . ' -> ' . $code);

        return ['id' => $drugId, 'code' => $code, 'name_en' => $drug['name_en']];
    }

    /** An internal code for an item that has no barcode from the factory: P + the item number. */
    public function barcodeInternal(array $b, array $me): array
    {
        $drugId = (int) ($b['drug_id'] ?? 0);
        $drug = $this->drug($drugId);
        if (!empty($drug['barcode'])) {
            return ['id' => $drugId, 'code' => $drug['barcode'], 'name_en' => $drug['name_en'], 'already' => true];
        }

        return $this->barcodeSave(['drug_id' => $drugId, 'code' => 'P' . str_pad((string) $drugId, 6, '0', STR_PAD_LEFT)], $me);
    }

    /** Is this barcode free, or already on an item? */
    public function barcodeLookup(string $code): array
    {
        $code = preg_replace('/\s+/', '', mb_strtoupper(trim($code)));
        if ($code === '') return ['found' => false, 'code' => ''];
        $r = DB::selectOne('SELECT id, name_en, name_ar, price_cents, barcode FROM drugs WHERE barcode=?', [$code]);
        if (!$r) return ['found' => false, 'code' => $code];

        return ['found' => true, 'code' => $code, 'drug' => ['id' => (int) $r->id, 'name_en' => $r->name_en,
            'name_ar' => $r->name_ar, 'price' => (int) $r->price_cents]];
    }

    /** Everything the label needs: name, price, barcode and the bars themselves. */
    public function barcodeLabel(int $drugId): array
    {
        $d = $this->drug($drugId);
        if (empty($d['barcode'])) {
            throw new PharmacyException('الصنف ده مالوش باركود. سجّل باركود الأول أو استخدم الباركود الداخلي.', 422);
        }

        return ['name_en' => $d['name_en'], 'name_ar' => $d['name_ar'], 'price' => $d['price'],
            'code' => $d['barcode'], 'svg' => Barcode::code39($d['barcode'])];
    }

    /** Rows of a distributor file: "barcode,name" or "barcode,item id", one per line. */
    private function barcodeFileRows(string $csv): array
    {
        if (strlen($csv) > 3000000) throw new PharmacyException('الملف كبير أوي (3 ميجا كحد أقصى)', 422);
        $lines = preg_split('/\r\n|\r|\n/', trim($csv));
        $out = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') continue;
            $parts = str_getcsv($line);
            if (count($parts) < 2) continue;
            $code = preg_replace('/\s+/', '', mb_strtoupper(trim($parts[0])));
            $name = trim($parts[1]);
            if ($code === '' || $name === '') continue;
            if ($i === 0 && preg_match('/barcode|code|باركود/i', $parts[0])) continue;   // a header row
            $out[] = ['line' => $i + 1, 'code' => $code, 'name' => $name];
        }

        return $out;
    }

    /** What the distributor file would do, without writing anything. */
    public function barcodeImportPreview(string $csv): array
    {
        $rows = $this->barcodeFileRows($csv);
        $ready = 0; $unmatched = 0; $conflicts = 0; $sample = [];
        $seen = [];
        foreach ($rows as $r) {
            [$status, $drug, $drugName] = $this->barcodeRowStatus($r, $seen);
            $seen[$r['code']] = true;
            if ($status === 'ready') $ready++;
            elseif ($status === 'unmatched') $unmatched++;
            else $conflicts++;
            if (count($sample) < 100) {
                $sample[] = ['line' => $r['line'], 'code' => $r['code'], 'name' => $r['name'],
                    'drug' => $drugName, 'status' => $status];
            }
        }

        return ['rows' => count($rows), 'ready' => $ready, 'unmatched' => $unmatched,
            'conflicts' => $conflicts, 'sample' => $sample];
    }

    /** Write the barcodes the file matched. Anything unclear is skipped and stays in the report. */
    public function barcodeImportCommit(string $csv, array $me): array
    {
        $rows = $this->barcodeFileRows($csv);
        $updated = 0;
        $seen = [];
        DB::transaction(function () use ($rows, &$updated, &$seen) {
            foreach ($rows as $r) {
                [$status, $drugId] = $this->barcodeRowStatus($r, $seen);
                $seen[$r['code']] = true;
                if ($status !== 'ready' || $drugId === null) continue;
                DB::update('UPDATE drugs SET barcode=? WHERE id=?', [$r['code'], $drugId]);
                $updated++;
            }
        });
        if ($updated > 0) $this->audit((int) $me['id'], 'barcode_import', $updated . ' barcodes from a file');

        return ['updated' => $updated, 'skipped' => count($rows) - $updated];
    }

    /** ready / unmatched / conflict / duplicate, plus the drug id when the row found one. */
    private function barcodeRowStatus(array $r, array $seen): array
    {
        $drug = null;
        if (ctype_digit($r['name'])) {
            $drug = DB::selectOne('SELECT id, name_en, barcode FROM drugs WHERE id=?', [(int) $r['name']]);
        }
        if (!$drug) {
            $drug = DB::selectOne('SELECT id, name_en, barcode FROM drugs WHERE UPPER(name_en)=?', [mb_strtoupper($r['name'])]);
        }
        if (!$drug) return ['unmatched', null, null];
        $id = (int) $drug->id;
        $name = $drug->name_en;
        if (isset($seen[$r['code']])) return ['duplicate', $id, $name];
        if (!preg_match('/^[0-9A-Z\-]{4,32}$/', $r['code'])) return ['conflict', $id, $name];
        $other = DB::selectOne('SELECT id FROM drugs WHERE barcode=? AND id<>?', [$r['code'], $id]);
        if ($other) return ['conflict', $id, $name];
        $current = (string) ($drug->barcode ?? '');
        if ($current !== '' && mb_strtoupper($current) !== $r['code']) return ['conflict', $id, $name];

        return ['ready', $id, $name];
    }

    /**
     * What the item names say about form, pack and strength, against what is stored. Read only:
     * the shop sees every change before any of it is written.
     */
    public function derivePreview(string $q = '', int $limit = 200): array
    {
        $limit = max(1, min($limit, 500));
        $sql = 'SELECT id, name_en, dosage_form, pack_size, pack_unit, strength FROM drugs';
        $args = [];
        if ($q !== '') {
            $sql .= ' WHERE name_en LIKE ? OR name_ar LIKE ?';
            $args = ['%' . $q . '%', '%' . $q . '%'];
        }
        $byField = ['dosage_form' => 0, 'pack_size' => 0, 'pack_unit' => 0, 'strength' => 0];
        $scanned = 0; $changed = 0; $noForm = 0; $rows = [];
        foreach (DB::select($sql . ' ORDER BY name_en', $args) as $r) {
            $scanned++;
            $d = DrugName::parse($r->name_en);
            if ($d['dosage_form'] === null) $noForm++;
            $before = ['dosage_form' => $r->dosage_form, 'pack_size' => $r->pack_size === null ? null : (int) $r->pack_size,
                'pack_unit' => $r->pack_unit, 'strength' => $r->strength];
            $fields = [];
            foreach ($byField as $f => $n) {
                if ($d[$f] === null || (string) $d[$f] === (string) $before[$f]) continue;
                $byField[$f]++;
                $fields[] = $f;
            }
            if (!$fields) continue;
            $changed++;
            if (count($rows) < $limit) {
                $rows[] = ['id' => (int) $r->id, 'name_en' => $r->name_en, 'before' => $before,
                    'after' => $d, 'fields' => $fields];
            }
        }

        return ['scanned' => $scanned, 'changed' => $changed, 'by_field' => $byField,
            'no_form' => $noForm, 'rows' => $rows];
    }

    /** Write the fields the names gave us. Stock, batches and invoices are not touched. */
    public function deriveApply(array $me): array
    {
        $byField = ['dosage_form' => 0, 'pack_size' => 0, 'pack_unit' => 0, 'strength' => 0];
        $updated = 0;
        $batch = [];
        foreach (DB::select('SELECT id, name_en, dosage_form, pack_size, pack_unit, strength FROM drugs') as $r) {
            $d = DrugName::parse($r->name_en);
            $set = [];
            $args = [];
            foreach ($byField as $f => $n) {
                if ($d[$f] === null) continue;
                $old = $f === 'pack_size' ? ($r->pack_size === null ? null : (int) $r->pack_size) : $r->$f;
                if ((string) $d[$f] === (string) $old) continue;
                $set[] = $f . '=?';
                $args[] = $d[$f];
                $byField[$f]++;
            }
            if (!$set) continue;
            $args[] = (int) $r->id;
            $batch[] = ['sql' => 'UPDATE drugs SET ' . implode(',', $set) . ' WHERE id=?', 'args' => $args];
            $updated++;
            if (count($batch) >= 300) {
                $this->runBatch($batch);
                $batch = [];
            }
        }
        if ($batch) $this->runBatch($batch);
        if ($updated > 0) {
            $this->audit((int) $me['id'], 'catalog_derive', $updated . ' drugs filled from the name: form '
                . $byField['dosage_form'] . ', pack ' . $byField['pack_size'] . ', strength ' . $byField['strength']);
        }

        return ['updated' => $updated, 'by_field' => $byField];
    }

    private function runBatch(array $batch): void
    {
        DB::transaction(function () use ($batch) {
            foreach ($batch as $b) DB::update($b['sql'], $b['args']);
        });
    }

    /**
     * The count sheet: every drug with a balance and the batches under it, so a shelf can be
     * counted against the system on paper or on screen.
     */
    public function countSheet(string $q = '', int $limit = 300, bool $withCost = true): array
    {
        $limit = max(1, min($limit, 1000));
        $where = 'd.active=1';
        $args = [];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where .= ' AND (d.name_en LIKE ? OR d.name_ar LIKE ? OR d.barcode LIKE ?)';
            $args = [$like, $like, $like];
        }
        $drugs = DB::select("SELECT d.id, d.name_en, d.name_ar, d.barcode, d.min_stock,
                             COALESCE((SELECT SUM(b.qty_on_hand) FROM batches b WHERE b.drug_id=d.id),0) qty
                             FROM drugs d WHERE $where ORDER BY (qty = 0), d.name_en LIMIT " . $limit, $args);
        if (!$drugs) return [];
        $ids = implode(',', array_map(fn ($r) => (int) $r->id, $drugs));
        $batches = DB::select("SELECT id, drug_id, batch_no, expiry, qty_on_hand, cost_cents FROM batches
                               WHERE drug_id IN ($ids) AND qty_on_hand > 0 ORDER BY drug_id, expiry");
        $byDrug = [];
        foreach ($batches as $b) {
            $row = ['id' => (int) $b->id, 'batch_no' => $b->batch_no, 'expiry' => $b->expiry,
                'qty_on_hand' => (int) $b->qty_on_hand];
            if ($withCost) $row['cost_price'] = (int) $b->cost_cents;
            $byDrug[(int) $b->drug_id][] = $row;
        }
        $out = [];
        foreach ($drugs as $d) {
            $id = (int) $d->id;
            $out[] = ['id' => $id, 'name_en' => $d->name_en, 'name_ar' => $d->name_ar, 'barcode' => $d->barcode,
                'min_stock' => (int) $d->min_stock, 'qty' => (int) $d->qty, 'batches' => $byDrug[$id] ?? []];
        }

        return $out;
    }

    /**
     * Post a stocktake. Every batch counted differently is adjusted in one transaction, each with
     * its own movement, so the variance trail says what was counted and why.
     */
    public function countApply(array $b, array $me): array
    {
        $note = trim((string) ($b['note'] ?? ''));
        $lines = $b['lines'] ?? [];
        if (!is_array($lines)) throw new PharmacyException('سطور الجرد مش صحيحة', 422);
        $counted = [];
        foreach ($lines as $l) {
            if (!is_array($l)) continue;
            $batchId = (int) ($l['batch_id'] ?? 0);
            $v = $l['counted_qty'] ?? null;
            if ($batchId <= 0 || $v === null || $v === '') continue;
            $n = (int) $v;
            if ($n < 0) throw new PharmacyException('الكمية المعدودة ما ينفعش تكون بالسالب', 422);
            $counted[$batchId] = $n;
        }
        if (!$counted) throw new PharmacyException('اكتب كمية معدودة لسطر واحد على الأقل', 422);
        if (count($counted) > 2000) throw new PharmacyException('سطور الجرد كتير (٢٠٠٠ سطر كحد أقصى)', 422);

        return DB::transaction(function () use ($counted, $note, $me) {
            $reason = 'جرد' . ($note !== '' ? ': ' . $note : '');
            $adjusted = 0; $same = 0; $gain = 0; $loss = 0; $value = 0; $rows = [];
            foreach ($counted as $batchId => $n) {
                $batch = DB::selectOne('SELECT * FROM batches WHERE id=?', [$batchId]);
                if (!$batch) throw new PharmacyException('التشغيلة مش موجودة: ' . $batchId, 404);
                $diff = $n - (int) $batch->qty_on_hand;
                if ($diff === 0) { $same++; continue; }
                DB::update('UPDATE batches SET qty_on_hand=? WHERE id=?', [$n, $batchId]);
                $this->move('adjustment', (int) $batch->drug_id, $batchId, $diff, 0, (int) $batch->cost_cents,
                    'COUNT', '', $reason, null, null, null, (int) $me['id']);
                $value += $diff * (int) $batch->cost_cents;
                if ($diff > 0) $gain += $diff; else $loss -= $diff;
                $adjusted++;
                $rows[] = ['batch_id' => $batchId, 'drug_id' => (int) $batch->drug_id, 'diff' => $diff];
            }
            $this->audit((int) $me['id'], 'count', $reason . ' · ' . $adjusted . ' adjusted, ' . $gain . ' found, ' . $loss . ' missing');

            return ['adjusted' => $adjusted, 'unchanged' => $same, 'gain' => $gain, 'loss' => $loss,
                'value' => $value, 'rows' => $rows];
        });
    }

    /** The drugs sold most recently, for the quick buttons above the cart. */
    public function recentItems(int $limit = 12): array
    {
        $limit = max(1, min($limit, 30));
        $rows = DB::select("SELECT d.id, d.name_en, d.name_ar, d.price_cents, d.strips_per_box, MAX(m.id) last
                            FROM stock_movements m JOIN drugs d ON d.id=m.drug_id
                            WHERE m.type='sale' GROUP BY d.id ORDER BY last DESC LIMIT " . $limit);

        return array_map(fn ($r) => ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
            'price' => (int) $r->price_cents, 'strips_per_box' => $r->strips_per_box === null ? null : (int) $r->strips_per_box],
            $rows);
    }

    public function sales(int $limit = 50, string $q = ''): array
    {
        $sql = 'SELECT s.*, u.full_name cashier FROM sales s LEFT JOIN ph_users u ON u.id=s.created_by WHERE 1=1';
        $args = [];
        if (trim($q) !== '') {
            $sql .= ' AND (s.ref LIKE ? OR s.customer LIKE ?)';
            $args[] = '%' . trim($q) . '%';
            $args[] = '%' . trim($q) . '%';
        }
        $sql .= ' ORDER BY s.id DESC LIMIT ' . max(1, min($limit, 200));

        return array_map(fn ($r) => ['id' => (int) $r->id, 'ref' => $r->ref, 'customer' => $r->customer,
            'gross' => (int) $r->gross_cents, 'net' => (int) $r->net_cents, 'at' => self::toLocal($r->at), 'cashier' => $r->cashier],
            DB::select($sql, $args));
    }

    public function movementOut(object $m): array
    {
        return ['id' => (int) $m->id, 'at' => self::toLocal($m->at), 'type' => $m->type, 'drug_id' => (int) $m->drug_id,
            'batch_id' => (int) $m->batch_id, 'qty' => (int) $m->qty,
            'unit_price' => (int) $m->unit_price_cents, 'unit_cost' => (int) $m->unit_cost_cents,
            'ref' => $m->ref, 'party' => $m->party, 'note' => $m->note,
            'sale_id' => $m->sale_id === null ? null : (int) $m->sale_id,
            'returns_movement_id' => $m->returns_movement_id === null ? null : (int) $m->returns_movement_id,
            'name_en' => $m->name_en ?? null, 'name_ar' => $m->name_ar ?? null,
            'expiry' => $m->expiry ?? null, 'batch_no' => $m->batch_no ?? null,
            'pack_qty' => max(1, (int) ($m->pack_qty ?? 1)), 'unit' => (string) ($m->unit ?? ''),
            'amount' => (int) ($m->amount_cents ?? 0),
            // what the cashier typed: 2 boxes, not the 40 strips they took off the shelf
            'qty_sold' => max(1, (int) ($m->pack_qty ?? 1)) > 1
                ? intdiv(abs((int) $m->qty), max(1, (int) ($m->pack_qty ?? 1))) : abs((int) $m->qty)];
    }

    private function move(string $type, int $drugId, int $batchId, int $qty, int $unitPrice, int $unitCost,
                         string $ref, string $party, string $note, ?int $purchaseId, ?int $saleId,
                         ?int $returnsId, int $userId, int $amount = 0, int $packQty = 1, string $unit = ''): int
    {
        if ($qty === 0) throw new PharmacyException('حركة المخزون ما ينفعش تكون صفر', 422);
        DB::insert('INSERT INTO stock_movements(at,type,drug_id,batch_id,qty,unit_price_cents,unit_cost_cents,ref,party,note,purchase_id,sale_id,returns_movement_id,user_id,amount_cents,pack_qty,unit) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
            [self::now(), $type, $drugId, $batchId, $qty, $unitPrice, $unitCost, $ref, $party, mb_substr($note, 0, 255), $purchaseId, $saleId, $returnsId, $userId,
                $amount, max(1, $packQty), mb_substr($unit, 0, 12)]);

        return (int) DB::getPdo()->lastInsertId();
    }

    // ----------------------------------------------------------- dose labels

    /** The Arabic instructions for one item on an invoice: what, how often, when, and for how long. */
    /**
     * The dose a form is measured in. A syrup is millilitres and a tablet is tablets, so the sticker
     * never tells a patient to take "one tablet" of a bottle.
     */
    public function doseUnits(string $form): array
    {
        $map = [
            'tab' => ['نص قرص', 'قرص', 'قرصين'],
            'cap' => ['كبسولة', 'كبسولتين'],
            'syrup' => ['2.5 مل', '5 مل', '10 مل', '15 مل'],
            'susp' => ['2.5 مل', '5 مل', '10 مل', '15 مل'],
            'sol' => ['2.5 مل', '5 مل', '10 مل'],
            'drops' => ['نقطة', 'نقطتين', '5 مل'],
            'inj' => ['أمبول', 'فيال'], 'amp' => ['أمبول'], 'vial' => ['فيال'],
            'supp' => ['لبوسة', 'لبوستين'],
            'cream' => ['طبقة رقيقة'], 'oint' => ['طبقة رقيقة'], 'gel' => ['طبقة رقيقة'], 'lotion' => ['دهان'],
            'spray' => ['بخة', 'بختين'], 'inhaler' => ['بخة', 'بختين'],
            'sachet' => ['كيس', 'كيسين'], 'powder' => ['كيس', 'كيسين'],
            'mouthwash' => ['غرغرة'], 'shampoo' => ['استخدام خارجي'], 'soap' => ['استخدام خارجي'],
            'patch' => ['لاصقة'],
        ];
        $key = strtolower(trim($form));

        // a drug whose form is not recorded keeps every unit open, so an old label can still be edited
        return $map[$key] ?? ['نص قرص', 'قرص', 'قرصين', 'كبسولة', 'كبسولتين', '2.5 مل', '5 مل', '10 مل',
            '15 مل', 'نقطة', 'نقطتين', 'بخة', 'بختين', 'لبوسة', 'لبوستين', 'كيس', 'كيسين'];
    }

    /** What the sticker can say for this item, so the screen offers the right units. */
    public function doseOptions(int $drugId): array
    {
        $d = $this->drug($drugId);
        $form = (string) ($d['form'] ?? '');
        $units = $this->doseUnits($form);

        return ['drug_id' => (int) $d['id'], 'name_en' => $d['name_en'], 'form' => $form,
            'units' => $units, 'default' => $units[1] ?? $units[0]];
    }

    public function doseSave(array $b, array $me): array
    {
        $saleId = (int) ($b['sale_id'] ?? 0);
        $drugId = (int) ($b['drug_id'] ?? 0);
        $sale = DB::selectOne('SELECT id, ref FROM sales WHERE id=?', [$saleId]);
        if (!$sale) throw new PharmacyException('الفاتورة مش موجودة', 404);
        $sold = DB::selectOne("SELECT id FROM stock_movements WHERE sale_id=? AND drug_id=? LIMIT 1", [$saleId, $drugId]);
        if (!$sold) throw new PharmacyException('الصنف ده مش في الفاتورة', 422);

        $dose = mb_substr(trim((string) ($b['dose'] ?? '')), 0, 40);
        $drug = $this->drug($drugId);
        $allowed = $this->doseUnits((string) ($drug['form'] ?? ''));
        if ($dose !== '' && !in_array($dose, $allowed, true)) {
            throw new PharmacyException('الجرعة لازم تكون من: ' . implode(' / ', $allowed), 422);
        }
        $times = (int) ($b['times'] ?? 0);
        if ($times < 0 || $times > 6) throw new PharmacyException('عدد المرات لازم يكون من 0 إلى 6', 422);
        $timing = mb_substr(trim((string) ($b['timing'] ?? '')), 0, 40);
        $days = (int) ($b['days'] ?? 0);
        if ($days < 0 || $days > 365) throw new PharmacyException('عدد الأيام لازم يكون من 0 إلى 365', 422);
        $note = mb_substr(trim((string) ($b['note'] ?? '')), 0, 80);

        $row = ['dose' => $dose, 'times' => $times, 'timing' => $timing, 'days' => $days, 'note' => $note,
            'user_id' => (int) $me['id'], 'at' => self::now()];
        $have = DB::selectOne('SELECT id FROM dose_labels WHERE sale_id=? AND drug_id=?', [$saleId, $drugId]);
        if ($have) {
            DB::update('UPDATE dose_labels SET dose=?,times=?,timing=?,days=?,note=?,user_id=?,at=? WHERE id=?',
                [$dose, $times, $timing, $days, $note, (int) $me['id'], self::now(), (int) $have->id]);
        } else {
            DB::insert('INSERT INTO dose_labels(sale_id,drug_id,dose,times,timing,days,note,user_id,at) VALUES(?,?,?,?,?,?,?,?,?)',
                [$saleId, $drugId, $dose, $times, $timing, $days, $note, (int) $me['id'], self::now()]);
        }
        $this->audit((int) $me['id'], 'dose_label', $sale->ref . ' #' . $drugId . ' ' . $dose . ' x' . $times . ' ' . $timing . ' ' . $days . 'd');

        return $this->doseLabels($saleId);
    }

    /** Every sticker on an invoice, with the drug name and the patient it is for. */
    public function doseLabels(int $saleId): array
    {
        $sale = DB::selectOne('SELECT id, ref, customer, at FROM sales WHERE id=?', [$saleId]);

        return ['sale' => $sale ? ['id' => (int) $sale->id, 'ref' => $sale->ref, 'customer' => (string) $sale->customer,
            'at' => self::toLocal($sale->at)] : null,
            'rows' => array_map(fn ($r) => ['id' => (int) $r->id, 'drug_id' => (int) $r->drug_id,
                'name_en' => (string) $r->name_en, 'name_ar' => (string) $r->name_ar, 'dose' => (string) $r->dose,
                'times' => (int) $r->times, 'timing' => (string) $r->timing, 'days' => (int) $r->days,
                'note' => (string) $r->note, 'at' => self::toLocal($r->at)],
                DB::select('SELECT l.*, d.name_en, d.name_ar FROM dose_labels l LEFT JOIN drugs d ON d.id=l.drug_id
                            WHERE l.sale_id=? ORDER BY l.id', [$saleId]))];
    }

    public function doseDelete(int $id, array $me): array
    {
        $row = DB::selectOne('SELECT * FROM dose_labels WHERE id=?', [$id]);
        if (!$row) throw new PharmacyException('الإرشادات مش موجودة', 404);
        DB::delete('DELETE FROM dose_labels WHERE id=?', [$id]);
        $this->audit((int) $me['id'], 'dose_label_delete', '#' . $id);

        return ['deleted' => true];
    }

    // ------------------------------------------------------------ tax invoice

    /** The sale as a tax invoice: seller's registration, the buyer's number, and the VAT split. */
    /**
     * $vatPct is the rate the invoice is asked for (a customer who needs a rate other than the shop
     * default). Left null, the shop setting is used.
     */
    public function taxInvoice(int $saleId, bool $withCost = true, ?int $vatPct = null): array
    {
        $s = DB::selectOne('SELECT s.*, u.full_name cashier FROM sales s LEFT JOIN ph_users u ON u.id=s.created_by WHERE s.id=?', [$saleId]);
        if (!$s) throw new PharmacyException('الفاتورة مش موجودة', 404);
        $lines = array_map(fn ($m) => $this->movementOut($m),
            DB::select('SELECT m.*, d.name_en, d.name_ar FROM stock_movements m LEFT JOIN drugs d ON d.id=m.drug_id
                        WHERE m.sale_id=? AND m.qty<0 ORDER BY m.id', [$saleId]));

        $set = $this->settings();
        $asked = $vatPct === null ? (int) ($set['vat_pct'] ?? 0) : $vatPct;
        if ($asked < 0 || $asked > 100) throw new PharmacyException('نسبة الضريبة لازم تكون من ٠ لـ١٠٠', 422);
        $pct = $asked;
        $net = (int) $s->net_cents;
        // The shelf price is what the customer pays, so the tax is the part of it, not an addition to it.
        $vat = $pct > 0 ? (int) round($net * $pct / (100 + $pct)) : 0;

        $out = ['id' => (int) $s->id, 'ref' => (string) $s->ref, 'at' => (string) self::toLocal($s->at),
            'customer' => (string) $s->customer, 'buyer_tax_id' => (string) ($s->buyer_tax_id ?? ''),
            'gross' => (int) $s->gross_cents, 'discount' => (int) $s->gross_cents - $net, 'net' => $net,
            'vat_pct' => $pct, 'vat' => $vat, 'subtotal' => $net - $vat,
            'seller' => ['name' => (string) ($set['pharmacy_name'] ?? ''), 'address' => (string) ($set['pharmacy_address'] ?? ''),
                'phone' => (string) ($set['pharmacy_phone'] ?? ''), 'tax_id' => (string) ($set['tax_id'] ?? ''),
                'commercial_register' => (string) ($set['commercial_register'] ?? '')],
            'lines' => $withCost ? $lines : array_map([self::class, 'withoutCost'], $lines)];

        return $out;
    }

    /** The buyer's tax registration number, for the invoices that need one. */
    public function saleTaxSave(array $b, array $me): array
    {
        $saleId = (int) ($b['sale_id'] ?? 0);
        $taxId = trim((string) ($b['buyer_tax_id'] ?? ''));
        if ($taxId !== '' && !preg_match('/^[0-9A-Za-z\-]{3,30}$/', $taxId)) {
            throw new PharmacyException('الرقم الضريبي للعميل مش صحيح', 422);
        }
        $s = DB::selectOne('SELECT id, ref FROM sales WHERE id=?', [$saleId]);
        if (!$s) throw new PharmacyException('الفاتورة مش موجودة', 404);
        DB::update('UPDATE sales SET buyer_tax_id=? WHERE id=?', [$taxId, $saleId]);
        $this->audit((int) $me['id'], 'sale_tax', $s->ref . ' ' . $taxId);

        return ['sale_id' => $saleId, 'buyer_tax_id' => $taxId];
    }

    // ------------------------------------------------------------ destructions

    /** The expired batches still sitting on the shelf, ready to be written off. */
    public function destroyCandidates(): array
    {
        $today = self::today();
        $rows = DB::select('SELECT b.id, b.batch_no, b.expiry, b.qty_on_hand, b.cost_cents,
                       d.id drug_id, d.name_en, d.name_ar
                FROM batches b JOIN drugs d ON d.id=b.drug_id
                WHERE b.qty_on_hand>0 AND b.expiry < ? ORDER BY b.expiry, d.name_en', [$today]);

        return array_map(fn ($r) => ['batch_id' => (int) $r->id, 'drug_id' => (int) $r->drug_id,
            'name_en' => (string) $r->name_en, 'name_ar' => (string) $r->name_ar, 'batch_no' => (string) $r->batch_no,
            'expiry' => (string) $r->expiry, 'qty_on_hand' => (int) $r->qty_on_hand,
            'value' => (int) $r->qty_on_hand * (int) $r->cost_cents], $rows);
    }

    /** Write off the chosen batches in one numbered document and take them off the shelf. */
    public function destroySave(array $b, array $me): array
    {
        $reason = (string) ($b['reason'] ?? 'expired');
        if (!in_array($reason, ['expired', 'damaged', 'recall'], true)) {
            throw new PharmacyException('سبب الإتلاف مش معروف', 422);
        }
        $note = mb_substr(trim((string) ($b['note'] ?? '')), 0, 255);
        $witness = mb_substr(trim((string) ($b['witness'] ?? '')), 0, 120);
        $lines = is_array($b['lines'] ?? null) ? $b['lines'] : [];
        if (!$lines) throw new PharmacyException('اختار صنف واحد على الأقل', 422);
        $today = self::today();

        return DB::transaction(function () use ($reason, $note, $witness, $lines, $today, $me) {
            $ref = $this->nextRef('D');
            DB::insert('INSERT INTO destructions(ref,at,user_id,reason,note,witness,items,qty,value_cents) VALUES(?,?,?,?,?,?,0,0,0)',
                [$ref, self::now(), (int) $me['id'], $reason, $note, $witness]);
            $docId = (int) DB::getPdo()->lastInsertId();

            $items = 0;
            $totalQty = 0;
            $value = 0;
            foreach ($lines as $line) {
                $batchId = (int) ($line['batch_id'] ?? 0);
                $qty = (int) ($line['qty'] ?? 0);
                $batch = DB::selectOne('SELECT * FROM batches WHERE id=?', [$batchId]);
                if (!$batch) throw new PharmacyException('التشغيلة مش موجودة', 404);
                if ($qty <= 0) throw new PharmacyException('الكمية لازم تكون أكبر من صفر', 422);
                if ($qty > (int) $batch->qty_on_hand) {
                    throw new PharmacyException('التشغيلة فيها ' . $batch->qty_on_hand . ' بس', 409);
                }
                if ($reason === 'expired' && (string) $batch->expiry >= $today) {
                    throw new PharmacyException('التشغيلة ' . $batch->batch_no . ' لسه مش منتهية (' . $batch->expiry . ')', 422);
                }

                DB::update('UPDATE batches SET qty_on_hand=qty_on_hand-? WHERE id=?', [$qty, $batchId]);
                $this->move('destroy', (int) $batch->drug_id, $batchId, -$qty, 0, (int) $batch->cost_cents,
                    $ref, '', $reason, null, null, null, (int) $me['id']);
                DB::insert('INSERT INTO destruction_lines(destruction_id,batch_id,drug_id,batch_no,expiry,qty,cost_cents) VALUES(?,?,?,?,?,?,?)',
                    [$docId, $batchId, (int) $batch->drug_id, (string) $batch->batch_no, (string) $batch->expiry, $qty, (int) $batch->cost_cents]);

                $items++;
                $totalQty += $qty;
                $value += $qty * (int) $batch->cost_cents;
            }
            DB::update('UPDATE destructions SET items=?,qty=?,value_cents=? WHERE id=?', [$items, $totalQty, $value, $docId]);
            $this->audit((int) $me['id'], 'destroy', $ref . ' ' . $items . ' items ' . $totalQty . ' units ' . ($value / 100));

            return $this->destroyGet($docId);
        });
    }

    public function destroyGet(int $id): array
    {
        $doc = DB::selectOne('SELECT x.*, u.full_name, u.username FROM destructions x
                LEFT JOIN ph_users u ON u.id=x.user_id WHERE x.id=?', [$id]);
        if (!$doc) throw new PharmacyException('مستند الإتلاف مش موجود', 404);

        return $this->destroyOut($doc);
    }

    public function destroyList(int $limit = 50): array
    {
        $limit = max(1, min($limit, 200));

        return array_map(fn ($r) => ['id' => (int) $r->id, 'ref' => (string) $r->ref, 'at' => (string) self::toLocal($r->at),
            'reason' => (string) $r->reason, 'items' => (int) $r->items, 'qty' => (int) $r->qty,
            'value' => (int) $r->value_cents, 'witness' => (string) $r->witness,
            'by' => (string) ($r->full_name ?: $r->username)],
            DB::select('SELECT x.*, u.full_name, u.username FROM destructions x
                LEFT JOIN ph_users u ON u.id=x.user_id ORDER BY x.id DESC LIMIT ' . $limit));
    }

    private function destroyOut(object $doc): array
    {
        $lines = array_map(fn ($r) => ['id' => (int) $r->id, 'batch_id' => (int) $r->batch_id,
            'drug_id' => (int) $r->drug_id, 'name_en' => (string) ($r->name_en ?? ''), 'name_ar' => (string) ($r->name_ar ?? ''),
            'batch_no' => (string) $r->batch_no, 'expiry' => (string) $r->expiry, 'qty' => (int) $r->qty,
            'cost' => (int) $r->cost_cents, 'value' => (int) $r->qty * (int) $r->cost_cents],
            DB::select('SELECT l.*, d.name_en, d.name_ar FROM destruction_lines l
                LEFT JOIN drugs d ON d.id=l.drug_id WHERE l.destruction_id=? ORDER BY l.id', [(int) $doc->id]));

        return ['id' => (int) $doc->id, 'ref' => (string) $doc->ref, 'at' => (string) self::toLocal($doc->at),
            'reason' => (string) $doc->reason, 'note' => (string) $doc->note, 'witness' => (string) $doc->witness,
            'items' => (int) $doc->items, 'qty' => (int) $doc->qty, 'value' => (int) $doc->value_cents,
            'by' => (string) ($doc->full_name ?: $doc->username), 'lines' => $lines];
    }

    // ---------------------------------------------------------- prescriptions

    /** Keep the photo of the prescription with the invoice, on this machine only. */
    public function prescriptionSave(int $saleId, $file, array $me): array
    {
        $sale = DB::selectOne('SELECT id, ref FROM sales WHERE id=?', [$saleId]);
        if (!$sale) throw new PharmacyException('الفاتورة مش موجودة', 404);
        if (!$file || !$file->isValid()) throw new PharmacyException('اختار صورة الروشتة الأول', 422);
        $mime = (string) $file->getMimeType();
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/heic' => 'heic'][$mime] ?? null;
        if ($ext === null) throw new PharmacyException('الملف لازم يكون صورة (JPG أو PNG أو WEBP)', 422);
        if ((int) $file->getSize() > 8 * 1024 * 1024) throw new PharmacyException('الصورة أكبر من 8 ميجا', 422);

        $root = (string) config('pharmacy.rx_dir');
        $sub = date('Y/m');
        $name = $saleId . '-' . bin2hex(random_bytes(4)) . '.' . $ext;
        $dir = $root . '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new PharmacyException('مش قادر أكتب في مجلد الروشتات: ' . $dir, 500);
        }
        $file->move($dir, $name);
        $rel = $sub . '/' . $name;
        DB::insert('INSERT INTO prescriptions(sale_id,path,mime,bytes,user_id,at) VALUES(?,?,?,?,?,?)',
            [$saleId, $rel, $mime, (int) @filesize($dir . '/' . $name), (int) $me['id'], self::now()]);
        $this->audit((int) $me['id'], 'prescription', $sale->ref . ' ' . $rel);

        return $this->prescriptionGet($saleId);
    }

    /** The photos on one invoice, newest first. */
    public function prescriptionGet(int $saleId): array
    {
        return ['rows' => array_map(fn ($r) => ['id' => (int) $r->id, 'url' => '/api/prescription/' . $r->id,
            'at' => $r->at, 'by' => $r->full_name, 'bytes' => (int) $r->bytes],
            DB::select('SELECT p.*, u.full_name FROM prescriptions p LEFT JOIN ph_users u ON u.id=p.user_id
                        WHERE p.sale_id=? ORDER BY p.id DESC', [$saleId]))];
    }

    /** One photo row, with where the file actually is. */
    public function prescriptionRow(int $id): ?array
    {
        $r = DB::selectOne('SELECT * FROM prescriptions WHERE id=?', [$id]);
        if (!$r) return null;
        $path = (string) config('pharmacy.rx_dir') . '/' . $r->path;

        return ['id' => (int) $r->id, 'sale_id' => (int) $r->sale_id, 'mime' => (string) $r->mime,
            'path' => $path, 'exists' => is_file($path)];
    }

    public function prescriptionDelete(int $id, array $me): array
    {
        $row = $this->prescriptionRow($id);
        if (!$row) throw new PharmacyException('الصورة مش موجودة', 404);
        DB::delete('DELETE FROM prescriptions WHERE id=?', [$id]);
        if ($row['exists']) @unlink($row['path']);
        $this->audit((int) $me['id'], 'prescription_delete', '#' . $id);

        return ['deleted' => true];
    }

    // -------------------------------------------------------------- returns

    /** How many units of a sold line can still come back. */
    public function returnableQty(int $saleMovementId): int
    {
        $m = DB::selectOne("SELECT * FROM stock_movements WHERE id=? AND type='sale'", [$saleMovementId]);
        if (!$m) return 0;
        $done = (int) DB::selectOne('SELECT COALESCE(SUM(qty),0) s FROM stock_movements WHERE returns_movement_id=?', [$saleMovementId])->s;

        return -((int) $m->qty) - $done;
    }

    /**
     * A customer brings something back. The unit goes to the batch it was sold from, and the money
     * goes back either as cash or as a credit against what the customer owes on his account.
     * $b['refund'] is 'cash', 'credit', or 'auto' (credit when the invoice was on account, else cash).
     */
    public function customerReturn(array $b, array $me): array
    {
        $moveId = (int) ($b['sale_movement_id'] ?? 0);
        $qty = (int) ($b['qty'] ?? 0);
        $wanted = (string) ($b['refund'] ?? 'auto');
        if (!in_array($wanted, ['auto', 'cash', 'credit'], true)) throw new PharmacyException('طريقة الاسترداد مش معروفة', 422);

        return DB::transaction(function () use ($moveId, $qty, $wanted, $me) {
            $orig = DB::selectOne("SELECT * FROM stock_movements WHERE id=? AND type='sale'", [$moveId]);
            if (!$orig) throw new PharmacyException('سطر الفاتورة مش موجود', 404);
            $left = $this->returnableQty($moveId);
            if ($qty <= 0 || $qty > $left) throw new PharmacyException('كمية المرتجع أكتر من اللي اتباع وما اترجعش', 422);

            $sale = $orig->sale_id === null ? null : DB::selectOne('SELECT * FROM sales WHERE id=?', [(int) $orig->sale_id]);
            $customerId = $sale && $sale->customer_id !== null ? (int) $sale->customer_id : null;
            $amount = $qty * (int) $orig->unit_price_cents;
            $method = $wanted;
            if ($method === 'auto') $method = ($customerId && (int) $sale->credit_cents > 0) ? 'credit' : 'cash';
            if ($method === 'credit' && !$customerId) {
                throw new PharmacyException('الفاتورة دي مش على حساب عميل، ما ينفعش رد المبلغ رصيد. اختار نقدي.', 422);
            }

            // a box comes back as its strips, and is refunded as a box
            $pack = max(1, (int) ($orig->pack_qty ?? 1));
            $strips = $qty * $pack;
            DB::update('UPDATE batches SET qty_on_hand=qty_on_hand+? WHERE id=?', [$strips, (int) $orig->batch_id]);
            $ref = $this->nextRef('R') . ' / ' . $orig->ref;
            $id = $this->move('customer_return', (int) $orig->drug_id, (int) $orig->batch_id, $strips,
                (int) $orig->unit_price_cents, (int) $orig->unit_cost_cents, $ref, $orig->party,
                $method === 'credit' ? 'رد رصيد على الحساب' : 'رد نقدي',
                null, $orig->sale_id === null ? null : (int) $orig->sale_id, $moveId, (int) $me['id'],
                -$amount, $pack, (string) ($orig->unit ?? ''));
            DB::update('UPDATE stock_movements SET refund_method=? WHERE id=?', [$method, $id]);
            if ($method === 'credit') {
                $this->ledger($customerId, 'return', -$amount, 0, $ref, $orig->sale_id === null ? null : (int) $orig->sale_id, $me);
            }
            $this->audit((int) $me['id'], 'customer_return', $ref . ' x' . $qty . ' ' . $method . ' ' . ($amount / 100));
            $drug = DB::selectOne('SELECT name_en, name_ar FROM drugs WHERE id=?', [(int) $orig->drug_id]);
            $balance = $customerId ? $this->customer($customerId)['balance'] : null;

            return ['id' => $id, 'ref' => $ref, 'qty' => $qty,
                'name_en' => $drug->name_en ?? '', 'name_ar' => $drug->name_ar ?? '',
                'unit_price' => (int) $orig->unit_price_cents, 'total' => $amount,
                'sale_ref' => (string) $orig->ref, 'customer' => (string) $orig->party, 'at' => self::now(),
                'by' => (string) ($me['full_name'] ?? $me['username'] ?? ''),
                'refund' => $method, 'customer_id' => $customerId, 'balance' => $balance];
        });
    }

    public function supplierReturn(array $b, array $me): array
    {
        $batchId = (int) ($b['batch_id'] ?? 0);
        $qty = (int) ($b['qty'] ?? 0);
        $supplier = trim((string) ($b['supplier'] ?? ''));
        $note = trim((string) ($b['note'] ?? ''));

        return DB::transaction(function () use ($batchId, $qty, $supplier, $note, $me) {
            $batch = DB::selectOne('SELECT * FROM batches WHERE id=?', [$batchId]);
            if (!$batch) throw new PharmacyException('التشغيلة مش موجودة', 404);
            if ($qty <= 0) throw new PharmacyException('الكمية لازم تكون أكبر من صفر', 422);
            if ($qty > (int) $batch->qty_on_hand) throw new PharmacyException('التشغيلة فيها ' . $batch->qty_on_hand . ' وحدة بس', 409);
            DB::update('UPDATE batches SET qty_on_hand=qty_on_hand-? WHERE id=?', [$qty, $batchId]);
            $ref = $this->nextRef('R');
            $id = $this->move('supplier_return', (int) $batch->drug_id, $batchId, -$qty, 0,
                (int) $batch->cost_cents, $ref, $supplier, $note, null, null, null, (int) $me['id']);
            $this->audit((int) $me['id'], 'supplier_return', $ref . ' x' . $qty);

            return ['id' => $id, 'ref' => $ref, 'qty' => $qty];
        });
    }

    // ---------------------------------------------------------------- stock

    public function stock(string $q = '', int $limit = 100, int $offset = 0, bool $withCost = true): array
    {
        $limit = max(1, min($limit, 500));
        $offset = max(0, $offset);
        $sql = 'SELECT d.id, d.name_en, d.name_ar, d.min_stock, d.strips_per_box, d.price_cents,
                       COALESCE(SUM(b.qty_on_hand),0) qty,
                       MIN(CASE WHEN b.qty_on_hand>0 THEN b.expiry END) next_expiry,
                       COALESCE(SUM(b.qty_on_hand*b.cost_cents),0) cost_value
                FROM drugs d JOIN batches b ON b.drug_id=d.id WHERE 1=1';
        $args = [];
        foreach (array_filter(explode(' ', Arabic::key($q))) as $term) {
            $sql .= ' AND (d.search_key LIKE ? OR d.skeleton LIKE ?)';
            $args[] = '%' . $term . '%';
            $args[] = '%' . $term . '%';
        }
        $sql .= ' GROUP BY d.id ORDER BY d.name_en LIMIT ' . $limit . ' OFFSET ' . $offset;
        $today = self::today();
        $soon = date('Y-m-d', strtotime($today . ' +90 days'));
        $rows = DB::select($sql, $args);
        $rows = array_map(fn ($r) => ['drug' => ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
                'price' => (int) $r->price_cents, 'min_stock' => (int) $r->min_stock,
                'strips_per_box' => $r->strips_per_box === null ? null : (int) $r->strips_per_box],
            'qty' => (int) $r->qty, 'next_expiry' => $r->next_expiry, 'cost_value' => (int) $r->cost_value,
            'low' => (int) $r->qty <= (int) $r->min_stock,
            // the shelf shows the two cases apart: an expired batch is not "near expiry"
            'expired' => $r->next_expiry !== null && $r->next_expiry < $today,
            'expired_or_near' => $r->next_expiry !== null && $r->next_expiry <= $soon], $rows);

        return $withCost ? $rows : array_map([self::class, 'withoutCost'], $rows);
    }

    public function batches(int $drugId, bool $withCost = true): array
    {
        $this->drug($drugId);

        $rows = array_map(fn ($r) => ['id' => (int) $r->id, 'drug_id' => (int) $r->drug_id, 'batch_no' => $r->batch_no,
            'expiry' => $r->expiry, 'qty_on_hand' => (int) $r->qty_on_hand, 'cost_price' => (int) $r->cost_cents,
            'expired' => $r->expiry < self::today()],
            DB::select('SELECT * FROM batches WHERE drug_id=? ORDER BY expiry, id', [$drugId]));

        return $withCost ? $rows : array_map([self::class, 'withoutCost'], $rows);
    }

    public function movements(int $drugId, bool $withCost = true): array
    {
        $this->drug($drugId);

        $rows = array_map([$this, 'movementOut'], DB::select(
            'SELECT m.*, d.name_en, d.name_ar, b.expiry, b.batch_no FROM stock_movements m
             LEFT JOIN drugs d ON d.id=m.drug_id LEFT JOIN batches b ON b.id=m.batch_id
             WHERE m.drug_id=? ORDER BY m.id DESC LIMIT 200', [$drugId]));

        return $withCost ? $rows : array_map([self::class, 'withoutCost'], $rows);
    }

    public function adjust(array $b, array $me): array
    {
        $batchId = (int) ($b['batch_id'] ?? 0);
        $newQty = (int) ($b['new_qty'] ?? 0);
        $reason = trim((string) ($b['reason'] ?? ''));
        if ($newQty < 0) throw new PharmacyException('الكمية الجديدة لازم تكون صفر أو أكتر', 422);
        if ($reason === '') throw new PharmacyException('سبب التسوية مطلوب', 422);

        return DB::transaction(function () use ($batchId, $newQty, $reason, $me) {
            $batch = DB::selectOne('SELECT * FROM batches WHERE id=?', [$batchId]);
            if (!$batch) throw new PharmacyException('التشغيلة مش موجودة', 404);
            $diff = $newQty - (int) $batch->qty_on_hand;
            if ($diff === 0) return ['id' => null, 'changed' => 0];
            DB::update('UPDATE batches SET qty_on_hand=? WHERE id=?', [$newQty, $batchId]);
            $id = $this->move('adjustment', (int) $batch->drug_id, $batchId, $diff, 0, (int) $batch->cost_cents,
                'ADJ', '', $reason, null, null, null, (int) $me['id']);
            $this->audit((int) $me['id'], 'adjust', $reason . ' ' . $diff);

            return ['id' => $id, 'changed' => $diff];
        });
    }

    public function alerts(?int $days = null, bool $withCost = true): array
    {
        $days = $days ?: (int) ($this->settings()['near_expiry_days'] ?? 90);
        $today = self::today();
        $limit = date('Y-m-d', strtotime($today . ' +' . $days . ' days'));
        $batch = fn ($r) => ['id' => (int) $r->id, 'drug_id' => (int) $r->drug_id, 'batch_no' => $r->batch_no,
            'expiry' => $r->expiry, 'qty_on_hand' => (int) $r->qty_on_hand, 'cost_price' => (int) $r->cost_cents,
            'name_en' => $r->name_en, 'name_ar' => $r->name_ar];
        $sel = 'SELECT b.*, d.name_en, d.name_ar FROM batches b JOIN drugs d ON d.id=b.drug_id WHERE b.qty_on_hand>0';
        $expired = array_map($batch, DB::select($sel . ' AND b.expiry < ? ORDER BY b.expiry', [$today]));
        $soon = array_map($batch, DB::select($sel . ' AND b.expiry >= ? AND b.expiry <= ? ORDER BY b.expiry', [$today, $limit]));
        $low = array_map(fn ($r) => ['drug' => ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
            'min_stock' => (int) $r->min_stock], 'qty' => (int) $r->qty],
            DB::select('SELECT d.id, d.name_en, d.name_ar, d.min_stock, COALESCE(SUM(b.qty_on_hand),0) qty
                        FROM drugs d JOIN batches b ON b.drug_id=d.id
                        WHERE d.id IN (SELECT DISTINCT drug_id FROM stock_movements)
                        GROUP BY d.id HAVING COALESCE(SUM(b.qty_on_hand),0) <= d.min_stock
                        ORDER BY qty, d.name_en'));

        if (!$withCost) {
            $expired = array_map([self::class, 'withoutCost'], $expired);
            $soon = array_map([self::class, 'withoutCost'], $soon);
        }

        // What the shelf will run out of inside the warning window, from what actually sold lately.
        $coverDays = (int) ($this->settings()['low_stock_days'] ?? 0);
        $lowCover = [];
        if ($coverDays > 0) {
            $since = date('Y-m-d', strtotime($today . ' -30 days')) . ' 00:00:00';
            $rows = DB::select('SELECT d.id, d.name_en, d.name_ar, d.min_stock,
                       COALESCE((SELECT SUM(b.qty_on_hand) FROM batches b WHERE b.drug_id=d.id),0) qty,
                       COALESCE((SELECT SUM(-m.qty) FROM stock_movements m WHERE m.drug_id=d.id AND m.type=? AND m.at >= ?),0) sold
                FROM drugs d WHERE d.active=1 AND d.id IN (SELECT DISTINCT drug_id FROM stock_movements)', ['sale', $since]);
            foreach ($rows as $r) {
                $perDay = (int) $r->sold / 30;
                if ($perDay <= 0) continue;
                $qty = (int) $r->qty;
                $cover = (int) floor($qty / $perDay);
                if ($cover > $coverDays) continue;
                $lowCover[] = ['drug' => ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
                    'min_stock' => (int) $r->min_stock], 'qty' => $qty, 'per_day' => round($perDay, 1), 'cover_days' => $cover];
            }
            usort($lowCover, fn ($a, $b) => $a['cover_days'] <=> $b['cover_days']);
        }

        return ['expired' => $expired, 'near_expiry' => $soon, 'low_stock' => $low, 'low_cover' => $lowCover,
            'cover_days' => $coverDays, 'days' => $days];
    }

    public function daily(?string $day = null, bool $withCost = true): array
    {
        $day = $day ?: self::today();
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) throw new PharmacyException('التاريخ لازم يكون سنة-شهر-يوم', 422);
        [$dayFrom, $dayTo] = self::dayBounds($day);
        $rows = DB::select("SELECT m.*, d.name_en FROM stock_movements m LEFT JOIN drugs d ON d.id=m.drug_id
                            WHERE m.at >= ? AND m.at < ? AND m.type IN ('sale','customer_return') ORDER BY m.id", [$dayFrom, $dayTo]);
        $revenue = 0;
        $cost = 0;
        $invoices = [];
        $items = 0;
        foreach ($rows as $m) {
            // the money is what the row put on the invoice, not the strips it took off the shelf
            $revenue += (int) $m->amount_cents;
            $cost += -(int) $m->qty * (int) $m->unit_cost_cents;
            if ($m->type === 'sale') {
                $invoices[(int) $m->sale_id] = true;
                $items += -(int) $m->qty;
            }
        }

        $out = ['date' => $day, 'revenue' => $revenue, 'cost' => $cost, 'profit' => $revenue - $cost,
            'invoices' => count($invoices), 'units' => $items];

        return $withCost ? $out : self::withoutCost($out);
    }

    /** "YYYY-MM-DD" and back again, with a default of the month so far and the ends the right way round. */
    public function period(string $from = '', string $to = ''): array
    {
        $today = self::today();
        $from = trim($from) !== '' ? trim($from) : substr($today, 0, 8) . '01';
        $to = trim($to) !== '' ? trim($to) : $today;
        foreach ([$from, $to] as $d) {
            $ok = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
            if (!$ok) throw new PharmacyException('التواريخ لازم تكون سنة-شهر-يوم', 422);
        }
        if ($from > $to) [$from, $to] = [$to, $from];

        return [$from, $to];
    }

    /** Money in, money out and what is left, between two moments ("YYYY-MM-DD HH:MM:SS"). */
    /** Cash, card and credit for a window, with cash refunds taken back out of the drawer. */
    private function paySplit(string $fromTs, string $toTs): array
    {
        $row = DB::selectOne('SELECT
                COALESCE(SUM(CASE WHEN paid_cash_cents=0 AND paid_card_cents=0 THEN net_cents-credit_cents ELSE paid_cash_cents END),0) cash,
                COALESCE(SUM(paid_card_cents),0) card,
                COALESCE(SUM(credit_cents),0) credit
            FROM sales WHERE at > ? AND at <= ?', [$fromTs, $toTs]);
        // A customer return puts stock back, so its quantity is positive: the money out of the drawer is qty × price.
        $refund = (int) (DB::selectOne("SELECT COALESCE(SUM(-amount_cents),0) r FROM stock_movements
            WHERE type='customer_return' AND refund_method='cash' AND at > ? AND at <= ?", [$fromTs, $toTs])->r ?? 0);

        return ['cash' => (int) $row->cash - $refund, 'card' => (int) $row->card, 'credit' => (int) $row->credit,
            'cash_refunds' => $refund];
    }

    private function totals(string $fromTs, string $toTs): array
    {
        $rows = DB::select("SELECT m.*, d.name_en FROM stock_movements m LEFT JOIN drugs d ON d.id=m.drug_id
                            WHERE m.at > ? AND m.at <= ? AND m.type IN ('sale','customer_return') ORDER BY m.id",
            [$fromTs, $toTs]);
        $revenue = 0;
        $cost = 0;
        $returns = 0;
        $units = 0;
        $saleIds = [];
        $days = [];
        foreach ($rows as $m) {
            $day = substr((string) self::toLocal($m->at), 0, 10);
            $days[$day] = $days[$day] ?? ['date' => $day, 'revenue' => 0, 'invoices' => 0, 'units' => 0];
            if ($m->type === 'sale') {
                $revenue += (int) $m->amount_cents;
                $cost += -(int) $m->qty * (int) $m->unit_cost_cents;
                $units += -(int) $m->qty;
                $saleIds[(int) $m->sale_id] = true;
                $days[$day]['revenue'] += (int) $m->amount_cents;
                $days[$day]['units'] += -(int) $m->qty;
            } else {
                // a customer return carries its money as a negative amount
                $revenue += (int) $m->amount_cents;
                $cost -= (int) $m->qty * (int) $m->unit_cost_cents;
                $returns -= (int) $m->amount_cents;
                $days[$day]['revenue'] += (int) $m->amount_cents;
            }
        }
        $sales = DB::select('SELECT id, ref, at, gross_cents, net_cents FROM sales WHERE at > ? AND at <= ? ORDER BY id', [$fromTs, $toTs]);
        $discount = 0;
        foreach ($sales as $sale) {
            $discount += (int) $sale->gross_cents - (int) $sale->net_cents;
            $day = substr((string) self::toLocal($sale->at), 0, 10);
            if (isset($days[$day])) $days[$day]['invoices']++;
        }
        ksort($days);

        return ['revenue' => $revenue, 'cost' => $cost, 'profit' => $revenue - $cost, 'units' => $units,
            'invoices' => count($sales), 'discount' => $discount, 'returns' => $returns,
            'days' => array_values($days), 'sales' => $sales];
    }

    /** A trading period for the reports screen. */
    public function reportSales(string $from = '', string $to = '', bool $withCost = true): array
    {
        [$from, $to] = $this->period($from, $to);
        // the local days the report asks for, as the UTC window the rows are stored in
        [$startUtc] = self::dayBounds($from);
        [, $endUtc] = self::dayBounds($to);
        $t = $this->totals($startUtc, $endUtc);
        unset($t['sales']);
        $out = array_merge(['from' => $from, 'to' => $to], $t);
        $out['margin_pct'] = $out['revenue'] !== 0 ? round($out['profit'] * 100 / $out['revenue'], 1) : 0;

        return $withCost ? $out : self::withoutCost($out);
    }

    /** The drugs that moved: by units sold, or by the money they brought in. */
    public function reportTop(string $from = '', string $to = '', int $limit = 20, string $by = 'qty', bool $withCost = true): array
    {
        [$from, $to] = $this->period($from, $to);
        $order = $by === 'value' ? 'revenue DESC' : 'qty DESC';
        $limit = max(1, min($limit, 100));
        $rows = DB::select("SELECT d.id, d.name_en, d.name_ar, SUM(-m.qty) qty,
                                   SUM(m.amount_cents) revenue, SUM(-m.qty*m.unit_cost_cents) cost
                            FROM stock_movements m JOIN drugs d ON d.id=m.drug_id
                            WHERE m.type='sale' AND m.at BETWEEN ? AND ?
                            GROUP BY d.id ORDER BY " . $order . ' LIMIT ' . $limit,
            [self::dayBounds($from)[0], self::dayBounds($to)[1]]);
        $out = array_map(fn ($r) => ['id' => (int) $r->id, 'name_en' => $r->name_en, 'name_ar' => $r->name_ar,
            'qty' => (int) $r->qty, 'revenue' => (int) $r->revenue, 'cost' => (int) $r->cost,
            'profit' => (int) $r->revenue - (int) $r->cost], $rows);

        return $withCost ? $out : array_map([self::class, 'withoutCost'], $out);
    }

    /** Where the open shift starts: right after the last close, or the start of today. */
    public function shiftStart(): string
    {
        $last = DB::selectOne('SELECT MAX(closed_at) c FROM shift_closes');

        return ($last && $last->c) ? (string) $last->c : self::dayBounds(self::today())[0];
    }

    /** The shift that is open right now. */
    public function shiftCurrent(bool $withCost = true): array
    {
        $from = $this->shiftStart();
        $to = self::now();
        $t = $this->totals($from, $to);
        $invoices = array_map(fn ($r) => ['id' => (int) $r->id, 'ref' => $r->ref, 'net' => (int) $r->net_cents, 'at' => self::toLocal($r->at)],
            $t['sales']);
        unset($t['sales'], $t['days']);
        $out = array_merge(['from' => self::toLocal($from), 'to' => self::toLocal($to)], $t, ['list' => $invoices]);
        $out['margin_pct'] = $out['revenue'] !== 0 ? round($out['profit'] * 100 / $out['revenue'], 1) : 0;
        // What the drawer and the card machine should hold: what was paid, not what went on a customer's account.
        $split = $this->paySplit($from, $to);
        $out['credit'] = $split['credit'];
        $out['cash_sales'] = $split['cash'];
        $out['card_sales'] = $split['card'];
        $out['cash_refunds'] = $split['cash_refunds'];
        $out['cash_expected'] = $split['cash'];
        $out['card_expected'] = $split['card'];
        $out['hours_open'] = round(max(0, strtotime($to) - strtotime($from)) / 3600, 1);
        $out['max_hours'] = (int) ($this->settings()['shift_max_hours'] ?? 12);
        $out['count_cash'] = ((string) ($this->settings()['shift_count_cash'] ?? '1')) === '1';

        return $withCost ? $out : self::withoutCost($out);
    }

    /** Close the open shift: record it, and hand back what it was. */
    public function shiftClose(array $me, array $b = []): array
    {
        $shift = $this->shiftCurrent(true);
        if ($shift['invoices'] === 0 && $shift['returns'] === 0) {
            throw new PharmacyException('مفيش حركة في الوردية دي، مفيش حاجة تتقفل', 422);
        }
        $counted = null;
        $raw = $b['counted_cash'] ?? null;
        if ($raw !== null && trim((string) $raw) !== '') {
            $counted = self::money($raw);
            if ($counted < 0) throw new PharmacyException('النقدية المعدودة لازم تكون صفر أو أكتر', 422);
        }
        $diff = $counted === null ? null : $counted - $shift['cash_expected'];
        // The card machine prints its own batch total, so it is counted the same way the drawer is.
        $countedCard = null;
        $rawCard = $b['counted_card'] ?? null;
        if ($rawCard !== null && trim((string) $rawCard) !== '') {
            $countedCard = self::money($rawCard);
            if ($countedCard < 0) throw new PharmacyException('مبلغ الكارت لازم يكون صفر أو أكتر', 422);
        }
        $cardDiff = $countedCard === null ? null : $countedCard - $shift['card_expected'];
        $id = (int) DB::table('shift_closes')->insertGetId([
            'opened_at' => $shift['from'], 'closed_at' => self::now(),
            'user_id' => (int) $me['id'], 'invoices' => $shift['invoices'],
            'revenue_cents' => $shift['revenue'], 'cost_cents' => $shift['cost'], 'profit_cents' => $shift['profit'],
            'discount_cents' => $shift['discount'], 'returns_cents' => $shift['returns'],
            'counted_cash_cents' => $counted, 'cash_diff_cents' => $diff,
            'card_expected_cents' => $shift['card_expected'], 'card_counted_cents' => $countedCard, 'card_diff_cents' => $cardDiff,
        ]);
        $this->audit((int) $me['id'], 'shift_close', '#' . $id . ' ' . $shift['invoices'] . ' invoices ' . ($shift['revenue'] / 100)
            . ($counted === null ? '' : ' counted ' . ($counted / 100) . ' diff ' . ($diff / 100)));

        $out = $shift;
        $out['id'] = $id;
        $out['counted_cash'] = $counted;
        $out['cash_diff'] = $diff;
        $out['counted_card'] = $countedCard;
        $out['card_diff'] = $cardDiff;

        return $this->seesCost($me) ? $out : self::withoutCost($out);
    }

    /** The home screen: today's numbers plus what needs attention now. */
    public function dashboard(?array $user = null): array
    {
        $withCost = $user === null ? true : $this->seesCost($user);
        $d = $this->daily(null, $withCost);
        $a = $this->alerts(null, $withCost);
        $recent = array_map(fn ($r) => ['id' => (int) $r->id, 'ref' => $r->ref, 'customer' => $r->customer,
            'net' => (int) $r->net_cents, 'at' => self::toLocal($r->at)],
            DB::select('SELECT * FROM sales ORDER BY id DESC LIMIT 8'));

        return ['today' => $d, 'counts' => ['expired' => count($a['expired']), 'near_expiry' => count($a['near_expiry']),
            'low_stock' => count($a['low_stock'])], 'recent' => $recent,
            'drugs' => $this->catalogCount(), 'settings' => $this->settings(),
            'can_see_cost' => $withCost, 'max_discount_pct' => $this->maxDiscountBp() / 100];
    }

    public function nextRef(string $prefix): string
    {
        $row = DB::selectOne('SELECT value FROM ph_counters WHERE name=?', [$prefix]);
        if (!$row) {
            DB::insert('INSERT INTO ph_counters(name,value) VALUES(?,1)', [$prefix]);

            return sprintf('%s-%04d', $prefix, 1);
        }
        DB::update('UPDATE ph_counters SET value=value+1 WHERE name=?', [$prefix]);

        return sprintf('%s-%04d', $prefix, (int) $row->value + 1);
    }
}
