<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * The pharmacy's own copy of its data.
 *
 * A backup is taken by SQLite itself (VACUUM INTO), so it is one consistent file even while the
 * app is running: no half-written copy, no need to stop work. Every copy is opened again and
 * checked before it counts as a backup, and a restore keeps the current file next to it so a
 * wrong restore can be undone.
 */
class Backup
{
    public const PREFIX = 'pharmacy-';
    public const EXT = '.sqlite';

    public function dir(): string
    {
        $dir = (string) (config('pharmacy.backup_dir') ?: storage_path('app/backups'));
        if (!is_dir($dir)) @mkdir($dir, 0775, true);

        return $dir;
    }

    /** The live database file, when the app is on a file database (not an in-memory test one). */
    public function databasePath(): ?string
    {
        $name = (string) config('database.default');
        $cfg = (array) config('database.connections.' . $name, []);
        if (($cfg['driver'] ?? '') !== 'sqlite') return null;
        $path = (string) ($cfg['database'] ?? '');
        if ($path === '' || $path === ':memory:') return null;

        return $path;
    }

    /** Take one backup now. $source is only for tests and for copying another file. */
    public function create(?string $dir = null, ?string $source = null): array
    {
        $dir = $dir ?: $this->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new PharmacyException('Cannot create the backup folder: ' . $dir, 500);
        }
        $target = $this->freeName($dir);

        try {
            if ($source === null) {
                // the live connection, in memory or on disk: SQLite writes the copy itself
                DB::getPdo()->exec('VACUUM INTO ' . DB::getPdo()->quote($target));
            } else {
                if (!is_file($source)) throw new PharmacyException('The database file was not found: ' . $source, 404);
                $pdo = new \PDO('sqlite:' . $source);
                $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
                $pdo->exec('VACUUM INTO ' . $pdo->quote($target));
            }
        } catch (PharmacyException $e) {
            throw $e;
        } catch (\Throwable $e) {
            @unlink($target);
            throw new PharmacyException('The backup could not be written: ' . $e->getMessage(), 500);
        }

        $check = $this->check($target);
        if (!$check['ok']) {
            @unlink($target);
            throw new PharmacyException('The copy came out broken and was deleted: ' . $check['detail'], 500);
        }

        return ['file' => $target, 'name' => basename($target), 'bytes' => (int) filesize($target),
            'at' => date('Y-m-d H:i:s', (int) filemtime($target)), 'detail' => $check['detail']];
    }

    /** Open a file as a database and ask SQLite whether it is whole. */
    public function check(string $file): array
    {
        if (!is_file($file)) return ['ok' => false, 'detail' => 'file not found', 'tables' => 0];
        try {
            $pdo = new \PDO('sqlite:' . $file);
            $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
            $result = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
            $tables = (int) $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table'")->fetchColumn();
        } catch (\Throwable $e) {
            return ['ok' => false, 'detail' => 'not a readable database', 'tables' => 0];
        }
        $ok = $result === 'ok' && $tables > 0;

        return ['ok' => $ok, 'detail' => $result === 'ok' ? $tables . ' tables' : $result, 'tables' => $tables];
    }

    /** Put a backup back. The database that was live is kept beside it first. */
    public function restore(string $file, ?string $target = null): array
    {
        $check = $this->check($file);
        if (!$check['ok']) {
            throw new PharmacyException('This file cannot be used as a backup: ' . $check['detail'], 422);
        }
        $target = $target ?: $this->databasePath();
        if (!$target) throw new PharmacyException('The live database is not a file, so it cannot be replaced here', 409);

        $safety = null;
        if (is_file($target)) {
            $safety = $target . '.before-restore-' . date('Ymd-His');
            if (!@copy($target, $safety)) throw new PharmacyException('Could not keep a copy of the current database first', 500);
        }
        if (!@copy($file, $target)) throw new PharmacyException('Could not write the database file', 500);

        $after = $this->check($target);
        if (!$after['ok']) {
            if ($safety) @copy($safety, $target);
            throw new PharmacyException('The restore came out broken and the old database was put back', 500);
        }

        return ['restored' => $file, 'database' => $target, 'safety_copy' => $safety, 'detail' => $after['detail']];
    }

    /** Every backup on disk, newest first. */
    public function all(?string $dir = null): array
    {
        $dir = $dir ?: $this->dir();
        $out = [];
        foreach (glob(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . self::PREFIX . '*' . self::EXT) ?: [] as $f) {
            $out[] = ['file' => $f, 'name' => basename($f), 'bytes' => (int) filesize($f),
                'at' => date('Y-m-d H:i:s', (int) filemtime($f))];
        }
        usort($out, fn ($a, $b) => strcmp($b['name'], $a['name']));

        return $out;
    }

    /** Keep the newest $keep backups and delete the rest. */
    public function prune(int $keep = 14, ?string $dir = null): array
    {
        $keep = max(1, $keep);
        $deleted = [];
        foreach (array_slice($this->all($dir), $keep) as $old) {
            if (@unlink($old['file'])) $deleted[] = $old['name'];
        }

        return $deleted;
    }

    /** The daily copy the app takes by itself: at most one a day, never in the way. */
    public function autoDaily(): ?array
    {
        $latest = $this->all()[0] ?? null;
        if ($latest && strtotime($latest['at']) > time() - 86400) return null;
        $made = $this->create();
        $this->prune((int) (config('pharmacy.backup_keep') ?: 14));

        return $made;
    }

    private function freeName(string $dir): string
    {
        $base = self::PREFIX . date('Ymd-His');
        $name = $base . self::EXT;
        for ($i = 2; is_file(rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name); $i++) {
            $name = $base . '-' . $i . self::EXT;
        }

        return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $name;
    }
}
