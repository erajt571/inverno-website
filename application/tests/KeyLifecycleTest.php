<?php

declare(strict_types=1);

namespace Tests;

use App\Identity\Emergency;
use App\Identity\GuestSecret;
use App\Integrity\Keys;
use App\Orders\GuestAccess;
use App\Orders\Lifecycle;
use App\Orders\Lookup;
use App\Orders\Snapshot;
use App\Orders\StudioRead;
use App\Orders\Zone;
use App\Pricing\Rule;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use LogicException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Process\Process;

// P5A checkpoint A2: versioned lookup generations over a populated history, key
// rotation without rewriting sealed records, guest copy resealing and supervised
// owner emergency access. Runs before the main group and leaves generation 4
// active, so every later order test also exercises the projections.
#[Group('p5-identity')]
final class KeyLifecycleTest extends OrderTestCase
{
    private const HISTORY = ['order_revisions', 'order_names', 'order_lines', 'order_seals', 'guest_credentials'];

    /** @param array<string,string> $contact */
    private function pending(array $contact = []): string
    {
        $body = json_decode($this->body($this->orders->quote($this->web, $this->items, Zone::Inside)), true, flags: JSON_THROW_ON_ERROR);
        $body['contact'] = $contact + $body['contact'];

        return $this->orders->submit($this->web, random_bytes(32), json_encode($body, JSON_THROW_ON_ERROR), Zone::Inside)->reference;
    }

    private function order(string $ref): object
    {
        return DB::table('orders')->where('reference', $ref)->sole();
    }

    /** @return list<string> */
    private function search(string $term): array
    {
        return array_map(fn ($row) => $row->reference, (new StudioRead)->page(['screen' => 'orders', 'search' => $term])['rows']->all());
    }

    private function flag(string $ref): bool
    {
        return (bool) (new StudioRead)->page(['screen' => 'order', 'id' => $this->order($ref)->id])['order']->possible_duplicate;
    }

    /** @return array<string,string> */
    private function history(): array
    {
        $sums = [];
        foreach (self::HISTORY as $table) {
            $sums[$table] = (string) DB::selectOne("CHECKSUM TABLE $table")->Checksum;
        }
        $sums['orders'] = (string) DB::scalar('SELECT SHA2(GROUP_CONCAT(id, duplicate_key, possible_duplicate ORDER BY id), 256) FROM orders');

        return $sums;
    }

    private static function built(): bool
    {
        return str_contains(Artisan::output(), '; 0 remaining.');
    }

    /** @param array<string,mixed> $options */
    private function lookup(string $action, int $version, array $options = []): int
    {
        return Artisan::call('lookup:index', ['action' => $action, 'version' => $version] + $options);
    }

    private static function encoded(string $key): string
    {
        return 'base64:'.base64_encode($key);
    }

    public function test_lookup_generations_build_resumably_activate_only_when_complete_and_fail_closed(): void
    {
        $env = config('keys.lookup');
        self::assertCount(4, Keys::lookup(), 'dev/test.sh supplies four synthetic lookup key versions.');
        self::assertFalse(DB::table('lookup_generations')->exists(), 'Run this group before any generation exists.');
        $a = $this->pending();
        $b = $this->pending();
        $c = $this->pending(['name' => 'Other  Person', 'phone' => '01800-000 000']);
        $terms = ['fixture guest', 'Guest', 'other person', 'PERSON', '01700-000 000', '+8801800000000'];
        $legacy = array_combine($terms, array_map($this->search(...), $terms));
        self::assertContains($c, $legacy['PERSON']);
        self::assertNotContains($c, $legacy['Guest']);
        self::assertTrue($this->flag($a) && $this->flag($b));
        self::assertFalse($this->flag($c));

        config(['keys.lookup' => '']);
        self::assertSame(1, $this->lookup('create', 1));
        self::assertStringContainsString('No LOOKUP_KEYS entry', Artisan::output());
        config(['keys.lookup' => $env]);
        self::assertSame(2, Artisan::call('lookup:index', ['action' => 'create', 'version' => 0]));
        self::assertSame(0, $this->lookup('create', 1));
        self::assertSame(1, $this->lookup('create', 2), 'Only one generation is built at a time.');

        // While it is being built, every new order write maintains it.
        $d = $this->pending();
        $revision = DB::table('order_revisions')->where('order_id', $this->order($d)->id)->value('id');
        self::assertSame(4, DB::table('lookup_digests')->where('generation', 1)->where('revision_id', $revision)->count(), 'Phone plus whole name and each word.');
        self::assertTrue(DB::table('order_duplicates')->where('generation', 1)->where('order_id', $this->order($d)->id)->exists());
        $legacy = array_combine($terms, array_map($this->search(...), $terms));
        $flags = array_map($this->flag(...), [$a, $b, $c, $d]);
        $before = $this->history();

        // A wrong key version stops every step before any projection is written.
        config(['keys.lookup' => '1:'.self::encoded(hash('sha256', 'wrong lookup fixture', true))]);
        self::assertSame(1, $this->lookup('build', 1, ['--apply' => true]));
        self::assertStringContainsString('Lookup key missing or wrong', Artisan::output());
        config(['keys.lookup' => $env]);

        // Dry run validates every sealed contact and writes nothing.
        $projected = DB::table('lookup_digests')->where('generation', 1)->count();
        self::assertSame(0, $this->lookup('build', 1, ['--batch' => 2000, '--batches' => 10]));
        self::assertStringContainsString('Validated (dry run)', Artisan::output());
        self::assertSame($projected, DB::table('lookup_digests')->where('generation', 1)->count());
        self::assertSame(0, (int) DB::table('lookup_generations')->where('version', 1)->value('revisions_done'));

        // A wrong encryption key is refused with the revision id only.
        $encrypter = app('encrypter');
        app()->instance('encrypter', new Encrypter(random_bytes(32), 'AES-256-CBC'));
        Crypt::clearResolvedInstance('encrypter');
        try {
            self::assertSame(1, $this->lookup('build', 1));
            self::assertMatchesRegularExpression('/\ARevision \d+ cannot be decrypted with the configured keys\.\s*\z/', Artisan::output());
        } finally {
            app()->instance('encrypter', $encrypter);
            Crypt::clearResolvedInstance('encrypter');
        }

        // Interrupted build: activation proves incompleteness and readers stay on the legacy index.
        self::assertSame(0, $this->lookup('build', 1, ['--apply' => true, '--batch' => 2, '--batches' => 1]));
        $partial = DB::table('lookup_generations')->where('version', 1)->sole();
        self::assertGreaterThan(0, $partial->revisions_done);
        self::assertSame(1, $this->lookup('activate', 1));
        self::assertMatchesRegularExpression('/incomplete: \d+ projections missing/', Artisan::output());
        self::assertSame('building', DB::table('lookup_generations')->where('version', 1)->value('state'));
        self::assertSame($legacy['Guest'], $this->search('Guest'));

        // Resume from the stored cursor, then activate.
        do {
            self::assertSame(0, $this->lookup('build', 1, ['--apply' => true, '--batch' => 50, '--batches' => 2]));
        } while (! self::built());
        self::assertGreaterThanOrEqual($partial->revisions_done, DB::table('lookup_generations')->where('version', 1)->value('revisions_done'));
        self::assertSame(0, $this->lookup('activate', 1));
        self::assertSame('active', DB::table('lookup_generations')->where('version', 1)->value('state'));
        foreach ($terms as $term) {
            self::assertSame($legacy[$term], $this->search($term), "Search for '$term' changed.");
        }
        self::assertSame($flags, array_map($this->flag(...), [$a, $b, $c, $d]));
        self::assertSame($before, $this->history(), 'Sealed history and legacy indexes are never rewritten.');

        // Projections follow edits of the current basket.
        $command = ['reference' => $b, 'action' => 'edit', 'version' => $this->order($b)->version, 'revision' => 1, 'items' => [['sku' => $this->sku, 'quantity' => 2]]];
        $proposal = (new Lifecycle)->preview($this->manual, $command)['proposal'];
        (new Lifecycle)->perform($this->manual, random_bytes(32), $command + ['agreed' => true, 'fingerprint' => $proposal['fingerprint']]);
        self::assertFalse($this->flag($b));
        self::assertTrue($this->flag($a) && $this->flag($d));
        self::assertSame(2, DB::table('lookup_digests')->where('generation', 1)->whereIn('revision_id', DB::table('order_revisions')->where('order_id', $this->order($b)->id)->pluck('id'))->where('purpose', 'phone')->count());

        // Missing key once active: search and duplicate signals pause rather than fall back.
        config(['keys.lookup' => explode(',', $env)[1]]);
        try {
            (new StudioRead)->page(['screen' => 'orders', 'search' => 'Guest']);
            self::fail('Search ran without its generation key.');
        } catch (HttpException $e) {
            self::assertSame([503, 'Search is paused'], [$e->getStatusCode(), $e->getMessage()]);
        }
        config(['keys.lookup' => $env]);

        // Rotation to generation 2. Activation waits for an open order write and includes it.
        self::assertSame(0, $this->lookup('create', 2));
        do {
            self::assertSame(0, $this->lookup('build', 2, ['--apply' => true, '--batch' => 500]));
        } while (! self::built());
        DB::beginTransaction();
        try {
            Lookup::writable();
            $activate = new Process([PHP_BINARY, 'artisan', 'lookup:index', 'activate', '2'], base_path());
            $activate->start();
            $waited = 0;
            while (! DB::table('information_schema.PROCESSLIST')->where('INFO', 'like', '%`lookup_state`%for update%')->where('TIME', '>=', 1)->exists()) {
                self::assertTrue($activate->isRunning() && $waited++ < 400, 'Activation never waited for the open order write.');
                usleep(25000);
            }
            $e = $this->pending();
            DB::commit();
        } catch (\Throwable $error) {
            DB::rollBack();
            throw $error;
        }
        self::assertSame(0, $activate->wait(), $activate->getErrorOutput().$activate->getOutput());
        self::assertSame(['retired', 'active'], DB::table('lookup_generations')->orderBy('version')->pluck('state')->all());
        self::assertTrue(DB::table('order_duplicates')->where('generation', 2)->where('order_id', $this->order($e)->id)->exists());
        self::assertContains($e, $this->search('fixture guest'));
        self::assertTrue($this->flag($e));
        self::assertSame($legacy['PERSON'], $this->search('PERSON'));

        foreach ([fn () => DB::table('lookup_generations')->where('version', 1)->update(['state' => 'active']),
            fn () => DB::table('lookup_generations')->where('version', 1)->delete(),
            fn () => DB::table('lookup_generations')->where('version', 2)->update(['revisions_done' => 0])] as $change) {
            try {
                $change();
                self::fail('A generation moved backwards.');
            } catch (QueryException $error) {
                self::assertStringContainsString('Lookup generations only move forward', $error->getMessage());
            }
        }
        self::assertSame(1, $this->lookup('create', 1));
        Artisan::call('lookup:index', ['action' => 'status']);
        self::assertStringNotContainsString('base64', Artisan::output());
    }

    public function test_app_key_rotation_keeps_sealed_records_readable_and_stored_digests_stable(): void
    {
        $ref = $this->pending();
        $row = DB::table('order_revisions')->where('order_id', $this->order($ref)->id)->sole();
        $old = Crypt::getKey();
        self::assertSame($old, Keys::integrity());
        $coupon = Rule::coupon('WINTER');
        $sealed = Crypt::encryptString('sealed before rotation');

        // Rotating APP_KEY without pinning INTEGRITY_KEY is refused at boot and at use.
        $new = random_bytes(32);
        config(['app.key' => self::encoded($new), 'app.previous_keys' => [self::encoded($old)]]);
        foreach ([Keys::integrity(...), Keys::check(...)] as $check) {
            try {
                $check();
                self::fail('Rotation without a pinned integrity key was accepted.');
            } catch (LogicException $e) {
                self::assertStringContainsString('INTEGRITY_KEY', $e->getMessage());
            }
        }

        config(['keys.integrity' => self::encoded($old)]);
        Keys::check();
        $encrypter = app('encrypter');
        app()->instance('encrypter', (new Encrypter($new, 'AES-256-CBC'))->previousKeys([$old]));
        Crypt::clearResolvedInstance('encrypter');
        try {
            $contact = json_decode(Crypt::decryptString($row->contact), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame($row->phone_index, Snapshot::phoneKey($contact['phone']));
            self::assertSame($coupon, Rule::coupon('WINTER'));
            self::assertSame('sealed before rotation', Crypt::decryptString($sealed));
            $fresh = Crypt::encryptString('sealed after rotation');
            try {
                (new Encrypter($old, 'AES-256-CBC'))->decryptString($fresh);
                self::fail('New data was sealed with a previous key.');
            } catch (DecryptException) {
            }
        } finally {
            app()->instance('encrypter', $encrypter);
            Crypt::clearResolvedInstance('encrypter');
        }

        // Keys are never shared across domains.
        $lookup = Keys::lookup();
        config(['commerce.key' => self::encoded(reset($lookup))]);
        try {
            Keys::check();
            self::fail('A lookup key was accepted as the guest key.');
        } catch (LogicException $e) {
            self::assertStringContainsString('distinct', $e->getMessage());
        }
    }

    public function test_guest_copy_rotation_reseals_without_changing_links_or_verifiers(): void
    {
        $ref = $this->pending();
        $id = $this->order($ref)->id;
        $before = DB::table('guest_credentials')->where('order_id', $id)->sole();
        $token = (new GuestSecret($this->copy))->recover("order:$ref:1", $before->sealed, $before->verifier);
        $next = random_bytes(32);
        try {
            (new GuestSecret($next))->recover("order:$ref:1", $before->sealed, $before->verifier);
            self::fail('A rotated key read a copy without its previous key.');
        } catch (DecryptException) {
        }
        self::assertSame($token, (new GuestSecret($next, [$this->copy]))->recover("order:$ref:1", $before->sealed, $before->verifier));

        config(['commerce.key' => self::encoded($next), 'keys.guest_previous' => self::encoded($this->copy)]);
        Artisan::call('guest:reseal');
        self::assertStringContainsString('Would reseal', Artisan::output());
        self::assertSame($before->sealed, DB::table('guest_credentials')->where('order_id', $id)->value('sealed'));
        Artisan::call('guest:reseal', ['--apply' => true, '--batch' => 7]);
        // Copies from other synthetic keys stay unreadable and are reported, never dropped.
        self::assertStringContainsString('Resealed', Artisan::output());
        $after = DB::table('guest_credentials')->where('order_id', $id)->sole();
        self::assertNotSame($before->sealed, $after->sealed);
        self::assertSame([$before->verifier, $before->epoch, $before->restore_epoch], [$after->verifier, $after->epoch, $after->restore_epoch]);
        self::assertSame($token, (new GuestSecret($next))->recover("order:$ref:1", $after->sealed, $after->verifier));
        self::assertNotSame('', (new GuestAccess(new GuestSecret($next)))->redeem("$ref.$token"));
        self::assertNull((new GuestSecret($next))->reseal("order:$ref:1", $after->sealed, $after->verifier));
        config(['commerce.key' => 'base64:short']);
        self::assertSame(2, Artisan::call('guest:reseal'));
    }

    public function test_emergency_lock_revokes_sessions_and_optionally_every_other_passkey(): void
    {
        $this->loginWith($this->device);
        $backup = new Authenticator;
        $options = $this->visit('/backup/options', '{}')->assertOk()->json();
        $this->visit('/backup', $backup->register($options))->assertNoContent();
        $epoch = DB::table('users')->value('epoch');
        $kept = (int) DB::table('passkeys')->where('name', '!=', 'Primary')->value('id');

        $this->artisan('owner:access', ['action' => 'lock'])->expectsConfirmation('Owner or custodian verified, and revoking every Studio session authorized?', 'no')->assertFailed();
        $this->visit('/session')->assertOk();
        self::assertSame(2, Artisan::call('owner:access', ['action' => 'recover', '--keep' => (string) $kept]));
        $this->artisan('owner:access', ['action' => 'lock', '--keep' => '999999'])
            ->expectsConfirmation('Owner or custodian verified, and revoking every Studio session and every passkey except #999999 authorized?', 'yes')
            ->expectsOutput('That passkey is not enrolled.')->assertFailed();
        self::assertSame(2, DB::table('passkeys')->count());

        $this->artisan('owner:access', ['action' => 'lock', '--keep' => (string) $kept])
            ->expectsConfirmation("Owner or custodian verified, and revoking every Studio session and every passkey except #$kept authorized?", 'yes')
            ->assertSuccessful();
        self::assertSame([$kept], DB::table('passkeys')->pluck('id')->all());
        self::assertSame(0, DB::table('sessions')->count());
        self::assertSame($epoch + 1, DB::table('users')->value('epoch'));
        $this->visit('/session')->assertUnauthorized();
        $this->cookie = '';
        $this->visit('/sign-in')->assertOk();
        $this->visit('/assertion', $this->device->sign($this->challenge()))->assertForbidden();
        $this->loginWith($backup);
        $this->visit('/enrol')->assertNotFound();
        self::assertTrue(DB::table('security_events')->where('event', 'emergency-lock')->where('passkey_id', $kept)->exists());
    }

    public function test_supervised_recovery_after_both_devices_are_lost_issues_one_bounded_enrolment(): void
    {
        $this->loginWith($this->device);
        $stale = $this->cookie;
        $epoch = DB::table('users')->value('epoch');
        $this->visit('/enrol')->assertNotFound();
        $this->artisan('owner:access', ['action' => 'recover'])
            ->expectsConfirmation('Owner identity independently verified by the custodian, and full recovery authorized? Every passkey and session will be revoked.', 'no')
            ->assertFailed();
        self::assertSame(1, DB::table('passkeys')->count());

        $grant = Emergency::recover();
        self::assertSame(0, DB::table('passkeys')->count());
        self::assertSame(0, DB::table('sessions')->count());
        self::assertSame($epoch + 1, DB::table('users')->value('epoch'));
        self::assertSame(hash('sha256', $grant), DB::table('first_owner')->value('verifier'));
        $this->visit('/session')->assertUnauthorized();
        $this->cookie = '';
        $this->visit('/sign-in')->assertOk();
        $this->visit('/assertion', $this->device->sign($this->challenge()))->assertForbidden();

        // The grant is bounded like first enrolment and reaches only the existing owner.
        $this->cookie = '';
        $this->visit('/enrol')->assertOk();
        $this->visit('/enrol/options', '{"grant":"'.str_repeat('A', 43).'"}')->assertForbidden();
        $options = $this->visit('/enrol/options', json_encode(['grant' => $grant], JSON_THROW_ON_ERROR))->assertOk()->json();
        self::assertNull(DB::table('first_owner')->value('verifier'), 'The grant is exchanged once.');
        $replacement = new Authenticator;
        $this->visit('/enrol', $replacement->register($options))->assertNoContent();
        self::assertSame(1, DB::table('users')->count());
        self::assertSame($epoch + 1, DB::table('users')->value('epoch'));
        $this->visit('/enrol')->assertNotFound();
        $this->cookie = '';
        $this->loginWith($replacement);
        $this->cookie = $stale;
        $this->visit('/session')->assertUnauthorized();
        self::assertSame(['enrolled', 'recovery-issued', 'enrolled'], array_values(array_intersect(
            DB::table('security_events')->orderBy('id')->pluck('event')->all(), ['recovery-issued', 'enrolled'])));

        // An expired recovery grant cannot be redeemed.
        $grant = Emergency::recover();
        $this->travel(601)->seconds();
        $this->cookie = '';
        $this->visit('/enrol')->assertOk();
        $this->visit('/enrol/options', json_encode(['grant' => $grant], JSON_THROW_ON_ERROR))->assertForbidden();
        DB::table('users')->delete();
        try {
            Emergency::recover();
            self::fail('Recovery ran without an enrolled owner.');
        } catch (RuntimeException $e) {
            self::assertSame('No owner is enrolled.', $e->getMessage());
        }
    }

    // H3: a writer whose REPEATABLE READ view predates a generation's creation or activation
    // must still maintain and consult the current generations once it holds the state lock.
    public function test_writers_with_an_older_read_view_follow_a_generation_created_or_activated_before_their_lock(): void
    {
        self::assertSame('active', DB::table('lookup_generations')->where('version', 2)->value('state'), 'Runs after the generation test.');
        $env = config('keys.lookup');
        $mysql = config('database.connections.mysql');
        config(['database.connections.peer' => $mysql, 'database.connections.writer' => $mysql]);
        $on = function (string $connection, \Closure $run): mixed {
            DB::setDefaultConnection($connection);
            try {
                return $run();
            } finally {
                DB::setDefaultConnection('mysql');
            }
        };
        // An open writer that has already read, so its view is fixed, but holds no lock yet.
        $view = function (): void {
            DB::connection('writer')->beginTransaction();
            DB::connection('writer')->select('SELECT COUNT(*) FROM lookup_generations');
        };
        // Operations that must open their own transaction: fix the view inside it, right
        // after the pause check and before any lookup lock, then let the peer commit.
        $inside = function (\Closure $peer): void {
            $done = false;
            DB::listen(function ($event) use (&$done, $peer): void {
                if (! $done && $event->connectionName === 'mysql' && str_contains($event->sql, '`ops_state`') && DB::transactionLevel() > 0) {
                    $done = true;
                    DB::connection('mysql')->select('SELECT COUNT(*) FROM lookup_generations');
                    $peer();
                }
            });
        };
        $edited = $this->pending();
        $edit = ['reference' => $edited, 'action' => 'edit', 'version' => $this->order($edited)->version, 'revision' => 1, 'items' => [['sku' => $this->sku, 'quantity' => 2]]];
        $edit += ['agreed' => true, 'fingerprint' => (new Lifecycle)->preview($this->manual, $edit)['proposal']['fingerprint']];

        // Creation commits after both writers fixed their views and before either takes the lock.
        $view();
        $created = false;
        $inside(function () use ($on, &$created): void {
            $created = true;
            self::assertSame(0, $on('peer', fn () => $this->lookup('create', 3)), Artisan::output());
            self::assertSame('building', DB::connection('peer')->table('lookup_generations')->where('version', 3)->value('state'));
            self::assertNull(DB::table('lookup_generations')->where('version', 3)->value('state'), "This writer's older view cannot see it.");
        });
        (new Lifecycle)->perform($this->manual, random_bytes(32), $edit);
        self::assertTrue($created);
        $website = $on('writer', function (): string {
            $reference = $this->pending();
            DB::commit();

            return $reference;
        });
        $revision = DB::table('order_revisions')->where('order_id', $this->order($website)->id)->value('id');
        self::assertSame(4, DB::table('lookup_digests')->where('generation', 3)->where('revision_id', $revision)->count(), 'Website write maintains the new generation.');
        self::assertTrue(DB::table('order_duplicates')->where('generation', 3)->where('order_id', $this->order($website)->id)->exists());
        $revision = DB::table('order_revisions')->where('order_id', $this->order($edited)->id)->where('revision', 2)->value('id');
        self::assertSame(4, DB::table('lookup_digests')->where('generation', 3)->where('revision_id', $revision)->count(), 'Studio edit maintains the new generation.');
        self::assertTrue(DB::table('order_duplicates')->where('generation', 3)->where('order_id', $this->order($edited)->id)->exists());

        do {
            self::assertSame(0, $this->lookup('build', 3, ['--apply' => true, '--batch' => 500]));
        } while (! self::built());

        // Activation, then a matching order, both commit after the writers fixed their views.
        $phone = '01900-000 003';
        $view();
        $first = null;
        $inside(function () use ($on, $phone, &$first): void {
            self::assertSame(0, $on('peer', fn () => $this->lookup('activate', 3)), Artisan::output());
            $first = $on('peer', fn () => $this->pending(['phone' => $phone]));
        });
        $body = json_decode($this->body($this->orders->quote($this->manual, $this->items, Zone::Inside)), true, flags: JSON_THROW_ON_ERROR);
        $body['contact'] = ['phone' => $phone] + $body['contact'];
        $manual = $this->orders->createConfirmed($this->manual, random_bytes(32), json_encode($body, JSON_THROW_ON_ERROR), Zone::Inside)->reference;
        self::assertIsString($first);
        self::assertFalse(DB::table('order_duplicates')->where('generation', 2)->where('order_id', $this->order($first)->id)->exists());
        self::assertSame(1, (int) $this->order($manual)->possible_duplicate, 'The Studio order recorded the duplicate seen through the current generation.');
        self::assertTrue(DB::table('order_duplicates')->where('generation', 3)->where('order_id', $this->order($manual)->id)->exists());
        self::assertFalse(DB::table('order_duplicates')->where('generation', 2)->where('order_id', $this->order($manual)->id)->exists());
        // Without generation 3's key the stale website writer stops; it never falls back to retired generation 2.
        config(['keys.lookup' => implode(',', array_slice(explode(',', $env), 0, 2))]);
        $on('writer', function () use ($phone): void {
            try {
                $this->denied(503, fn () => $this->pending(['phone' => $phone]));
            } finally {
                DB::rollBack();
            }
        });
        config(['keys.lookup' => $env]);
        self::assertSame(['retired', 'retired', 'active'], DB::table('lookup_generations')->orderBy('version')->pluck('state')->all());
        self::assertContains($manual, $this->search($phone));
    }

    // F-03: order writes take their generations only from lookup_state. A missing or malformed
    // value stops the write with 503; it never falls back to the legacy index or skips one.
    public function test_a_missing_or_malformed_lookup_state_stops_every_order_write(): void
    {
        $good = (string) DB::table('lookup_state')->where('id', 1)->value('generations');
        $current = json_decode($good, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([['version' => 3, 'state' => 'active']], array_map(fn ($g) => ['version' => $g['version'], 'state' => $g['state']], $current));
        $active = $current[0];
        $orders = DB::table('orders')->count();
        $damaged = [
            null, '{}', '"generations"', '[1]', '{"a":'.json_encode($active).'}', '[{"version":3}]',
            json_encode([['version' => '3'] + $active]), json_encode([['state' => 'retired'] + $active]),
            json_encode([['key_check' => null] + $active]), json_encode([$active, ['version' => 4] + $active]),
            json_encode([['version' => 2, 'state' => 'building'] + $active, ['version' => 2] + $active]),
            json_encode([$active, ['version' => 2, 'state' => 'building'] + $active]),
        ];
        foreach ($damaged as $value) {
            DB::table('lookup_state')->where('id', 1)->update(['generations' => $value]);
            try {
                $this->denied(503, fn () => $this->pending());
                $this->denied(503, fn () => DB::transaction(fn () => Lookup::writing()));
            } finally {
                DB::table('lookup_state')->where('id', 1)->update(['generations' => $good]);
            }
        }
        self::assertSame($orders, DB::table('orders')->count(), 'No order was written through damaged state.');
        // An empty list is the legitimate state before the first generation: the legacy index.
        DB::table('lookup_state')->where('id', 1)->update(['generations' => '[]']);
        try {
            self::assertSame(['writable' => [], 'active' => null], DB::transaction(fn () => Lookup::writing()));
        } finally {
            DB::table('lookup_state')->where('id', 1)->update(['generations' => $good]);
        }
        $this->pending();
        self::assertSame($orders + 1, DB::table('orders')->count());
    }

    // F-07: a Studio edit holding its order header, a build holding its generation row and an
    // activation holding lookup_state form a real three-way lock cycle. Once it clears, the edit's
    // foreign-key check on the generation row can meet the build again (a two-way cycle). MySQL
    // rolls back one participant each time, the bounded retry (three attempts) completes, and every
    // projection matches the sealed history.
    public function test_a_three_way_lock_cycle_of_edit_build_and_activation_retries_without_corruption(): void
    {
        self::assertSame('active', DB::table('lookup_generations')->where('version', 3)->value('state'), 'Runs after the H3 test.');
        config(['database.connections.peer' => config('database.connections.mysql'),
            'database.connections.monitor' => ['username' => 'fixture_monitor', 'database' => 'information_schema'] + config('database.connections.mysql')]);
        $peer = DB::connection('peer');
        self::assertSame(0, $this->lookup('create', 4), Artisan::output());
        $edited = $this->pending();
        $order = $this->order($edited);
        $edit = ['reference' => $edited, 'action' => 'edit', 'version' => $order->version, 'revision' => 1, 'items' => [['sku' => $this->sku, 'quantity' => 2]]];
        $edit += ['agreed' => true, 'fingerprint' => (new Lifecycle)->preview($this->manual, $edit)['proposal']['fingerprint']];
        $deadlocks = fn (): int => (int) DB::connection('monitor')->table('INNODB_METRICS')->where('NAME', 'lock_deadlocks')->where('STATUS', 'enabled')->sole()->COUNT;
        $before = $deadlocks();
        $build = new Process([PHP_BINARY, 'artisan', 'lookup:index', 'build', '4', '--apply', '--batch=2000'], base_path());
        $activate = new Process([PHP_BINARY, 'artisan', 'lookup:index', 'activate', '4'], base_path());
        $blocked = function (Process $process, string $table) use ($peer): void {
            for ($i = 0; ! $peer->table('information_schema.PROCESSLIST')->where('INFO', 'like', "%`$table`%for update%")->where('TIME', '>=', 1)->exists(); $i++) {
                self::assertTrue($process->isRunning() && $i < 400, "Never blocked on $table: ".$process->getErrorOutput().$process->getOutput());
                usleep(25000);
            }
        };
        $started = false;
        $headers = 0;
        DB::listen(function ($event) use (&$started, &$headers, $build, $activate, $blocked): void {
            // Right after the edit locks its order header, before it share-locks lookup_state.
            if ($event->connectionName === 'mysql' && DB::transactionLevel() > 0
                && str_contains($event->sql, 'from `orders` where `id` = ?') && str_contains($event->sql, 'for update')) {
                $headers++;
            }
            if (! $started && $headers === 1) {
                $started = true;
                $build->start();
                $blocked($build, 'orders');
                $activate->start();
                $blocked($activate, 'lookup_generations');
            }
        });
        $key = random_bytes(32);
        $result = (new Lifecycle)->perform($this->manual, $key, $edit);
        self::assertTrue($started);
        self::assertSame(0, $build->wait(), $build->getErrorOutput().$build->getOutput());
        $activated = $activate->wait();
        $detected = $deadlocks() - $before;
        self::assertGreaterThan(0, $detected, 'MySQL detected the cycle and rolled one transaction back.');
        // Evidence only: what this run observed. Edit attempts above 1 mean the edit was rolled back.
        file_put_contents(storage_path('logs/p5a-lock-cycle.json'), json_encode(['deadlocks_detected' => $detected,
            'edit_attempts' => $headers, 'build_exit' => $build->getExitCode(), 'activation_exit' => $activated], JSON_PRETTY_PRINT));
        // Whichever was rolled back retried. A rolled-back build lets activation run first and find
        // the generation incomplete, which it refuses; nothing half-written becomes active.
        self::assertTrue($activated === 0 || str_contains($activate->getErrorOutput().$activate->getOutput(), 'is incomplete'),
            $activate->getErrorOutput().$activate->getOutput());
        self::assertSame($result, (new Lifecycle)->perform($this->manual, $key, $edit), 'The edit replays its single committed result.');
        self::assertSame($order->version + 1, $this->order($edited)->version);
        self::assertSame(2, DB::table('order_revisions')->where('order_id', $order->id)->count());
        if ($activated !== 0) {
            do {
                self::assertSame(0, $this->lookup('build', 4, ['--apply' => true, '--batch' => 500]), Artisan::output());
            } while (! self::built());
            self::assertSame(0, $this->lookup('activate', 4), Artisan::output());
        }
        self::assertSame(['retired', 'retired', 'retired', 'active'], DB::table('lookup_generations')->orderBy('version')->pluck('state')->all());

        // Every projection of generation 4 matches the sealed history, recomputed here.
        $key4 = Keys::lookup()[4];
        foreach (DB::table('order_revisions')->orderBy('id')->get(['id', 'contact']) as $revision) {
            $contact = json_decode(Crypt::decryptString($revision->contact), true, flags: JSON_THROW_ON_ERROR);
            $digests = DB::table('lookup_digests')->where('generation', 4)->where('revision_id', $revision->id)->get(['purpose', 'digest']);
            self::assertSame([Lookup::phone($key4, $contact['phone'])], $digests->where('purpose', 'phone')->pluck('digest')->all());
            self::assertEqualsCanonicalizing(Lookup::names($key4, $contact['name']), $digests->where('purpose', 'name')->pluck('digest')->all());
        }
        $orders = 0;
        foreach (DB::table('orders')->whereNotNull('revision')->get(['id', 'revision']) as $row) {
            $current = DB::table('order_revisions')->where('order_id', $row->id)->where('revision', $row->revision)->sole(['id', 'contact']);
            $contact = json_decode(Crypt::decryptString($current->contact), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(Lookup::duplicate($key4, $contact['phone'], Snapshot::lines($current->id)),
                DB::table('order_duplicates')->where('generation', 4)->where('order_id', $row->id)->value('digest'));
            $orders++;
        }
        self::assertSame($orders, DB::table('order_duplicates')->where('generation', 4)->count());
        self::assertContains($edited, $this->search('fixture guest'));
    }
}
