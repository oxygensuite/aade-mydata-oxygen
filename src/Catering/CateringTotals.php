<?php

namespace OxygenSuite\AadeMyData\Catering;

/**
 * Full document totals, not the balance due: see CateringService::totals().
 */
final class CateringTotals
{
    private function __construct(
        public readonly float $netAmount,
        public readonly float $vatAmount,
        public readonly float $grossAmount,
    ) {}

    /**
     * @internal Reads the provider's answer; null when it cannot be read.
     *
     * @param array<array-key, mixed> $row
     */
    public static function tryFrom(array $row): ?self
    {
        $net = $row['total_net_amount'] ?? null;
        $vat = $row['total_vat_amount'] ?? null;
        $gross = $row['total_gross_amount'] ?? null;

        // The provider sums floats without rounding, so 0.1 + 0.2 arrives as 0.30000000000000004.
        return is_numeric($net) && is_numeric($vat) && is_numeric($gross)
            ? new self(round((float) $net, 2), round((float) $vat, 2), round((float) $gross, 2))
            : null;
    }

    /**
     * @internal
     */
    public function plus(self $other): self
    {
        return new self(
            round($this->netAmount + $other->netAmount, 2),
            round($this->vatAmount + $other->vatAmount, 2),
            round($this->grossAmount + $other->grossAmount, 2),
        );
    }
}
