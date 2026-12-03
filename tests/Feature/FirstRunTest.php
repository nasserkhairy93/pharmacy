<?php

namespace Tests\Feature;

use App\Services\FirstRun;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A brand new machine: the app makes the schema, the catalog and an admin on first launch, and the
 * password it made is shown once on the login screen.
 *
 * These tests use their own empty SQLite file, so they do not use RefreshDatabase.
 */
class FirstRunTest extends TestCase
{
    private string $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = sys_get_temp_dir() . '/first-run-' . uniqid() . '.sqlite';
        touch($this->db);
        config(['database.connections.sqlite.database' => $this->db]);
        DB::purge('sqlite');
    }

    protected function tearDown(): void
    {
        DB::purge('sqlite');
        @unlink($this->db);
        parent::tearDown();
    }

    public function test_a_fresh_database_gets_the_schema_and_an_admin(): void
    {
        $first = app(FirstRun::class);
        $this->assertTrue($first->isFresh(), 'nothing has been created yet');
        $this->assertNull($first->pending(), 'nothing to show before there is a database');

        $password = $first->setup(withCatalog: false);

        $this->assertNotNull($password);
        $this->assertFalse($first->isFresh());
        $this->assertSame(1, DB::table('ph_users')->count());
        $this->assertSame('admin', DB::table('ph_users')->value('username'));
        $this->assertSame($password, $first->pending()['password']);

        // a second launch on a set-up database changes nothing
        $this->assertNull($first->setup(withCatalog: false));
        $this->assertSame(1, DB::table('ph_users')->count());
    }

    public function test_the_password_is_shown_once_and_gone_after_the_first_sign_in(): void
    {
        $password = app(FirstRun::class)->setup(withCatalog: false);

        $shown = $this->getJson('/api/first-run');
        $shown->assertOk();
        $this->assertSame('admin', $shown->json('credentials.username'));
        $this->assertSame($password, $shown->json('credentials.password'));

        $this->postJson('/api/login', ['username' => 'admin', 'password' => $password])->assertOk();

        $this->assertNull($this->getJson('/api/first-run')->json('credentials'));
        $this->assertSame(0, DB::table('ph_settings')->where('key', FirstRun::PASSWORD_KEY)->count());
    }
}
