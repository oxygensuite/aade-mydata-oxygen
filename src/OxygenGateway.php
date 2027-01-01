<?php

namespace OxygenSuite\AadeMyData;

use Firebed\AadeMyData\Exceptions\MyDataAuthenticationException;
use Firebed\AadeMyData\Exceptions\MyDataException;
use Firebed\AadeMyData\Http\CancelInvoice;
use Firebed\AadeMyData\Http\Gateway;
use Firebed\AadeMyData\Http\GuzzleGateway;
use Firebed\AadeMyData\Http\MyDataRequest;
use Firebed\AadeMyData\Http\SendInvoices;
use Firebed\AadeMyData\Http\SendPaymentsMethod;
use Firebed\AadeMyData\Models\Invoice;
use Firebed\AadeMyData\Models\InvoicesDoc;
use Firebed\AadeMyData\Models\PaymentMethod;
use Firebed\AadeMyData\Models\PaymentMethodsDoc;
use Firebed\AadeMyData\Models\Response;
use Firebed\AadeMyData\Models\ResponseDoc;
use Firebed\AadeMyData\Xml\ModelWriter;
use LogicException;
use OxygenSuite\AadeMyData\Api\CallsProvider;
use OxygenSuite\AadeMyData\Api\ProviderClient;
use OxygenSuite\AadeMyData\Api\ProviderException;
use OxygenSuite\AadeMyData\Api\ProviderResponse;
use OxygenSuite\AadeMyData\Api\UnauthorizedException;
use OxygenSuite\AadeMyData\Catering\CateringService;
use OxygenSuite\AadeMyData\Exceptions\IssueTimeMissingException;
use OxygenSuite\AadeMyData\Exceptions\ProviderRejectionException;
use OxygenSuite\AadeMyData\Invoices\InvoiceService;
use OxygenSuite\AadeMyData\Mapping\CompanyResolver;
use OxygenSuite\AadeMyData\Mapping\InvoiceMapper;
use OxygenSuite\AadeMyData\Mapping\PaymentMapper;
use OxygenSuite\AadeMyData\Mapping\PaymentMethodMapper;
use OxygenSuite\AadeMyData\Mapping\SignatureMapper;
use OxygenSuite\AadeMyData\Mapping\Values;
use OxygenSuite\AadeMyData\Response\ProviderResponseMapper;
use OxygenSuite\AadeMyData\Response\ResponseBatch;
use OxygenSuite\AadeMyData\Signatures\SignatureService;

/**
 * Routes SendInvoices, CancelInvoice and SendPaymentsMethod through the Oxygen provider;
 * every other request goes to AADE through the inner (default) gateway.
 */
final class OxygenGateway implements Gateway
{
    use CallsProvider;

    private Gateway $inner;
    private CompanyResolver $company;
    private InvoiceMapper $mapper;
    private PaymentMapper $payments;
    private ProviderResponseMapper $responses;
    private ResponseBatch $batch;
    private SignatureService $signatures;
    private InvoiceService $invoices;
    private CateringService $catering;

    public function __construct(private ProviderClient $client, ?Gateway $inner = null)
    {
        $this->inner = $inner ?? new GuzzleGateway();
        $this->company = new CompanyResolver();
        $this->mapper = new InvoiceMapper();
        $this->payments = new PaymentMapper(new PaymentMethodMapper());
        $this->responses = new ProviderResponseMapper();
        $this->batch = new ResponseBatch($this->responses);
        $this->signatures = new SignatureService($client, new SignatureMapper());
        $this->invoices = new InvoiceService($client, $this->mapper, $this->responses);
        $this->catering = new CateringService($client);
    }

    /**
     * POS signatures. Issuing one is not a myDATA request, so it has no place in the
     * gateway seam; it is reached from the registered gateway because that is where the
     * configured provider connection lives. See OxygenProvider::signatures().
     */
    public function signatures(): SignatureService
    {
        return $this->signatures;
    }

    /**
     * See OxygenProvider::invoices().
     */
    public function invoices(): InvoiceService
    {
        return $this->invoices;
    }

    /**
     * See OxygenProvider::catering().
     */
    public function catering(): CateringService
    {
        return $this->catering;
    }

    /**
     * See OxygenProvider::ping().
     */
    public function ping(): bool
    {
        try {
            $response = $this->call(fn (): ProviderResponse => $this->client->ping());

            // Only the provider answers with a pong; a proxy or maintenance page can be a 200 too.
            return $response->isSuccessful() && $response->get('pong') !== null;
        } catch (ProviderException) {
            return false;
        }
    }

    /**
     * See OxygenProvider::echo().
     *
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    public function echo(array $payload): array
    {
        $response = ProviderRejectionException::unlessSuccessful($this->call(fn (): ProviderResponse => $this->client->echo($payload)));

        // The body holds the API token, so an unreadable one stays out of the exception message.
        return $response->body ?? throw ProviderRejectionException::unreadable(new ProviderResponse($response->status, ''));
    }

    /**
     * @param array<string, mixed> $query
     */
    public function get(MyDataRequest $request, array $query): string
    {
        return $this->inner->get($request, $query);
    }

    /**
     * @throws MyDataException
     *
     * @param array<string, mixed>|null $query
     */
    public function post(MyDataRequest $request, ?array $query = null, ?string $body = null): string
    {
        return $this->call(fn (): string => match (true) {
            $request instanceof SendInvoices => $this->on($request)->sendInvoices($request->getInvoicesDoc() ?? throw new LogicException('OxygenGateway needs the invoice models: send through SendInvoices::handle().')),
            $request instanceof CancelInvoice => $this->on($request)->cancelInvoice($this->mark($query)),
            $request instanceof SendPaymentsMethod => $this->on($request)->sendPayments($request->getPaymentMethodsDoc() ?? throw new LogicException('OxygenGateway needs the payment models: send through SendPaymentsMethod::handle().')),
            default => $this->inner->post($request, $query, $body),
        });
    }

    /**
     * This gateway with its client on the request's connection, so a document goes to the
     * provider environment its own connection names rather than the default connection's.
     */
    private function on(MyDataRequest $request): self
    {
        $copy = clone $this;
        $copy->client = $this->client->on($request->connection());

        return $copy;
    }

    /**
     * @param array<string, mixed>|null $query
     */
    private function mark(?array $query): string
    {
        return Values::string($query['mark'] ?? null) ?? '';
    }

    /**
     * @throws UnauthorizedException
     */
    private function sendInvoices(InvoicesDoc $invoices): string
    {
        return ModelWriter::write($this->batch->collect($invoices, fn (Invoice $invoice): Response => $this->sendInvoice($invoice)));
    }

    /**
     * @throws UnauthorizedException
     */
    private function sendInvoice(Invoice $invoice): Response
    {
        try {
            $payload = $this->mapper->map($invoice);

            $response = $invoice->getInvoiceHeader()?->getTotalCancelDeliveryOrders() === true
                ? $this->client->cancelCateringDocuments($payload)
                : $this->client->storeInvoice($payload);

            $duplicateUid = $this->responses->duplicateUid($response);

            return $duplicateUid === null
                ? $this->responses->forStore($response)
                : $this->recoverDuplicate($duplicateUid, $response);
        } catch (IssueTimeMissingException $e) {
            return $this->responses->forMissingIssueTime($e);
        } catch (ProviderException $e) {
            return $this->responses->forTransportFailure($e);
        }
    }

    /**
     * The provider already holds this uid (typically a retry after a lost response):
     * answer with the stored record instead of a rejection.
     *
     * @throws UnauthorizedException
     */
    private function recoverDuplicate(string $uid, ProviderResponse $rejection): Response
    {
        try {
            $ulid = $this->client->findInvoices(['uid' => $uid])->firstId();

            return $ulid === null
                ? $this->responses->forStore($rejection)
                : $this->responses->forStoredInvoice($this->client->showInvoice($ulid), $rejection);
        } catch (ProviderException) {
            return $this->responses->forStore($rejection);
        }
    }

    /**
     * @throws UnauthorizedException
     */
    private function sendPayments(PaymentMethodsDoc $payments): string
    {
        return ModelWriter::write($this->batch->collect($payments, fn (PaymentMethod $payment): Response => $this->sendPayment($payment)));
    }

    /**
     * @throws UnauthorizedException
     */
    private function sendPayment(PaymentMethod $payment): Response
    {
        $mark = (string) $payment->getInvoiceMark();

        if ($mark === '') {
            return $this->responses->forMarkNotFound('An invoice mark is required to send payment methods.');
        }

        try {
            // myDATA leaves entityVatNumber empty when the ERP transmits its own documents,
            // and the provider needs it: ask it who the token belongs to.
            $vatNumber = $payment->getEntityVatNumber() ?: $this->company->vatNumber($this->client);

            return $this->responses->forPayments($this->client->storePayments($mark, $this->payments->map($payment, $vatNumber)), $mark);
        } catch (ProviderException $e) {
            return $this->responses->forTransportFailure($e);
        }
    }

    /**
     * @throws UnauthorizedException
     */
    private function cancelInvoice(string $mark): string
    {
        return ModelWriter::write((new ResponseDoc())->add($this->cancel($mark)));
    }

    /**
     * @throws UnauthorizedException
     */
    private function cancel(string $mark): Response
    {
        if ($mark === '') {
            return $this->responses->forMarkNotFound('A mark is required to cancel an invoice.');
        }

        try {
            return $this->responses->forCancel($this->client->cancelInvoice($mark), $mark);
        } catch (ProviderException $e) {
            return $this->responses->forTransportFailure($e);
        }
    }
}
