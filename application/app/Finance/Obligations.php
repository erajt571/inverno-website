<?php

declare(strict_types=1);

namespace App\Finance;

use App\Pricing\Advanced\AdvancedPrice;
use App\Pricing\Advanced\OverridePrice;
use App\Pricing\Advanced\PreservedOverridePrice;
use App\Pricing\Agreement;
use App\Pricing\NetPrice;
use Illuminate\Support\Facades\DB;

// Reconstruct the immutable order side independently of the financial stream.
// Gross-v1 facts retain their exact original allocation bytes.
final class Obligations
{
    /** @return list<array<string,mixed>> */
    public static function history(object $order): array
    {
        $revisions = DB::table('order_revisions as r')->join('order_seals as s', fn ($join) => $join
            ->on('r.order_id', 's.order_id')->on('r.revision', 's.revision'))
            ->where('r.order_id', $order->id)->orderBy('r.revision')
            ->get(['r.id', 'r.order_id', 'r.pricing', 'r.revision', 'r.pricing_version', 'r.operation_id', 'r.agreed_at', 'r.subtotal',
                'r.total_min', 'r.total_max', 'r.fee_min', 'r.fee_max', 'r.delivery_agreed', 's.line_count']);
        $lines = DB::table('order_lines')->whereIn('revision_id', $revisions->pluck('id'))->orderBy('id')
            ->get(['id', 'sku_id', 'edition_id', 'revision_id', 'quantity', 'unit_price', 'line_total'])->groupBy('revision_id');
        $events = DB::table('order_events')->where('order_id', $order->id)->orderBy('version')
            ->get(['revision', 'action', 'status', 'operation_id', 'actor', 'epoch', 'created_at']);
        $edits = $events->where('action', 'edit')->keyBy('revision');
        abort_unless($order->revision === $revisions->count() && $order->revision > 0
            && $order->revision === $edits->count() + 1 && $order->version === $events->count() + 1
            && ($events->last()->status ?? 'pending') === $order->status, 409, 'Payment review required');

        $facts = [];
        foreach ($revisions as $r) {
            $edit = $edits->get($r->revision);
            $isNet = in_array($r->pricing_version, [NetPrice::VERSION, AdvancedPrice::VERSION, OverridePrice::VERSION, PreservedOverridePrice::VERSION], true);
            abort_unless($r->revision === count($facts) + 1 && ($r->pricing_version === 'bdt-whole-v1' || $isNet)
                && ($r->revision === 1 || $edit?->operation_id === $r->operation_id)
                && $r->total_max <= Funds::MAX && $r->line_count > 0, 409, 'Payment review required');
            $net = [];
            $subtotal = 0;
            foreach ($lines->get($r->id, []) as $line) {
                abort_unless($line->line_total > 0 && $line->line_total <= Funds::MAX - $subtotal
                    && $line->line_total === $line->quantity * $line->unit_price, 409, 'Payment review required');
                $net[$line->id] = $line->line_total;
                $subtotal += $line->line_total;
            }
            abort_unless(count($net) === $r->line_count && $subtotal === $r->subtotal
                && ($isNet || ($r->pricing === null && $r->total_max === $subtotal + $r->fee_max && $r->total_min === $subtotal + $r->fee_min))
                && (! $r->delivery_agreed || $r->total_min === $r->total_max), 409, 'Payment review required');
            $facts[] = ['kind' => 'terms', 'revision' => $r->revision, 'operation_id' => $r->operation_id,
                'actor' => $edit->actor ?? $order->source, 'epoch' => $edit->epoch ?? null, 'created_at' => $r->agreed_at,
                'amount' => $r->delivery_agreed ? $r->total_max : null,
                'allocation' => $isNet ? Agreement::replay($r, $lines->get($r->id)->map(fn ($l) => (array) $l)->values()->all(), $order->source) : ['version' => 1, 'lines' => $net, 'delivery' => $r->delivery_agreed ? $r->fee_max : null]];
        }
        $parcel = DB::table('parcels')->where('order_id', $order->id)->first(['revision', 'operation_id', 'cod']);
        $closing = $events->whereIn('action', ['cancel', 'dispatch']);
        $closed = in_array($order->status, ['cancelled', 'dispatched'], true);
        abort_unless(($parcel !== null) === ($order->status === 'dispatched') && $closing->count() === (int) $closed
            && (in_array($order->status, ['pending', 'cancelled'], true) || $revisions->last()->delivery_agreed),
            409, 'Payment review required');
        if ($closed) {
            $event = $closing->first();
            abort_unless($event->revision === $order->revision && $event->status === $order->status
                && ($parcel ? $event->action === 'dispatch' && $parcel->revision === $event->revision
                    && $parcel->operation_id === $event->operation_id : $event->action === 'cancel'), 409, 'Payment review required');
            $facts[] = ['kind' => $parcel ? 'parcel' : 'cancel', 'revision' => $event->revision,
                'operation_id' => $event->operation_id, 'actor' => $event->actor, 'epoch' => $event->epoch,
                'amount' => $parcel->cod ?? 0, 'created_at' => $event->created_at];
        }

        return $facts;
    }
}
