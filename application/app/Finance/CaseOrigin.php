<?php

declare(strict_types=1);

namespace App\Finance;

use App\Integrity\Poisha;

// Canonical immutable source identity for an accepted replacement return or
// exchange. Every child case binds explicitly to its order, parent case,
// replacement handover entry, replacement delivery outcome entry, sealed SKU,
// historical edition, agreed unit price, accepted quantity, outcome day and
// bounded lineage depth. Never identify returned merchandise by bare SKU,
// current catalogue price or mutable product metadata.
final class CaseOrigin
{
    public const VERSION = 1;

    public const MAX_DEPTH = 16;

    /** @var list<string> */
    private const INPUT_KEYS = [
        'kind',
        'order_id',
        'parent_case',
        'shipment',
        'outcome',
        'sku_id',
        'edition_id',
    ];

    /** @var list<string> */
    private const CANONICAL_KEYS = [
        'version',
        'order_id',
        'kind',
        'parent_case',
        'shipment',
        'outcome',
        'line',
        'sku_id',
        'edition_id',
        'unit_price',
        'accepted_quantity',
        'source_day',
        'depth',
    ];

    /**
     * Validate caller-supplied source identity before canonical resolution.
     *
     * @return array{
     *     kind: 'replacement',
     *     order_id: int,
     *     parent_case: int,
     *     shipment: int,
     *     outcome: int,
     *     sku_id: int,
     *     edition_id: int
     * }
     */
    public static function validateInput(mixed $input, int $orderId): array
    {
        abort_unless(is_array($input), 422, 'Check return source');
        $keys = array_keys($input);
        abort_unless(
            count($keys) === count(self::INPUT_KEYS)
            && array_diff($keys, self::INPUT_KEYS) === []
            && array_diff(self::INPUT_KEYS, $keys) === [],
            422,
            'Check return source',
        );
        abort_unless(($input['kind'] ?? null) === 'replacement', 422, 'Check return source');
        foreach (['order_id', 'parent_case', 'shipment', 'outcome', 'sku_id', 'edition_id'] as $field) {
            abort_unless(is_int($input[$field] ?? null) && $input[$field] > 0, 422, 'Check return source');
        }
        abort_unless($input['order_id'] === $orderId, 409, 'Source order mismatch');
        abort_unless(
            $input['parent_case'] < $input['shipment'] && $input['shipment'] < $input['outcome'],
            422,
            'Check return source',
        );

        return [
            'kind' => 'replacement',
            'order_id' => $input['order_id'],
            'parent_case' => $input['parent_case'],
            'shipment' => $input['shipment'],
            'outcome' => $input['outcome'],
            'sku_id' => $input['sku_id'],
            'edition_id' => $input['edition_id'],
        ];
    }

    /**
     * Resolve and strictly verify a canonical 13-key origin against replayed
     * immutable parent case and replacement shipment facts.
     *
     * @param  array<string,mixed>  $parentCase
     * @param  array<string,mixed>  $input
     * @return array{
     *     version: int,
     *     order_id: int,
     *     kind: 'replacement',
     *     parent_case: int,
     *     shipment: int,
     *     outcome: int,
     *     line: int,
     *     sku_id: int,
     *     edition_id: int,
     *     unit_price: int,
     *     accepted_quantity: int,
     *     source_day: string,
     *     depth: int
     * }
     */
    public static function resolve(
        int $orderId,
        array $parentCase,
        Delivery $parentShipment,
        array $input,
        ?int $childEntry = null,
    ): array {
        $parentNo = (int) $parentCase['number'];
        abort_unless(in_array($parentCase['stage'] ?? null, ['shipped', 'resolved'], true), 409, 'Check return source');
        $shipment = $parentCase['shipment'] ?? null;
        $outcome = $parentShipment->outcome;
        $line = $parentCase['line'] ?? null;
        abort_unless(
            is_int($shipment) && $shipment > $parentNo && $shipment === $parentShipment->handover
            && is_int($outcome) && $outcome > $shipment
            && is_array($line),
            409,
            'Check return source',
        );
        if ($childEntry !== null) {
            abort_unless($outcome < $childEntry, 409, 'Check return source');
        }
        $status = $parentShipment->status();
        $outcomeLine = $status['lines'][0] ?? null;
        $sourceDay = $status['day'] ?? null;
        abort_unless(
            is_array($outcomeLine)
            && ($outcomeLine['line'] ?? null) === $shipment
            && is_int($outcomeLine['accepted'] ?? null)
            && is_string($sourceDay)
            && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $sourceDay) === 1,
            409,
            'Check return source',
        );
        $accepted = $outcomeLine['accepted'];
        abort_unless($accepted > 0, 422, 'No accepted replacement units');

        $skuId = $line['sku_id'] ?? null;
        $editionId = $line['edition_id'] ?? null;
        $unitPrice = $line['unit_price'] ?? null;
        abort_unless(
            is_int($skuId) && $skuId > 0
            && is_int($editionId) && $editionId > 0
            && is_int($unitPrice) && $unitPrice > 0 && $unitPrice <= Funds::MAX && $unitPrice % 100 === 0,
            409,
            'Check return source',
        );
        // Verify integer bounds on full accepted merchandise value.
        (new Poisha($unitPrice))->times($accepted);

        $parentDepth = isset($parentCase['origin']) ? (int) $parentCase['origin']['depth'] : 0;
        $depth = $parentDepth + 1;
        abort_unless($depth >= 1 && $depth <= self::MAX_DEPTH, 422, 'Return lineage depth exceeded');

        abort_unless(
            ($input['kind'] ?? null) === 'replacement'
            && ($input['order_id'] ?? null) === $orderId
            && ($input['parent_case'] ?? null) === $parentNo
            && ($input['shipment'] ?? null) === $shipment
            && ($input['outcome'] ?? null) === $outcome
            && ($input['sku_id'] ?? null) === $skuId
            && ($input['edition_id'] ?? null) === $editionId,
            409,
            'Check return source',
        );

        return [
            'version' => self::VERSION,
            'order_id' => $orderId,
            'kind' => 'replacement',
            'parent_case' => $parentNo,
            'shipment' => $shipment,
            'outcome' => $outcome,
            'line' => $shipment,
            'sku_id' => $skuId,
            'edition_id' => $editionId,
            'unit_price' => $unitPrice,
            'accepted_quantity' => $accepted,
            'source_day' => $sourceDay,
            'depth' => $depth,
        ];
    }

    /**
     * Strictly verify a stored canonical origin object during replay.
     *
     * @param  array<string,mixed>  $stored
     * @param  array<string,mixed>  $expected
     */
    public static function verifyCanonical(array $stored, array $expected): void
    {
        $keys = array_keys($stored);
        abort_unless(
            count($keys) === count(self::CANONICAL_KEYS)
            && array_diff($keys, self::CANONICAL_KEYS) === []
            && array_diff(self::CANONICAL_KEYS, $keys) === []
            && $stored === $expected,
            409,
            'Payment review required',
        );
    }

    /**
     * Build the exact immutable case_origins row persisted alongside the request.
     *
     * @param  array<string,mixed>  $origin
     * @return array<string,int|string>
     */
    public static function record(
        array $origin,
        int $caseNo,
        int $claimedQuantity,
        string $operationId,
        string $detailsJson,
    ): array {
        abort_unless(
            $claimedQuantity > 0
            && $claimedQuantity <= (int) $origin['accepted_quantity']
            && $caseNo > (int) $origin['outcome'],
            409,
            'Check return source',
        );

        return [
            'order_id' => (int) $origin['order_id'],
            'case_no' => $caseNo,
            'parent_case' => (int) $origin['parent_case'],
            'source_shipment' => (int) $origin['shipment'],
            'source_outcome' => (int) $origin['outcome'],
            'sku_id' => (int) $origin['sku_id'],
            'edition_id' => (int) $origin['edition_id'],
            'unit_price' => (int) $origin['unit_price'],
            'accepted_quantity' => (int) $origin['accepted_quantity'],
            'claimed_quantity' => $claimedQuantity,
            'source_day' => (string) $origin['source_day'],
            'depth' => (int) $origin['depth'],
            'operation_id' => $operationId,
            'origin_seal' => hash('sha256', $detailsJson),
        ];
    }
}
