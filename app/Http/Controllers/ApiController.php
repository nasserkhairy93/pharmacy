<?php

namespace App\Http\Controllers;

use App\Services\Pharmacy;
use App\Services\PharmacyException;
use App\Services\FirstRun;
use App\Services\StockImport;
use App\Services\Interactions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class ApiController extends Controller
{
    /** action => required permission ("a|b" = either). null = any signed-in user. */
    private const ACTIONS = [
        'dashboard' => null,
        'drugs' => null, 'drug_get' => null, 'drug_barcode' => null,
        'drug_save' => 'drugs_edit', 'drug_active' => 'drugs_edit',
        'suppliers' => 'purchase',
        'purchases' => 'purchase', 'purchase_save' => 'purchase',
        'sales' => 'sell', 'sale_get' => 'sell', 'sale_save' => 'sell',
        'return_customer' => 'return_customer', 'return_supplier' => 'return_supplier',
        'stock' => null, 'batches' => null, 'movements' => null, 'adjust' => 'adjust',
        'alerts' => null, 'daily' => 'reports',
        'users' => 'users', 'user_save' => 'users', 'change_password' => null,
        'settings' => null, 'settings_save' => 'users', 'phone_info' => null,
        'import_preview' => 'purchase', 'import_commit' => 'purchase',
        'backups' => 'users', 'backup_now' => 'users',
        'report_sales' => 'reports', 'report_top' => 'reports',
        'shift_current' => 'sell', 'shift_close' => 'sell',
        'hold_save' => 'sell', 'holds' => 'sell', 'hold_take' => 'sell', 'hold_delete' => 'sell',
        'recent_items' => null,
        'alternatives' => null, 'price_history' => null, 'reorder' => null,
        'count_sheet' => 'adjust', 'count_apply' => 'adjust',
        'catalog_review' => 'drugs_edit', 'catalog_apply' => 'drugs_edit',
        'barcode_lookup' => null, 'barcode_label' => null, 'barcode_save' => 'drugs_edit',
        'barcode_internal' => 'drugs_edit', 'barcode_import_preview' => 'drugs_edit', 'barcode_import_commit' => 'drugs_edit',
        'customers' => null, 'customer_get' => null, 'customer_statement' => null,
        'supplier_save' => 'suppliers_edit', 'supplier_pay' => 'suppliers_edit', 'supplier_statement' => 'purchase',
        'report_owed' => 'reports',
        'customer_save' => 'customers_edit', 'customer_pay' => 'customers_edit', 'customer_active' => 'customers_edit',
        'interaction_check' => 'sell', 'prescription_get' => 'sell', 'prescription_delete' => 'sell',
        'dose_save' => 'sell', 'dose_get' => 'sell', 'dose_delete' => 'sell', 'dose_units' => 'sell',
        'min_stock_save' => 'drugs_edit', 'drug_spec_save' => 'drugs_edit',
        'spec_review' => 'drugs_edit', 'spec_apply' => 'drugs_edit',
        'tax_invoice' => 'sell', 'sale_tax_save' => 'sell',
        'destroy_candidates' => 'adjust', 'destroy_save' => 'adjust', 'destroy_list' => 'adjust', 'destroy_get' => 'adjust',
    ];

    private function fail(string $msg, int $code): JsonResponse
    {
        return response()->json(['error' => $msg], $code);
    }

    private function user(Request $r): ?array
    {
        $id = $r->session()->get('uid');
        if (!$id) return null;
        $u = DB::selectOne('SELECT * FROM ph_users WHERE id=? AND active=1', [$id]);
        if (!$u) return null;
        // A password change (own or by an admin) ends every other session of that user.
        if ($r->session()->get('pwv') !== sha1($u->password_hash)) {
            $r->session()->forget('uid');

            return null;
        }

        return (array) $u;
    }

    public function login(Request $r, Pharmacy $ph): JsonResponse
    {
        $key = 'login:' . $r->ip();
        if (RateLimiter::tooManyAttempts($key, 10)) return $this->fail('محاولات كتير. استنى دقيقة.', 429);
        $name = (string) $r->input('username', '');
        $pw = (string) $r->input('password', '');
        $u = ($name !== '' && $pw !== '') ? $ph->authenticate($name, $pw) : null;
        if (!$u) {
            RateLimiter::hit($key, 60);

            return $this->fail('اسم المستخدم أو كلمة السر غلط', 401);
        }
        RateLimiter::clear($key);
        $r->session()->regenerate();
        $r->session()->put('uid', (int) $u['id']);
        $r->session()->put('pwv', sha1($u['password_hash']));
        $ph->audit((int) $u['id'], 'login', '');
        // the first sign-in is the last time the made-up admin password is ever shown
        app(FirstRun::class)->clear();

        return response()->json(['user' => $ph->publicUser($u), 'settings' => $ph->settings(), 'csrf' => csrf_token()]);
    }

    /** What to show once on the login screen: the admin password made on a brand new machine. */
    public function firstRun(FirstRun $first): JsonResponse
    {
        return response()->json(['credentials' => $first->pending()]);
    }

    /** The https address a phone on the same Wi-Fi should open (written by pharmacy:serve --phone). */
    public function phoneInfo(): JsonResponse
    {
        $file = storage_path('app/phone.json');
        $info = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $alive = false;
        if (! empty($info['port'])) {
            $s = @stream_socket_client('tcp://127.0.0.1:' . (int) $info['port'], $e, $m, 0.3);
            if ($s) { fclose($s); $alive = true; }
        }

        return response()->json(['url' => $info['url'] ?? null, 'ip' => $info['ip'] ?? null, 'alive' => $alive]);
    }

    public function logout(Request $r): JsonResponse
    {
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function me(Request $r, Pharmacy $ph): JsonResponse
    {
        $u = $this->user($r);
        if (!$u) return $this->fail('مش مسجل دخول', 401);

        return response()->json(['user' => $ph->publicUser($u), 'settings' => $ph->settings()]);
    }

    /** The Excel import report, straight from the machine the app runs on. */
    public function importReport(Request $r, StockImport $import)
    {
        if (!$this->user($r)) return $this->fail('مش مسجل دخول', 401);
        $path = $import->reportPath();
        if (!is_file($path)) return $this->fail('مفيش تقرير استيراد لحد دلوقتي', 404);

        return response()->download($path, 'stock_import_report.xlsx');
    }

    public function act(Request $r, Pharmacy $ph, StockImport $import, string $action): JsonResponse
    {
        if (!array_key_exists($action, self::ACTIONS)) return $this->fail('إجراء مش معروف', 404);
        $u = $this->user($r);
        if (!$u) return $this->fail('مش مسجل دخول', 401);
        $need = self::ACTIONS[$action];
        if ($need !== null) {
            $ok = false;
            foreach (explode('|', $need) as $perm) {
                if ($ph->can($u, $perm)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) return $this->fail('مش مسموح: دورك ما لوش صلاحية للحاجة دي', 403);
        }
        $b = $r->json()->all() ?: $r->all();

        try {
            return response()->json($this->dispatch($action, $b, $u, $ph, $import));
        } catch (PharmacyException $e) {
            return $this->fail($e->getMessage(), $e->status);
        }
    }

    /** A photo of the prescription, uploaded with the invoice it belongs to. */
    public function prescriptionUpload(Request $r, Pharmacy $ph): JsonResponse
    {
        $u = $this->user($r);
        if (!$u) return $this->fail('مش مسجل دخول', 401);
        if (!$ph->can($u, 'sell')) return $this->fail('مش مسموح: دورك ما لوش صلاحية للحاجة دي', 403);

        try {
            return response()->json($ph->prescriptionSave((int) $r->input('sale_id'), $r->file('photo'), $u));
        } catch (PharmacyException $e) {
            return $this->fail($e->getMessage(), $e->status);
        }
    }

    /** Hand the photo back to a signed-in user. Nothing is public. */
    public function prescriptionFile(Request $r, Pharmacy $ph, int $id)
    {
        $u = $this->user($r);
        if (!$u) return $this->fail('مش مسجل دخول', 401);
        $row = $ph->prescriptionRow($id);
        if (!$row || !$row['exists']) return $this->fail('الصورة مش موجودة', 404);

        return response()->file($row['path'], ['Content-Type' => $row['mime'], 'Cache-Control' => 'private, max-age=600']);
    }

    /** Take a backup from the settings screen and log who asked for it. */
    private function backupNow(array $u): array
    {
        $backup = app(\App\Services\Backup::class);
        $made = $backup->create();
        $backup->prune((int) (config('pharmacy.backup_keep') ?: 14));
        app(Pharmacy::class)->audit((int) $u['id'], 'backup', $made['name'] . ' ' . $made['bytes'] . ' bytes');

        return $made;
    }

    private function dispatch(string $action, array $b, array $u, Pharmacy $ph, StockImport $import): array
    {
        $id = fn () => (int) ($b['id'] ?? 0);

        switch ($action) {
            case 'dashboard': return $ph->dashboard($u);

            case 'drugs': return ['rows' => $ph->search((string) ($b['q'] ?? ''), (int) ($b['limit'] ?? 30), (int) ($b['offset'] ?? 0))];
            case 'drug_get': return $ph->drug($id());
            case 'drug_barcode': return $ph->drugByBarcode((string) ($b['code'] ?? ''));
            case 'alternatives': return $ph->alternatives($id(), $ph->seesCost($u));
            case 'drug_spec_save': return $ph->drugSpecSave($b, $u);
            case 'spec_review': return $ph->specReview((int) ($b['limit'] ?? 50));
            case 'spec_apply': return $ph->specApply($b, $u);
            case 'price_history': return ['rows' => $ph->priceHistory($id())];
            case 'reorder': return $ph->reorderSuggest(isset($b['days']) && $b['days'] !== '' ? (int) $b['days'] : null,
                isset($b['cover']) && $b['cover'] !== '' ? (int) $b['cover'] : null, $ph->seesCost($u));
            case 'count_sheet': return ['rows' => $ph->countSheet((string) ($b['q'] ?? ''), (int) ($b['limit'] ?? 300), $ph->seesCost($u))];
            case 'count_apply': return $ph->countApply($b, $u);
            case 'catalog_review': return $ph->derivePreview((string) ($b['q'] ?? ''), (int) ($b['limit'] ?? 200));
            case 'catalog_apply': return $ph->deriveApply($u);
            case 'barcode_lookup': return $ph->barcodeLookup((string) ($b['code'] ?? ''));
            case 'barcode_label': return $ph->barcodeLabel($id());
            case 'barcode_save': return $ph->barcodeSave($b, $u);
            case 'barcode_internal': return $ph->barcodeInternal($b, $u);
            case 'barcode_import_preview': return $ph->barcodeImportPreview((string) ($b['csv'] ?? ''));
            case 'barcode_import_commit': return $ph->barcodeImportCommit((string) ($b['csv'] ?? ''), $u);
            case 'customers': return ['rows' => $ph->customers((string) ($b['q'] ?? ''), (int) ($b['limit'] ?? 50))];
            case 'customer_get': return $ph->customer($id());
            case 'customer_statement': return $ph->customerStatement($id());
            case 'customer_save': return $ph->customerSave($b, $u);
            case 'customer_pay': return $ph->customerPay($b, $u);
            case 'customer_active': return $ph->customerActive($b, $u);
            case 'supplier_save': return $ph->supplierSave($b, $u);
            case 'supplier_pay': return $ph->supplierPay($b, $u);
            case 'supplier_statement': return $ph->supplierStatement($id());
            case 'report_owed': return $ph->owedSuppliers();
            case 'drug_save': return $ph->drugSave($b, $u);
            case 'drug_active': return $ph->drugSetActive($id(), (bool) ($b['active'] ?? true), $u);

            case 'suppliers': return ['rows' => $ph->supplierList((string) ($b['q'] ?? ''), (int) ($b['limit'] ?? 100))];

            case 'purchases': return ['rows' => $ph->purchases((int) ($b['limit'] ?? 50))];
            case 'purchase_save': return $ph->purchaseSave($b, $u);

            case 'sales': return ['rows' => $ph->sales((int) ($b['limit'] ?? 50), (string) ($b['q'] ?? ''))];
            case 'sale_get': return $ph->saleGet($id(), $ph->seesCost($u));
            case 'sale_save': return $ph->saleSave($b, $u);

            case 'return_customer': return $ph->customerReturn($b, $u);
            case 'return_supplier': return $ph->supplierReturn($b, $u);

            case 'stock': return ['rows' => $ph->stock((string) ($b['q'] ?? ''), (int) ($b['limit'] ?? 100), (int) ($b['offset'] ?? 0), $ph->seesCost($u))];
            case 'batches': return ['rows' => $ph->batches((int) ($b['drug_id'] ?? 0), $ph->seesCost($u))];
            case 'movements': return ['rows' => $ph->movements((int) ($b['drug_id'] ?? 0), $ph->seesCost($u))];
            case 'adjust': return $ph->adjust($b, $u);

            case 'report_sales': return $ph->reportSales((string) ($b['from'] ?? ''), (string) ($b['to'] ?? ''), $ph->seesCost($u));
            case 'report_top': return ['rows' => $ph->reportTop((string) ($b['from'] ?? ''), (string) ($b['to'] ?? ''),
                (int) ($b['limit'] ?? 20), (string) ($b['by'] ?? 'qty'), $ph->seesCost($u))];
            case 'hold_save': return $ph->holdSave($b, $u);
            case 'holds': return ['rows' => $ph->holds($u)];
            case 'hold_take': return $ph->holdTake($id(), $u);
            case 'hold_delete': return $ph->holdDelete($id(), $u);
            case 'recent_items': return ['rows' => $ph->recentItems((int) ($b['limit'] ?? 12))];

            case 'interaction_check': return app(Interactions::class)->checkIds($b['drug_ids'] ?? [], (string) ($b['allergies'] ?? ''), !empty($b['pregnant']));
            case 'prescription_get': return $ph->prescriptionGet((int) ($b['sale_id'] ?? 0));
            case 'dose_save': return $ph->doseSave($b, $u);
            case 'dose_get': return $ph->doseLabels((int) ($b['sale_id'] ?? 0));
            case 'dose_delete': return $ph->doseDelete((int) ($b['id'] ?? 0), $u);
            case 'min_stock_save': return $ph->minStockSave($b, $u);
            case 'dose_units': return $ph->doseOptions((int) ($b['drug_id'] ?? 0));
            case 'tax_invoice': return $ph->taxInvoice((int) ($b['id'] ?? 0), $ph->seesCost($u),
                array_key_exists('vat_pct', $b) && $b['vat_pct'] !== '' && $b['vat_pct'] !== null ? (int) $b['vat_pct'] : null);
            case 'sale_tax_save': return $ph->saleTaxSave($b, $u);
            case 'destroy_candidates': return ['rows' => $ph->destroyCandidates()];
            case 'destroy_save': return $ph->destroySave($b, $u);
            case 'destroy_list': return ['rows' => $ph->destroyList((int) ($b['limit'] ?? 50))];
            case 'destroy_get': return $ph->destroyGet((int) ($b['id'] ?? 0));
            case 'prescription_delete': return $ph->prescriptionDelete((int) ($b['id'] ?? 0), $u);
            case 'shift_current': return $ph->shiftCurrent($ph->seesCost($u));
            case 'shift_close': return $ph->shiftClose($u, $b);

            case 'alerts': return $ph->alerts(isset($b['days']) && $b['days'] !== '' ? (int) $b['days'] : null, $ph->seesCost($u));
            case 'daily': return $ph->daily($b['day'] ?? null, $ph->seesCost($u));

            case 'users': return ['rows' => $ph->users(), 'perms' => Pharmacy::PERMS, 'roles' => Pharmacy::ROLES];
            case 'user_save': return $ph->userSave($b, $u);
            case 'change_password': return $ph->changePassword($u, (string) ($b['current'] ?? ''), (string) ($b['password'] ?? ''));

            case 'settings': return $ph->settings();
            case 'settings_save': return $ph->settingsSave($b, $u);
            case 'phone_info': return $this->phoneInfo()->getData(true);

            case 'import_preview': return $import->preview((string) ($b['file'] ?? ''));
            case 'import_commit': return $import->commit((string) ($b['file'] ?? ''), (string) ($b['fixed'] ?? ''), $u);

            case 'backups': return ['rows' => app(\App\Services\Backup::class)->all(), 'dir' => app(\App\Services\Backup::class)->dir()];
            case 'backup_now': return $this->backupNow($u);
        }

        throw new PharmacyException('إجراء مش معروف', 404);
    }
}
