<?php

namespace OxygenSuite\AadeMyData\Catering;

use DateTimeImmutable;
use OxygenSuite\AadeMyData\Mapping\Values;

/**
 * An 8.6 delivery order that no invoice or receipt has settled in full yet.
 *
 * The amounts are the document's full totals, not the balance due: a partly billed order still
 * shows all of it, and removed items (recType 7 lines) are added, not subtracted.
 */
final class CateringOrder
{
    private function __construct(
        /** The provider's id, which CateringService::totals() takes. */
        public readonly string $id,
        public readonly ?string $uid,
        /** Null while the transmission to myDATA is still queued. */
        public readonly ?string $mark,
        public readonly ?string $series,
        public readonly ?string $number,
        public readonly ?string $tableNumber,
        public readonly DateTimeImmutable $issuedAt,
        public readonly float $netAmount,
        public readonly float $vatAmount,
        public readonly float $grossAmount,
        /** Null once the order has expired. */
        public readonly ?int $secondsUntilExpiration,
    ) {}

    public function isExpired(): bool
    {
        return $this->secondsUntilExpiration === null;
    }

    /**
     * @internal Reads one provider record; null when it cannot be read.
     *
     * @param array<array-key, mixed> $row
     */
    public static function tryFrom(array $row): ?self
    {
        $id = $row['id'] ?? null;
        $issuedAt = Values::instant($row['issued_at'] ?? null);
        $net = $row['total_net_amount'] ?? null;
        $vat = $row['total_vat_amount'] ?? null;
        $gross = $row['total_gross_amount'] ?? null;
        $seconds = $row['seconds_until_expiration'] ?? null;

        if (! is_string($id) || $issuedAt === null || ! is_numeric($net) || ! is_numeric($vat) || ! is_numeric($gross)) {
            return null;
        }

        return new self(
            id: $id,
            uid: Values::string($row['uid'] ?? null),
            mark: Values::string($row['mark'] ?? null),
            series: Values::string($row['series'] ?? null),
            number: Values::string($row['number'] ?? null),
            tableNumber: Values::string($row['table_number'] ?? null),
            issuedAt: $issuedAt,
            netAmount: (float) $net,
            vatAmount: (float) $vat,
            grossAmount: (float) $gross,
            secondsUntilExpiration: is_numeric($seconds) ? (int) $seconds : null,
        );
    }
}
