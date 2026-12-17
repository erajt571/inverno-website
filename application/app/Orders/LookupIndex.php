<?php

declare(strict_types=1);

namespace App\Orders;

use App\Integrity\Keys;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Controlled lifecycle of one lookup generation: create, resumable verified build,
// activation after a completeness proof. Sealed revisions are only read.
final class LookupIndex
{
    public static function create(int $version): void
    {
        $key = Keys::lookup()[$version] ?? throw new RuntimeException('No LOOKUP_KEYS entry for this version.');
        DB::transaction(function () use ($version, $key): void {
            DB::table('lookup_state')->where('id', 1)->lockForUpdate()->sole();
            if ((int) DB::table('lookup_generations')->max('version') >= $version) {
                throw new RuntimeException('Lookup versions must increase.');
            }
            if (DB::table('lookup_generations')->where('state', 'building')->exists()) {
                throw new RuntimeException('Finish or activate the generation already being built.');
            }
            DB::table('lookup_generations')->insert(['version' => $version, 'key_check' => Lookup::check($key), 'state' => 'building']);
            self::publish();
        }, 3);
    }

    /** Validate and project up to $batches batches. Nothing is written without $apply.
     * @return array{revisions:int, orders:int, remaining:int} */
    public static function build(int $version, bool $apply, int $batch, int $batches): array
    {
        $done = ['revisions' => 0, 'orders' => 0];
        $start = DB::table('lookup_generations')->where('version', $version)->first() ?? throw new RuntimeException('That generation is not being built.');
        $cursor = [(int) $start->revisions_done, (int) $start->orders_done];
        for ($i = 0; $i < $batches; $i++) {
            $step = DB::transaction(function () use ($version, $apply, $batch, $cursor) {
                $generation = self::building($version);
                $key = Lookup::key($version, $generation->key_check);
                if ($apply) {
                    $cursor = [(int) $generation->revisions_done, (int) $generation->orders_done];
                }
                // The order header lock matches every writer, so the current basket cannot change meanwhile.
                // Taken before the first plain read, so this view already holds every revision
                // committed before the lock and the basket reads below are current.
                $orders = DB::table('orders')->where('id', '>', $cursor[1])->whereNotNull('revision')
                    ->orderBy('id')->limit($batch)->lockForUpdate()->get(['id', 'revision']);
                $revisions = DB::table('order_revisions')->where('id', '>', $cursor[0])->orderBy('id')->limit($batch)->get(['id', 'contact', 'phone_index']);
                $last = $cursor[0];
                foreach ($revisions as $row) {
                    $contact = self::contact($row);
                    if ($apply) {
                        Lookup::project(['version' => $version, 'key' => $key], $row->id, null, $contact, []);
                    }
                    $last = $row->id;
                }
                $lastOrder = $cursor[1];
                foreach ($orders as $order) {
                    $revision = DB::table('order_revisions')->where('order_id', $order->id)->where('revision', $order->revision)->sole(['id', 'contact', 'phone_index']);
                    $contact = self::contact($revision);
                    if ($apply) {
                        DB::table('order_duplicates')->upsert(['generation' => $version, 'order_id' => $order->id,
                            'digest' => Lookup::duplicate($key, $contact['phone'], Snapshot::lines($revision->id))], ['generation', 'order_id'], ['digest']);
                    }
                    $lastOrder = $order->id;
                }
                if ($apply) {
                    DB::table('lookup_generations')->where('version', $version)->update(['revisions_done' => $last, 'orders_done' => $lastOrder]);
                }

                return ['revisions' => count($revisions), 'orders' => count($orders), 'cursor' => [$last, $lastOrder]];
            }, 3);
            $done['revisions'] += $step['revisions'];
            $done['orders'] += $step['orders'];
            $cursor = $step['cursor'];
            if (($step['revisions'] < $batch && $step['orders'] < $batch)) {
                break;
            }
        }
        $remaining = DB::table('order_revisions')->where('id', '>', $cursor[0])->count()
            + DB::table('orders')->where('id', '>', $cursor[1])->whereNotNull('revision')->count();

        return $done + ['remaining' => $remaining];
    }

    // Waits for open order writes, proves completeness, then switches readers atomically.
    public static function activate(int $version): void
    {
        DB::transaction(function () use ($version): void {
            DB::table('lookup_state')->where('id', 1)->lockForUpdate()->sole();
            $generation = self::building($version);
            Lookup::key($version, $generation->key_check);
            $missing = DB::table('order_revisions as r')->whereNotExists(fn ($q) => $q->from('lookup_digests as d')
                ->whereColumn('d.revision_id', 'r.id')->where('d.generation', $version)->where('d.purpose', 'phone'))->count()
                + DB::table('order_revisions as r')->whereNotExists(fn ($q) => $q->from('lookup_digests as d')
                    ->whereColumn('d.revision_id', 'r.id')->where('d.generation', $version)->where('d.purpose', 'name'))->count()
                + DB::table('orders as o')->whereNotNull('o.revision')->whereNotExists(fn ($q) => $q->from('order_duplicates as u')
                    ->whereColumn('u.order_id', 'o.id')->where('u.generation', $version))->count();
            if ($missing !== 0) {
                throw new RuntimeException("Generation $version is incomplete: $missing projections missing. Run build again.");
            }
            DB::table('lookup_generations')->where('state', 'active')->update(['state' => 'retired']);
            DB::table('lookup_generations')->where('version', $version)->update(['state' => 'active', 'activated_at' => now()->format('Y-m-d H:i:s.u')]);
            self::publish();
        }, 3);
    }

    // Under the exclusive lookup_state lock, taken before any plain read, so this view is current.
    private static function publish(): void
    {
        $current = DB::table('lookup_generations')->whereIn('state', ['building', 'active'])->orderBy('version')->get(['version', 'key_check', 'state'])
            ->map(fn ($g) => ['version' => (int) $g->version, 'key_check' => $g->key_check, 'state' => $g->state])->all();
        DB::table('lookup_state')->where('id', 1)->update(['generations' => json_encode($current, JSON_THROW_ON_ERROR)]);
    }

    private static function building(int $version): object
    {
        $generation = DB::table('lookup_generations')->where('version', $version)->lockForUpdate()->first();
        if ($generation === null || $generation->state !== 'building') {
            throw new RuntimeException('That generation is not being built.');
        }

        return $generation;
    }

    /** Decrypt and validate a sealed contact against its legacy index before use.
     * @return array<string,string> */
    private static function contact(object $row): array
    {
        try {
            $contact = json_decode(Crypt::decryptString($row->contact), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new RuntimeException("Revision $row->id cannot be decrypted with the configured keys.");
        }
        if (! is_array($contact) || ! is_string($contact['name'] ?? null) || trim($contact['name']) === '' || mb_strlen($contact['name']) > 100
            || ! is_string($contact['phone'] ?? null) || ! hash_equals($row->phone_index, Snapshot::phoneKey($contact['phone']))) {
            throw new RuntimeException("Revision $row->id does not match its legacy index.");
        }

        return $contact;
    }
}
