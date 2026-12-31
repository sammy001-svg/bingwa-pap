<?php

namespace Tests\Feature;

use App\Services\BackupService;
use App\Services\Updater;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class UpdaterTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->root = str_replace('\\', '/', sys_get_temp_dir()).'/bingwa-update-'.bin2hex(random_bytes(4));
        foreach (['bootstrap/cache', 'migrations', 'backups'] as $folder) {
            File::makeDirectory("$this->root/$folder", 0755, true);
        }
        $this->app->useBootstrapPath("$this->root/bootstrap");
        $this->app->instance(BackupService::class, new BackupService("$this->root/backups"));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    /** A change that leaves a mark without touching a table, because a table change would end the transaction of this test. */
    private function change(string $body): void
    {
        file_put_contents("$this->root/migrations/2099_01_01_000001_later.php", "<?php return new class extends Illuminate\\Database\\Migrations\\Migration { public function up(): void { $body } };");
        app('migrator')->path("$this->root/migrations");
    }

    public function test_a_copy_without_a_version_is_left_alone(): void
    {
        $this->change("throw new Exception('must not run');");
        $this->get('/')->assertOk();
        $this->assertFileDoesNotExist("$this->root/bootstrap/cache/database.txt");
    }

    public function test_the_first_visit_changes_the_database_once_after_a_backup(): void
    {
        file_put_contents("$this->root/bootstrap/version.txt", 'one');
        $this->get('/')->assertOk();
        $this->assertSame([], glob("$this->root/backups/*")); // Nothing to change, so nothing to save.
        $this->assertFalse(Updater::waiting());

        $this->change("file_put_contents('$this->root/ran.txt', 'x', FILE_APPEND);");
        $this->get('/')->assertOk();
        $this->assertFileDoesNotExist("$this->root/ran.txt");

        file_put_contents("$this->root/bootstrap/version.txt", 'two');
        $this->getJson('/api/device/hello')->assertNotFound();
        $this->get('/login')->assertOk();
        $this->assertSame('x', file_get_contents("$this->root/ran.txt"));
        $this->assertCount(1, glob("$this->root/backups/*.sql.gz"));
        $this->assertTrue(DB::table('migrations')->where('migration', '2099_01_01_000001_later')->exists());
    }

    public function test_a_crowd_does_not_wait_at_the_door_while_somebody_else_finishes_the_update(): void
    {
        Sleep::fake();
        $this->change("file_put_contents('$this->root/ran.txt', 'x', FILE_APPEND);");
        file_put_contents("$this->root/bootstrap/version.txt", 'two');
        $first = fopen(storage_path('framework/update.lock'), 'c');
        flock($first, LOCK_EX);
        $this->get('/')->assertStatus(503)->assertHeader('Retry-After', 60)->assertSee('We are updating Bingwa Pap');
        Sleep::assertSleptTimes(25);
        $this->assertFileDoesNotExist("$this->root/ran.txt");

        fclose($first);
        $this->get('/')->assertOk();
        $this->assertSame('x', file_get_contents("$this->root/ran.txt"));
    }

    public function test_a_failed_change_closes_the_site_politely_and_is_tried_again(): void
    {
        file_put_contents("$this->root/bootstrap/version.txt", 'one');
        $this->change("if (! is_file('$this->root/fixed.txt')) { throw new Exception('secret table name'); }");
        foreach (range(1, 3) as $i) {
            $this->get('/')->assertStatus(503)->assertHeader('Retry-After', 60)->assertSee('We are updating Bingwa Pap')->assertDontSee('secret table name');
        }
        $this->assertCount(1, glob("$this->root/backups/*.sql.gz"));
        $this->postJson('/api/device/pair', ['code' => 'x'])->assertStatus(503);
        touch("$this->root/fixed.txt");
        $this->get('/')->assertOk();
    }
}
