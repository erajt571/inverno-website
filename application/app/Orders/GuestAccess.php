<?php

declare(strict_types=1);

namespace App\Orders;

use App\Finance\Ledger;
use App\Identity\GuestSecret;
use App\Integrity\Operation;
use App\Pricing\Agreement;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

// Always lock the header before the credential. Check both epochs on every read,
// including receipt replay and sessions derived before a restore or replacement.
final readonly class GuestAccess
{
    public function __construct(private GuestSecret $secrets) {}

    public static function restoreEpoch(): int
    {
        $epoch = config('commerce.restore_epoch');
        abort_unless(is_int($epoch) && $epoch > 0, 503);
        // A restored database raises its floor, so a stale GUEST_RESTORE_EPOCH can never
        // reactivate links issued before the restore.
        // No state row reads as no floor at all, so it fails closed like a stale epoch.
        $floor = DB::table('ops_state')->where('id', 1)->value('guest_epoch_floor');
        abort_unless($floor !== null && $epoch >= (int) $floor, 503);

        return $epoch;
    }

    private static function lock(string $reference, bool $active = true): object
    {
        abort_unless(DB::transactionLevel() && preg_match('/\A[a-f0-9]{32}\z/', $reference), 403);
        $order = DB::table('orders')->where('reference', $reference)->sharedLock()->first();
        abort_unless($order !== null, 403);
        $query = DB::table('guest_credentials')->where('order_id', $order->id);
        if ($active) {
            $query->whereNull('revoked_at')->where('restore_epoch', self::restoreEpoch())
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        }
        $credential = $query->lockForUpdate()->first();
        abort_unless($credential !== null, 403);

        return (object) ((array) $credential + ['reference' => $reference, 'revision' => $order->revision, 'status' => $order->status, 'header' => $order]);
    }

    private function token(object $row): string
    {
        return $this->secrets->recover("order:$row->reference:$row->epoch", $row->sealed, $row->verifier);
    }

    public function receipt(Channel $channel, #[SensitiveParameter] string $key, bool $confirm = false): ?Receipt
    {
        return DB::transaction(function () use ($channel, $key, $confirm) {
            $id = Operation::identity($channel->actor(), 'order.pending', $key);
            $result = DB::table('operations')->where('id', $id)->sharedLock()->value('result');
            $channel->authorize();
            if ($result === null) {
                return null;
            }
            $reference = Crypt::decryptString($result);
            $row = self::lock($reference);
            abort_unless($row->epoch === 1, 403);
            $revision = self::revision($row->order_id, 1);
            abort_unless(hash_equals($id, $revision->operation_id), 403);

            return new Receipt($reference, $revision->total_min, $revision->total_max, (bool) $revision->delivery_agreed,
                $this->token($row), $confirm ? 'confirmed' : 'pending', $revision->bag_revision, Agreement::display($revision));
        }, 3);
    }

    private static function revision(int $order, int $number): object
    {
        return DB::table('order_revisions')->where('order_id', $order)->where('revision', $number)->firstOrFail();
    }

    // Returned only inside the encrypted, host-only status cookie. No bearer copy.
    public function redeem(#[SensitiveParameter] string $code): string
    {
        abort_unless(preg_match('/\A([a-f0-9]{32})\.([a-zA-Z0-9_-]{43})\z/', $code, $match), 403);

        return DB::transaction(function () use ($match) {
            $row = self::lock($match[1]);
            abort_unless($this->secrets->matches("order:$row->reference:$row->epoch", $match[2], $row->verifier), 403);

            return $row->reference.'.'.$row->epoch.'.'.$row->restore_epoch.'.'.now()->addMinutes(15)->timestamp;
        }, 3);
    }

    /** @return array<string,mixed> */
    public static function status(#[SensitiveParameter] string $session): array
    {
        abort_unless(preg_match('/\A([a-f0-9]{32})\.(\d+)\.(\d+)\.(\d+)\z/', $session, $m), 403);

        return DB::transaction(function () use ($m) {
            $row = self::lock($m[1]);
            abort_unless($row->epoch === (int) $m[2] && $row->restore_epoch === (int) $m[3] && now()->timestamp < (int) $m[4], 403);
            $revision = self::revision($row->order_id, $row->revision);
            $contact = json_decode(Crypt::decryptString($revision->contact), true, flags: JSON_THROW_ON_ERROR);
            $tracking = $row->status === 'dispatched' ? DB::table('order_events')->where('order_id', $row->order_id)
                ->whereNotNull('tracking')->orderByDesc('version')->value('tracking') : null;

            $ledger = $row->header->payment_state === 'none' ? Ledger::read($row->header) : null;

            return ['reference' => $row->reference, 'state' => $row->status,
                'phone' => substr($contact['phone'], -3), 'tracking' => $tracking ? Crypt::decryptString($tracking) : null,
                'lines' => Snapshot::lines($revision->id), 'min' => $revision->total_min, 'max' => $revision->total_max,
                'estimated' => ! $revision->delivery_agreed, 'price' => Agreement::display($revision),
                'balance' => $ledger?->summary(), 'delivery' => $ledger?->customerDelivery()];
        }, 3);
    }

    // Studio service only. The owner verifies the requester privately against
    // known details and calls the registered number when identity is uncertain.
    public function manage(Request $request, #[SensitiveParameter] string $key, string $reference, int $expected,
        string $action, bool $contactVerified, ?int $revision = null): ?string
    {
        abort_unless(in_array($action, ['copy', 'replace', 'revoke'], true) && ($action === 'revoke' || $contactVerified), 403);
        $owner = Channel::instagram($request->user(), $request->session()->get('epoch'));
        $authorize = function () use ($request, $owner): void {
            $owner->authorize();
            $age = now()->timestamp - $request->session()->get('verified', 0);
            abort_unless($age >= 0 && $age < 300, 403);
        };
        $epoch = (new Operation)->run($owner->actor(), 'guest.manage', $key,
            json_encode([$reference, $expected, $action, $contactVerified, $revision], JSON_THROW_ON_ERROR),
            function (string $op) use ($reference, $expected, $action, $contactVerified, $owner, $revision): string {
                $row = self::lock($reference, $action === 'copy');
                abort_unless($row->epoch === $expected && ($revision === null || $row->revision === $revision), 409);
                DB::table('link_events')->insert(['operation_id' => $op, 'order_id' => $row->order_id, 'revision' => $row->revision, 'actor' => $owner->actor(), 'owner_epoch' => $owner->ownerEpoch(), 'credential_epoch' => $expected, 'action' => $action, 'contact_verified' => $contactVerified]);
                if ($action === 'copy') {
                    return (string) $expected;
                }
                $next = $expected + 1;
                $values = $action === 'revoke' ? ['revoked_at' => now()] :
                    $this->secrets->issue("order:$reference:$next") + ['restore_epoch' => self::restoreEpoch(), 'revoked_at' => null, 'expires_at' => null];
                DB::table('guest_credentials')->where('order_id', $row->order_id)->update(['epoch' => $next] + $values);

                return (string) $next;
            }, $authorize);

        if ($action === 'revoke') {
            return null;
        }

        return DB::transaction(function () use ($authorize, $reference, $epoch, $revision) {
            $authorize();
            $row = self::lock($reference);
            abort_unless((string) $row->epoch === $epoch && ($revision === null || $revision === $row->revision), 403);

            return $reference.'.'.$this->token($row);
        }, 3);
    }
}
