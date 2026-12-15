<?php

declare(strict_types=1);

namespace App\Pricing;

use App\Finance\Funds;
use App\Pricing\Advanced\PricingException;
use App\Pricing\Advanced\RuleDefinition;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use SensitiveParameter;

final class Rule
{
    public static function coupon(#[SensitiveParameter] mixed $value): ?string
    {
        abort_unless(is_string($value) && strlen($value) <= 40, 422, 'Check coupon');
        $code = strtoupper(trim($value));
        abort_unless($code === '' || preg_match('/\A[A-Z0-9_-]{1,32}\z/', $code), 422, 'Check coupon');

        return $code === '' ? null : hash_hmac('sha256', "coupon\0".$code, Crypt::getKey());
    }

    private static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        abort_unless(is_string($value) && preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d\z/', $value), 422, 'Check dates');
        $date = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $value, 'Asia/Dhaka');
        abort_unless($date && $date->format('Y-m-d\TH:i') === $value, 422, 'Check dates');

        return $date->utc()->toDateTimeString();
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed> */
    public static function make(#[SensitiveParameter] array $input): array
    {
        $scope = ['products', 'skus', 'collections', 'exclude_products', 'exclude_skus', 'exclude_collections'];
        abort_if(array_diff(array_keys($input), $scope, ['name', 'type', 'value', 'spend', 'quantity', 'priority', 'coupon', 'start', 'end']) !== [], 422);
        $name = $input['name'] ?? null;
        $type = $input['type'] ?? null;
        abort_unless(is_string($name) && trim($name) !== '' && mb_strlen($name) <= 60 && ! preg_match('/\p{C}/u', $name)
            && in_array($type, ['percent', 'fixed', 'delivery'], true), 422, 'Check offer');
        $rule = ['name' => trim($name), 'type' => $type, 'coupon' => self::coupon($input['coupon'] ?? ''),
            'start' => self::date($input['start'] ?? null), 'end' => self::date($input['end'] ?? null)];
        abort_if($rule['start'] && $rule['end'] && $rule['end'] <= $rule['start'], 422, 'End must follow start');
        // Percentages in basis points. All other money enters in poisha.
        foreach (['value' => $type === 'percent' ? 10000 : Funds::MAX, 'quantity' => 9999, 'spend' => Funds::MAX, 'priority' => 9999] as $key => $limit) {
            $x = $input[$key] ?? 0;
            abort_unless(is_int($x) && $x >= ($key === 'value' ? 1 : 0) && $x <= $limit
                && ! (($key === 'spend' || ($key === 'value' && $type !== 'percent')) && $x % 100), 422, 'Check benefit and conditions');
            $rule[$key] = $x;
        }
        foreach ($scope as $key) {
            $values = $input[$key] ?? [];
            abort_unless(is_array($values) && array_is_list($values) && count($values) <= 100, 422, 'Check selection');
            foreach ($values as $v) {
                abort_unless(str_ends_with($key, 'collections') ? is_string($v) && trim($v) !== '' && mb_strlen($v) <= 50
                    : is_int($v) && $v > 0 && $v <= Funds::MAX, 422, 'Check selection');
            }
            sort($values);
            $rule[$key] = array_values(array_unique($values));
        }

        return $rule;
    }

    /**
     * Domain-only validator for P4E2A advanced promotion definitions (simple + bxgy + mix_match).
     * Simple rules keep exact P4D Rule::make() semantics; advanced rules are canonicalized via RuleDefinition.
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public static function makeAdvanced(#[SensitiveParameter] array $input): array
    {
        $type = $input['type'] ?? null;
        if (in_array($type, RuleDefinition::SIMPLE_TYPES, true)) {
            return self::make($input);
        }
        abort_unless(is_string($type) && in_array($type, RuleDefinition::ALL_TYPES, true), 422, 'Check offer');
        abort_if(array_key_exists('campaign', $input) || array_key_exists('version', $input), 422, 'Check offer');

        $normalized = $input;
        $normalized['coupon'] = self::coupon($input['coupon'] ?? '');
        $normalized['start'] = self::date($input['start'] ?? null);
        $normalized['end'] = self::date($input['end'] ?? null);

        try {
            $def = RuleDefinition::fromArray(['campaign' => 1, 'version' => 1] + $normalized);
        } catch (PricingException $e) {
            abort(422, $e->getMessage());
        }

        return array_diff_key($def->toArray(), ['campaign' => true, 'version' => true]);
    }

    /** @param array<string,mixed> $rule
     * @param array<string,mixed> $line */
    public static function includes(array $rule, array $line): bool
    {
        $matches = static fn (string $prefix) => in_array($line['sku_id'], $rule[$prefix.'skus'], true)
            || in_array($line['product_id'], $rule[$prefix.'products'], true)
            || in_array($line['collection'], $rule[$prefix.'collections'], true);

        return ! $matches('exclude_') && ((! $rule['products'] && ! $rule['skus'] && ! $rule['collections']) || $matches(''));
    }
}
