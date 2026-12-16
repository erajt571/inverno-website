<?php

declare(strict_types=1);

namespace App\Pricing\Advanced;

use App\Finance\Funds;

// Bounded exact integer and rational arithmetic for whole-taka BDT pricing.
// Amounts are stored in integer poisha (100 poisha = 1 BDT) and bounded by
// Funds::MAX for exact JSON integer transport. Exact percentage benefits are
// tracked in 1/10,000 taka (taka-bps) so sum(exact) <= MAX_TAKA * 10,000 < PHP_INT_MAX.
final class ExactMath
{
    public const MAX_AMOUNT = Funds::MAX;

    public const MAX_TAKA = 90071992547409;

    public const POISHA_PER_TAKA = 100;

    public const BPS_SCALE = 10000;

    public const MAX_TAKA_BPS = 900719925474090000;

    public static function assert64Bit(): void
    {
        if (PHP_INT_SIZE < 8) {
            throw PricingException::overflow('64-bit integer runtime required.');
        }
    }

    public static function checkedAdd(int $a, int $b, int $limit = self::MAX_AMOUNT): int
    {
        if ($a < 0 || $b < 0 || $a > $limit || $b > $limit - $a) {
            throw PricingException::overflow('Addition exceeds pricing ceiling.');
        }

        return $a + $b;
    }

    public static function checkedSub(int $a, int $b): int
    {
        if ($b < 0 || $a < $b) {
            throw PricingException::invariant('Subtraction produced a negative pricing amount.');
        }

        return $a - $b;
    }

    public static function checkedMul(int $a, int $b, int $limit = self::MAX_AMOUNT): int
    {
        if ($a < 0 || $b < 0) {
            throw PricingException::overflow('Multiplication requires nonnegative operands.');
        }
        if ($a === 0 || $b === 0) {
            return 0;
        }
        if ($b > intdiv($limit, $a)) {
            throw PricingException::overflow('Multiplication exceeds pricing ceiling.');
        }

        return $a * $b;
    }

    public static function takaFromPoisha(int $poisha): int
    {
        if ($poisha < 0 || $poisha > self::MAX_AMOUNT || $poisha % self::POISHA_PER_TAKA !== 0) {
            throw PricingException::invalid('amount', 'Expected a bounded whole-taka poisha amount.');
        }

        return intdiv($poisha, self::POISHA_PER_TAKA);
    }

    public static function poishaFromTaka(int $taka): int
    {
        if ($taka < 0 || $taka > self::MAX_TAKA) {
            throw PricingException::overflow('Whole-taka amount exceeds pricing ceiling.');
        }

        return $taka * self::POISHA_PER_TAKA;
    }

    public static function takaBps(int $taka, int $bps): int
    {
        self::assert64Bit();
        if ($taka < 0 || $taka > self::MAX_TAKA || $bps < 0 || $bps > self::BPS_SCALE) {
            throw PricingException::overflow('Basis-point calculation exceeds supported bounds.');
        }

        return $taka * $bps;
    }

    public static function ceilDiv(int $numerator, int $denominator): int
    {
        if ($numerator < 0 || $denominator <= 0) {
            throw PricingException::invariant('Invalid ceiling division operands.');
        }
        if ($numerator === 0) {
            return 0;
        }

        return intdiv($numerator - 1, $denominator) + 1;
    }

    // D1 aggregate rounding: round total merchandise benefit UP once to whole taka.
    public static function ceilTakaBpsToTaka(int $takaBps): int
    {
        if ($takaBps < 0 || $takaBps > self::MAX_TAKA_BPS) {
            throw PricingException::overflow('Aggregate benefit exceeds supported bounds.');
        }

        return self::ceilDiv($takaBps, self::BPS_SCALE);
    }

    // Exact divmod(a * b, d) for nonnegative integers without overflow even when
    // a * b exceeds 64 bits (up to ~94 bits for d <= PHP_INT_MAX / 3).
    /** @return array{int, int} */
    public static function mulDivMod(int $a, int $b, int $d): array
    {
        self::assert64Bit();
        if ($a < 0 || $b < 0 || $d <= 0) {
            throw PricingException::invariant('Invalid rational division operands.');
        }
        if ($a === 0 || $b === 0) {
            return [0, 0];
        }
        if ($b <= intdiv(PHP_INT_MAX, $a)) {
            $product = $a * $b;

            return [intdiv($product, $d), $product % $d];
        }
        if ($d > intdiv(PHP_INT_MAX, 3)) {
            throw PricingException::overflow('Denominator exceeds doubling arithmetic bound.');
        }

        $baseQuotient = 0;
        if ($b >= $d) {
            $bq = intdiv($b, $d);
            $b %= $d;
            if ($bq > intdiv(PHP_INT_MAX, $a)) {
                throw PricingException::overflow('Rational quotient exceeds 64-bit integer.');
            }
            $baseQuotient = $a * $bq;
            if ($b === 0) {
                return [$baseQuotient, 0];
            }
        }

        $q = 0;
        $r = 0;
        $bits = decbin($a);
        $len = strlen($bits);
        for ($i = 0; $i < $len; $i++) {
            $r = 2 * $r + ($bits[$i] === '1' ? $b : 0);
            $step = intdiv($r, $d);
            if ($q > intdiv(PHP_INT_MAX - $step, 2)) {
                throw PricingException::overflow('Rational quotient exceeds 64-bit integer.');
            }
            $q = 2 * $q + $step;
            $r %= $d;
        }
        if ($q > PHP_INT_MAX - $baseQuotient) {
            throw PricingException::overflow('Rational quotient exceeds 64-bit integer.');
        }

        return [$baseQuotient + $q, $r];
    }

    // Exact comparison of proper fractions numA/denA <=> numB/denB with 0 <= num < den <= PHP_INT_MAX / 3.
    public static function compareProperFractions(int $numA, int $denA, int $numB, int $denB): int
    {
        if ($denA <= 0 || $denB <= 0 || $numA < 0 || $numB < 0 || $numA >= $denA || $numB >= $denB) {
            throw PricingException::invariant('Invalid proper fraction operands.');
        }
        if ($numA === 0 && $numB === 0) {
            return 0;
        }
        if ($numA === 0) {
            return -1;
        }
        if ($numB === 0) {
            return 1;
        }
        if ($denA === $denB) {
            return $numA <=> $numB;
        }
        if ($denB <= intdiv(PHP_INT_MAX, $numA) && $denA <= intdiv(PHP_INT_MAX, $numB)) {
            return ($numA * $denB) <=> ($numB * $denA);
        }

        // Exact comparison via mulDivMod(numA, denB, denA) vs numB (exact because numA/denA vs numB/denB
        // is equivalent to (numA * denB) / denA vs numB).
        [$q, $r] = self::mulDivMod($numA, $denB, $denA);
        if ($q !== $numB) {
            return $q <=> $numB;
        }

        return $r > 0 ? 1 : 0;
    }
}
