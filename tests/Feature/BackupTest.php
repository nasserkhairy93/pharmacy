<?php

namespace Tests\Feature;

use App\Services\Backup;
use App\Services\PharmacyException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;

/**
 * The pharmacy's own copy of its data: a backup is one consistent file that opens and passes
 * SQLite's integrity check, a restore brings it back and keeps what was there before, a broken
 * file is refused, and the app takes at most one automatic copy a day.
 */
class BackupTest extends PharmacyBase
{
    private array $paths = [];

    protected function setUp(): void
    {
        RefreshDatabaseState::$migrated = false;   // every test starts from a database of its own
        parent::setUp();
    }

    /**
     * No wrapping transaction in this class: a backup is taken with VACUUM INTO, which SQLite
     * refuses inside one, and the point here is to exercise the same call the running app makes.
     */
    protected function refreshTestDatabase()
    {
        $this->artisan('migrate:fresh');
        $this->app[Kernel::class]->setArtisan(null);
    }

    protected function tearDown(): void
    {
        foreach ($this->paths as $p) {
            if (is_dir($p)) {
                foreach (glob($p . '/*') ?: [] as $f) @unlink($f);
                @rmdir($p);
            } elseif (is_file($p)) {
                @unlink($p);
            }
        }
        parent::tearDown();
    }

    private function tmpDir(): string
    {
        $dir = sys_get_temp_dir() . '/pharm-bk-' . uniqid();
        mkdir($dir, 0775, true);
        $this->paths[] = $dir;

        return $dir;
    }

    private function db(string $name, array $rows): string
    {
        $path = sys_get_temp_dir() . '/pharm-bk-' . $name . '-' . uniqid() . '.sqlite';
        $this->paths[] = $path;
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, name TEXT)');
        foreach ($rows as $r) $pdo->exec('INSERT INTO t(name) VALUES(' . $pdo->quote($r) . ')');

        return $path;
    }

    private function rows(string $path): array
    {
        $pdo = new \PDO('sqlite:' . $path);

        return array_map(fn ($r) => $r['name'], $pdo->query('SELECT name FROM t ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC));
    }

    private function add(string $path, string $name): void
    {
        $pdo = new \PDO('sqlite:' . $path);
        $pdo->exec('INSERT INTO t(name) VALUES(' . $pdo->quote($name) . ')');
    }

    // ------------------------------------------------------------ taking a copy

    public function test_a_backup_is_one_whole_file_with_the_same_data(): void
    {
        $backup = app(Backup::class);
        $live = $this->db('live', ['one', 'two']);

        $made = $backup->create($this->tmpDir(), $live);

        $this->assertFileExists($made['file']);
        $this->assertGreaterThan(0, $made['bytes']);
        $this->assertSame(['one', 'two'], $this->rows($made['file']), 'the copy holds the same rows');
        $check = $backup->check($made['file']);
        $this->assertTrue($check['ok'], 'SQLite says the copy is whole: ' . $check['detail']);
    }

    public function test_a_backup_taken_from_the_running_app_is_a_real_database(): void
    {
        $dir = $this->tmpDir();
        config(['pharmacy.backup_dir' => $dir]);

        $made = app(Backup::class)->create();

        $this->assertFileExists($made['file']);
        $pdo = new \PDO('sqlite:' . $made['file']);
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertContains('ph_users', $tables, 'the copy has the app tables, not an empty file');
        $this->assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM ph_users')->fetchColumn());
    }

    // ------------------------------------------------------------ restoring

    public function test_a_restore_brings_the_data_back_and_keeps_the_one_it_replaced(): void
    {
        $backup = app(Backup::class);
        $dir = $this->tmpDir();
        $live = $this->db('live', ['one', 'two']);
        $made = $backup->create($dir, $live);

        $this->add($live, 'after the backup');
        $this->assertSame(['one', 'two', 'after the backup'], $this->rows($live));

        $done = $backup->restore($made['file'], $live);

        $this->assertSame(['one', 'two'], $this->rows($live), 'the data is back as it was');
        $this->assertNotNull($done['safety_copy']);
        $this->assertFileExists($done['safety_copy']);
        $this->assertSame(['one', 'two', 'after the backup'], $this->rows($done['safety_copy']),
            'the database that was replaced can be put back');
    }

    public function test_a_broken_file_is_refused_and_the_live_data_is_untouched(): void
    {
        $backup = app(Backup::class);
        $live = $this->db('live', ['one']);
        $junk = sys_get_temp_dir() . '/pharm-bk-junk-' . uniqid() . '.sqlite';
        $this->paths[] = $junk;
        file_put_contents($junk, 'this is not a database');

        $this->assertFalse($backup->check($junk)['ok']);
        try {
            $backup->restore($junk, $live);
            $this->fail('a broken file must never be restored');
        } catch (PharmacyException $e) {
            $this->assertSame(422, $e->status);
        }
        $this->assertSame(['one'], $this->rows($live), 'the live database was not touched');
    }

    public function test_a_missing_file_is_refused(): void
    {
        $this->expectException(PharmacyException::class);
        app(Backup::class)->restore('/no/such/backup.sqlite', $this->db('live', ['one']));
    }

    // ------------------------------------------------------------ keeping the folder tidy

    public function test_old_backups_are_removed_and_the_newest_are_kept(): void
    {
        $backup = app(Backup::class);
        $dir = $this->tmpDir();
        $live = $this->db('live', ['one']);
        for ($i = 0; $i < 4; $i++) {
            $backup->create($dir, $live);
            usleep(1000);
        }
        $this->assertCount(4, $backup->all($dir));

        $deleted = $backup->prune(2, $dir);

        $this->assertCount(2, $deleted);
        $this->assertCount(2, $backup->all($dir));
    }

    public function test_two_backups_in_the_same_second_do_not_overwrite_each_other(): void
    {
        $backup = app(Backup::class);
        $dir = $this->tmpDir();
        $live = $this->db('live', ['one']);

        $a = $backup->create($dir, $live);
        $b = $backup->create($dir, $live);

        $this->assertNotSame($a['file'], $b['file']);
        $this->assertCount(2, $backup->all($dir));
    }

    public function test_the_app_takes_one_automatic_backup_a_day(): void
    {
        $dir = $this->tmpDir();
        config(['pharmacy.backup_dir' => $dir]);
        $backup = app(Backup::class);

        $first = $backup->autoDaily();
        $second = $backup->autoDaily();

        $this->assertNotNull($first);
        $this->assertNull($second, 'a copy taken today is enough');
        $this->assertCount(1, $backup->all($dir));
    }

    // ------------------------------------------------------------ from the app

    public function test_the_admin_takes_a_backup_from_the_settings_screen_and_it_is_logged(): void
    {
        $dir = $this->tmpDir();
        config(['pharmacy.backup_dir' => $dir]);
        $this->admin();

        $made = $this->api('backup_now');

        $this->assertFileExists($made['file']);
        $list = $this->api('backups');
        $this->assertCount(1, $list['rows']);
        $this->assertSame($dir, $list['dir']);
        $row = DB::selectOne("SELECT * FROM audit_log WHERE action='backup' ORDER BY id DESC LIMIT 1");
        $this->assertNotNull($row);
        $this->assertStringContainsString($made['name'], $row->detail);
    }

    public function test_a_cashier_cannot_take_or_list_backups(): void
    {
        config(['pharmacy.backup_dir' => $this->tmpDir()]);
        $this->cashier();

        $this->api('backup_now', [], 403);
        $this->api('backups', [], 403);
    }
}
