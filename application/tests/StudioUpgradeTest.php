<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

final class StudioUpgradeTest extends OrderTestCase
{
    #[Group('studio-upgrade')]
    public function test_populated_upgrade_rejects_wrong_key_and_resumes_interrupted_ddl(): void
    {
        $this->orders->submit($this->web, random_bytes(32), $this->body($this->orders->quote($this->web, $this->items)));
        $history = DB::table('order_revisions')->orderBy('id')->get();
        $migration = require database_path('migrations/2026_12_14_000012_studio.php');
        $migration->down();
        $original = Crypt::getFacadeRoot();
        Crypt::swap(new Encrypter(random_bytes(32), config('app.cipher')));
        try {
            $migration->up();
            self::fail('Wrong key accepted');
        } catch (DecryptException) {
            self::assertFalse(Schema::hasColumn('order_revisions', 'bag_revision'));
            self::assertFalse(Schema::hasTable('order_names'));
        } finally {
            Crypt::swap($original);
        }

        $migration->up();
        $expected = DB::table('order_names')->orderBy('digest')->get();
        self::assertCount(3 * $history->count(), $expected);
        self::assertContains(hash_hmac('sha256', "name\0fixture guest", Crypt::getKey()), $expected->pluck('digest')->all());
        DB::statement('DROP TRIGGER link_events_no_DELETE');
        DB::statement('ALTER TABLE link_events DROP CONSTRAINT link_events_chk_1');
        DB::table('order_names')->where('digest', $expected->first()->digest)->delete();
        $migration->up();
        $migration->up();
        self::assertEquals($expected, DB::table('order_names')->orderBy('digest')->get());
        self::assertEquals($history, DB::table('order_revisions')->orderBy('id')->get());
        self::assertCount(2, DB::select("SHOW TRIGGERS WHERE `Table`='link_events'"));
        self::assertStringContainsString('CHECK', DB::selectOne('SHOW CREATE TABLE link_events')->{'Create Table'});

        DB::statement('DROP TRIGGER link_events_no_DELETE');
        DB::unprepared('CREATE TRIGGER link_events_no_DELETE BEFORE DELETE ON link_events FOR EACH ROW SET @dummy=1');
        try {
            $migration->up();
            self::fail('Unexpected trigger accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('link_events trigger', $e->getMessage());
        } finally {
            DB::statement('DROP TRIGGER link_events_no_DELETE');
            $migration->up();
        }
        DB::statement('ALTER TABLE order_names MODIFY digest CHAR(65) NOT NULL');
        try {
            $migration->up();
            self::fail('Unexpected index shape accepted');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('order_names', $e->getMessage());
        } finally {
            DB::statement('ALTER TABLE order_names MODIFY digest CHAR(64) NOT NULL');
        }
    }
}
