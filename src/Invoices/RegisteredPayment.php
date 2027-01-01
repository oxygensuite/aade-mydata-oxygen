<?php

namespace OxygenSuite\AadeMyData\Invoices;

use DateTimeImmutable;
use Firebed\AadeMyData\Enums\PaymentType;
use OxygenSuite\AadeMyData\Mapping\Values;

/**
 * A payment the provider has recorded against an invoice.
 */
final class RegisteredPayment
{
    private function __construct(
        public readonly PaymentType $type,
        public readonly float $amount,
        public readonly ?float $tipAmount,
        public readonly ?string $info,
        public readonly ?string $transactionId,
        /**
         * The payment method mark. Null for a payment sent with the invoice, for one the provider never
         * transmits (a batch without a POS or IRIS payment), and while myDATA has not accepted it yet.
         */
        public readonly ?string $mark,
        public readonly DateTimeImmutable $createdAt,
    ) {}

    /**
     * @internal Reads one provider record; null when it cannot be read.
     *
     * @param array<array-key, mixed> $row
     */
    public static function tryFrom(array $row): ?self
    {
        $type = $row['type'] ?? null;
        $type = is_numeric($type) ? PaymentType::tryFrom((int) $type) : null;
        $amount = $row['amount'] ?? null;
        $tip = $row['tip_amount'] ?? null;
        $createdAt = Values::instant($row['created_at'] ?? null);

        if ($type === null || ! is_numeric($amount) || $createdAt === null) {
            return null;
        }

        return new self(
            type: $type,
            amount: (float) $amount,
            tipAmount: is_numeric($tip) ? (float) $tip : null,
            info: Values::string($row['info'] ?? null),
            transactionId: Values::string($row['transaction_id'] ?? null),
            mark: Values::string($row['mark'] ?? null),
            createdAt: $createdAt,
        );
    }
}
