<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Identity\GuestSecret;
use App\Integrity\Keys;
use App\Orders\Checkout;
use DomainException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\DB;

// After a GUEST_COPY_KEY rotation: move each sealed link copy to the current key.
// Verifiers, epochs and links are unchanged. Only then retire the previous key.
final class ResealGuestLinks extends Command
{
    protected $signature = 'guest:reseal {--apply : Write the resealed copies} {--batch=200}';

    protected $description = 'Re-encrypt guest link copies with the current GUEST_COPY_KEY without changing any link';

    public function handle(): int
    {
        $key = Checkout::key();
        $batch = filter_var($this->option('batch'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2000]]);
        if ($key === null || $batch === false) {
            $this->error($key === null ? 'GUEST_COPY_KEY is missing or not distinct.' : 'Use a batch of 1-2000.');

            return self::INVALID;
        }
        $secrets = new GuestSecret($key, Keys::guestPrevious());
        $apply = (bool) $this->option('apply');
        $total = ['moved' => 0, 'current' => 0, 'unreadable' => 0];
        $cursor = 0;
        while (($ids = DB::table('guest_credentials')->where('order_id', '>', $cursor)->orderBy('order_id')->limit($batch)->pluck('order_id')->all()) !== []) {
            // Header before credential, the same order as every guest access path.
            $counts = DB::transaction(function () use ($ids, $secrets, $apply): array {
                $counts = ['moved' => 0, 'current' => 0, 'unreadable' => 0];
                foreach ($ids as $id) {
                    $reference = DB::table('orders')->where('id', $id)->sharedLock()->value('reference');
                    $row = DB::table('guest_credentials')->where('order_id', $id)->lockForUpdate()->first(['epoch', 'sealed', 'verifier']);
                    try {
                        $sealed = $secrets->reseal("order:$reference:$row->epoch", $row->sealed, $row->verifier);
                    } catch (DecryptException|DomainException) {
                        $counts['unreadable']++;

                        continue;
                    }
                    if ($sealed === null) {
                        $counts['current']++;
                    } else {
                        $counts['moved']++;
                        if ($apply) {
                            DB::table('guest_credentials')->where('order_id', $id)->update(['sealed' => $sealed]);
                        }
                    }
                }

                return $counts;
            }, 3);
            foreach ($counts as $name => $count) {
                $total[$name] += $count;
            }
            $cursor = (int) end($ids);
        }
        $this->info(($apply ? 'Resealed' : 'Would reseal')." {$total['moved']}; already current {$total['current']}; unreadable {$total['unreadable']}.");
        if ($total['unreadable'] > 0) {
            $this->warn('Keep every previous key. Unreadable copies need an owner-verified link replacement.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
