<?php

namespace OxygenSuite\AadeMyData\Catering;

use Firebed\AadeMyData\Exceptions\MyDataAuthenticationException;
use OxygenSuite\AadeMyData\Api\CallsProvider;
use OxygenSuite\AadeMyData\Api\ProviderClient;
use OxygenSuite\AadeMyData\Api\ProviderException;
use OxygenSuite\AadeMyData\Api\ProviderResponse;
use OxygenSuite\AadeMyData\Exceptions\ProviderRejectionException;

/**
 * The open 8.6 delivery orders, reached through OxygenProvider::catering().
 */
final class CateringService
{
    use CallsProvider;

    /** Ids per request: they travel in the URL, and the provider answers 414 to one over 8 KB (about 200 ids). */
    private const IDS_PER_REQUEST = 100;

    /** The longest table the provider filters by; an order's own table may have up to 50 characters. */
    private const MAX_TABLE_FILTER = 20;

    public function __construct(private ProviderClient $client) {}

    /**
     * Every order still waiting to be settled, newest first, including those that expired.
     *
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     * @return list<CateringOrder>
     */
    public function pending(?string $table = null): array
    {
        return $this->orders('pending', $table);
    }

    /**
     * Only the pending orders whose time limit has passed.
     *
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     * @return list<CateringOrder>
     */
    public function expired(?string $table = null): array
    {
        return $this->orders('expired', $table);
    }

    /**
     * The sums of the given orders' full totals. Only those still pending count towards them.
     *
     * Not the balance due: a partly billed order counts in full, and removed items (recType 7
     * lines) are added, not subtracted. What a table still owes is for the ERP to compute.
     *
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     *
     * @param list<string> $ids CateringOrder::$id
     */
    public function totals(array $ids): CateringTotals
    {
        // Unique, so an id repeated across two requests is not counted twice.
        $chunks = array_chunk(array_unique($ids), self::IDS_PER_REQUEST);
        $totals = $this->totalsOf(array_shift($chunks) ?? []);

        foreach ($chunks as $chunk) {
            $totals = $totals->plus($this->totalsOf($chunk));
        }

        return $totals;
    }

    /**
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     *
     * @param list<string> $ids
     */
    private function totalsOf(array $ids): CateringTotals
    {
        $response = ProviderRejectionException::unlessSuccessful($this->call(fn (): ProviderResponse => $this->client->cateringDocumentTotals($ids)));

        return CateringTotals::tryFrom($response->body ?? []) ?? throw ProviderRejectionException::unreadable($response);
    }

    /**
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     * @return list<CateringOrder>
     */
    private function orders(string $status, ?string $table): array
    {
        // The provider trims the table, so a blank one would reach it as no table at all.
        $table = $table === null ? null : trim($table);

        // The provider ignores a falsy table ('' and '0') and refuses a long one: read every table and pick here.
        $pick = $table !== null && ($table === '' || $table === '0' || mb_strlen($table) > self::MAX_TABLE_FILTER);
        $filters = ['status' => $status];

        if ($table !== null && ! $pick) {
            $filters['table_number'] = $table;
        }

        $response = ProviderRejectionException::unlessSuccessful($this->call(fn (): ProviderResponse => $this->client->findCateringDocuments($filters)));

        $orders = $response->records(CateringOrder::tryFrom(...)) ?? throw ProviderRejectionException::unreadable($response);

        return $pick
            ? array_values(array_filter($orders, fn (CateringOrder $order): bool => $order->tableNumber === $table))
            : $orders;
    }
}
