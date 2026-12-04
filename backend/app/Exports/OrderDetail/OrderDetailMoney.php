<?php

namespace App\Exports\OrderDetail;

use Money\Currencies\ISOCurrencies;
use Money\Currency;
use Money\Exception\UnknownCurrencyException;

/**
 * An amount as FleetOps stores it: an integer in the currency's minor unit (cents for USD,
 * whole yen for JPY), with the ISO currency code beside it.
 */
final class OrderDetailMoney
{
    /**
     * Digits after the decimal point when the currency is missing or unknown.
     */
    private const DEFAULT_DECIMALS = 2;

    private function __construct(
        public readonly int $minor,
        public readonly ?string $currency,
        public readonly int $decimals,
    ) {
    }

    /**
     * Null when there is no amount to show (null, empty or not a number).
     */
    public static function of(mixed $minor, mixed $currency): ?self
    {
        if (!is_numeric($minor)) {
            return null;
        }

        $code = is_string($currency) && trim($currency) !== '' ? strtoupper(trim($currency)) : null;

        return new self((int) round((float) $minor), $code, self::decimalsFor($code));
    }

    /**
     * The amount in the currency's major unit, for spreadsheet cells.
     */
    public function major(): float
    {
        return $this->minor / (10 ** $this->decimals);
    }

    /**
     * "USD 1,234.50". The code is written out instead of a symbol so "$" is never ambiguous.
     */
    public function format(): string
    {
        $amount = number_format($this->major(), $this->decimals, '.', ',');

        return $this->currency ? $this->currency . ' ' . $amount : $amount;
    }

    /**
     * A spreadsheet number format with as many decimals as the currency has.
     */
    public function numberFormat(): string
    {
        return $this->decimals > 0 ? '#,##0.' . str_repeat('0', $this->decimals) : '#,##0';
    }

    private static function decimalsFor(?string $code): int
    {
        if ($code === null) {
            return self::DEFAULT_DECIMALS;
        }

        try {
            return (new ISOCurrencies())->subunitFor(new Currency($code));
        } catch (UnknownCurrencyException|\InvalidArgumentException) {
            return self::DEFAULT_DECIMALS;
        }
    }
}
