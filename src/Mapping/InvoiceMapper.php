<?php

namespace OxygenSuite\AadeMyData\Mapping;

use Firebed\AadeMyData\Models\Invoice;
use Firebed\AadeMyData\Models\InvoiceDetails;
use Firebed\AadeMyData\Models\InvoiceHeader;
use Firebed\AadeMyData\Models\PaymentMethodDetail;
use OxygenSuite\AadeMyData\Exceptions\IssueTimeMissingException;

/**
 * Turns a package Invoice into the JSON payload of the provider's POST /invoices.
 */
final class InvoiceMapper
{
    private HeaderMapper $headers;
    private PartyMapper $parties;
    private LineMapper $lines;
    private PaymentMethodMapper $payments;
    private SummaryMapper $summary;

    public function __construct()
    {
        $classifications = new ClassificationMapper();

        $this->parties = new PartyMapper();
        $this->headers = new HeaderMapper($this->parties);
        $this->lines = new LineMapper($classifications);
        $this->payments = new PaymentMethodMapper();
        $this->summary = new SummaryMapper($classifications);
    }

    /**
     * @throws IssueTimeMissingException
     * @return array<array-key, mixed>
     */
    public function map(Invoice $invoice): array
    {
        // The provider wants the detailed rows and squashes them itself; a clone keeps the ERP's object as handed over.
        if ($invoice->isSquashed()) {
            $invoice = (clone $invoice)->unSquashInvoiceRows();
        }

        $header = $invoice->getInvoiceHeader() ?? new InvoiceHeader();

        $lines = $invoice->getInvoiceDetails() ?? [];
        usort($lines, fn (InvoiceDetails $a, InvoiceDetails $b) => ($a->getLineNumber() ?? 0) <=> ($b->getLineNumber() ?? 0));

        return Values::compact([
            'issuer' => $this->parties->issuer($invoice->getIssuer()),
            'counterpart' => $this->parties->counterpart($invoice->getCounterpart()),
            'header' => $this->headers->header($header),
            // By myDATA mark, as the ERP stated them: the provider links its own marks and
            // forwards the rest to myDATA, so nothing is looked up here.
            'correlated_documents' => $header->getCorrelatedInvoices(),
            'connected_documents' => $header->getMultipleConnectedMarks(),
            'correlated_entities' => $this->headers->correlatedEntities($header->getOtherCorrelatedEntities()),
            'shipping_details' => $this->headers->shippingDetails($header->getOtherDeliveryNoteHeader()),
            'packages' => $this->headers->packages($invoice->getPackingsDeclarations()),
            'payment_methods' => array_map(fn (PaymentMethodDetail $method) => $this->payments->map($method), $invoice->getPaymentMethods()?->all() ?? []),
            'lines' => array_map(fn (InvoiceDetails $line) => $this->lines->map($line), $lines),
            'taxes' => $this->summary->taxes($invoice->getTaxesTotals()),
            'summary' => $this->summary->summary($invoice->getInvoiceSummary()),
            'transmission_failure' => Values::scalar($invoice->get('transmissionFailure')),
            // Not part of myDATA; the package keeps them on the model for the provider.
            'extra_fields' => $invoice->getExtraFields(),
        ]);
    }
}
