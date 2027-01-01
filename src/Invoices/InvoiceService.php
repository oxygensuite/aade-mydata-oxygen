<?php

namespace OxygenSuite\AadeMyData\Invoices;

use Firebed\AadeMyData\Exceptions\MyDataAuthenticationException;
use Firebed\AadeMyData\Models\Invoice;
use Firebed\AadeMyData\Models\Response;
use InvalidArgumentException;
use OxygenSuite\AadeMyData\Api\CallsProvider;
use OxygenSuite\AadeMyData\Api\ProviderClient;
use OxygenSuite\AadeMyData\Api\ProviderException;
use OxygenSuite\AadeMyData\Api\ProviderResponse;
use OxygenSuite\AadeMyData\Exceptions\IssueTimeMissingException;
use OxygenSuite\AadeMyData\Exceptions\ProviderRejectionException;
use OxygenSuite\AadeMyData\Mapping\InvoiceMapper;
use OxygenSuite\AadeMyData\Response\ProviderResponseMapper;

/**
 * What the provider offers for an invoice beyond issuing it, reached through
 * OxygenProvider::invoices().
 */
final class InvoiceService
{
    use CallsProvider;

    public function __construct(private ProviderClient $client, private InvoiceMapper $mapper, private ProviderResponseMapper $responses) {}

    /**
     * Runs the provider's validation without issuing or transmitting anything. The Response
     * reads like the one SendInvoices returns, without a uid or mark; myDATA is not asked, so
     * it may still reject the document. An invoice the provider already holds is an error here,
     * while SendInvoices answers with its stored mark.
     *
     * @throws MyDataAuthenticationException
     * @throws InvalidArgumentException for a total cancellation of delivery orders, which the provider cannot validate
     */
    public function validate(Invoice $invoice): Response
    {
        if ($invoice->getInvoiceHeader()?->getTotalCancelDeliveryOrders() === true) {
            throw new InvalidArgumentException('The provider cannot validate a total cancellation of delivery orders.');
        }

        try {
            $payload = $this->mapper->map($invoice);

            return $this->responses->forValidation($this->call(fn (): ProviderResponse => $this->client->validateInvoice($payload)));
        } catch (IssueTimeMissingException $e) {
            return $this->responses->forMissingIssueTime($e);
        } catch (ProviderException $e) {
            return $this->responses->forTransportFailure($e);
        }
    }

    /**
     * The payments recorded against the invoice, newest first. After a lost SendPaymentsMethod
     * answer, look here before sending the payment again. A POS or IRIS payment sent that way is
     * not final without a mark: the provider removes it if myDATA rejects it, so look again before
     * relying on it. A payment sent with the invoice itself never gets a mark of its own.
     *
     * An invoice sent a second ago may still be a 404: retry once.
     *
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     * @return list<RegisteredPayment>
     */
    public function payments(string $mark): array
    {
        $response = ProviderRejectionException::unlessSuccessful($this->call(fn (): ProviderResponse => $this->client->findPayments($mark)));

        return $response->records(RegisteredPayment::tryFrom(...)) ?? throw ProviderRejectionException::unreadable($response);
    }

    /**
     * The myDATA XML of the invoice. One sent a second ago may still be a 404: retry once.
     *
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     */
    public function xml(string $mark): string
    {
        $response = ProviderRejectionException::unlessSuccessful($this->call(fn (): ProviderResponse => $this->client->showInvoiceMyData($mark)));

        // A maintenance or proxy page can be a 200 too, and must not be stored as the invoice.
        return str_contains($response->rawBody, '<InvoicesDoc') ? $response->rawBody : throw ProviderRejectionException::unreadable($response);
    }
}
