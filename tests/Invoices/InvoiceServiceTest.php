<?php

namespace Tests\Invoices;

use Firebed\AadeMyData\Enums\PaymentType;
use Firebed\AadeMyData\Exceptions\MyDataAuthenticationException;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use OxygenSuite\AadeMyData\Exceptions\ProviderRejectionException;
use OxygenSuite\AadeMyData\Invoices\InvoiceService;
use Tests\Fixtures\Invoices;
use Tests\TestCase;

class InvoiceServiceTest extends TestCase
{
    public function test_validate_posts_what_send_invoices_would_and_succeeds_without_a_mark(): void
    {
        $response = $this->service([new Response(200, [], '{}')])->validate(Invoices::b2b());

        $this->assertSame('POST', $this->history[0]['request']->getMethod());
        $this->assertSame('/v2/invoices/validate', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame('A', $this->requestJson(0)['header']['series']);
        $this->assertTrue($response->isSuccessful());
        $this->assertNull($response->getInvoiceMark());
    }

    public function test_validate_reports_problems_like_send_invoices_does(): void
    {
        $service = $this->service([
            new Response(422, [], '{"message":"Invalid.","errors":{"header.series":["Required."]}}'),
            $this->timeout(),
        ]);

        $rejected = $service->validate(Invoices::b2b());
        $this->assertSame('ValidationError', $rejected->getStatusCode());
        $this->assertSame('header.series: Required.', $rejected->getErrors()[0]->getMessage());

        $unreachable = $service->validate(Invoices::b2b());
        $this->assertSame('TechnicalError', $unreachable->getStatusCode());
        $this->assertSame('28', $unreachable->getErrors()[0]->getCode());

        $untimed = Invoices::b2b();
        $untimed->getInvoiceHeader()->set('issueTime', null);
        $this->assertSame('9003', $service->validate($untimed)->getErrors()[0]->getCode());
    }

    public function test_validate_does_not_pass_an_invoice_on_an_unreadable_answer(): void
    {
        $response = $this->service([new Response(200, [], '<html>Maintenance</html>')])->validate(Invoices::b2b());

        $this->assertSame('TechnicalError', $response->getStatusCode());
        $this->assertSame('9002', $response->getErrors()[0]->getCode());
    }

    public function test_validate_refuses_a_total_cancellation_of_delivery_orders(): void
    {
        $invoice = Invoices::b2b();
        $invoice->getInvoiceHeader()->setTotalCancelDeliveryOrders(true);

        $this->expectException(InvalidArgumentException::class);
        $this->service([])->validate($invoice);
    }

    public function test_validate_throws_on_a_rejected_token(): void
    {
        $this->expectException(MyDataAuthenticationException::class);
        $this->service([new Response(401, [], '{"message":"Unauthenticated."}')])->validate(Invoices::b2b());
    }

    public function test_payments_lists_what_is_recorded_against_the_mark(): void
    {
        $payments = $this->service([new Response(200, [], '{"data":['
            .'{"type":7,"amount":12.4,"tip_amount":1,"info":"card","transaction_id":"abc","signature":null,"mark":400002,"extra_fields":null,"created_at":"2027-01-01T12:42:04.000000Z"},'
            .'{"type":3,"amount":5,"tip_amount":null,"info":null,"transaction_id":null,"mark":null,"created_at":"2027-01-01T12:42:04.000000Z"}]}')])->payments('400001');

        $this->assertSame('/v2/invoices/400001/payments', $this->history[0]['request']->getUri()->getPath());
        $this->assertSame(PaymentType::from(7), $payments[0]->type);
        $this->assertSame([12.4, 1.0, 'card', 'abc', '400002'], [$payments[0]->amount, $payments[0]->tipAmount, $payments[0]->info, $payments[0]->transactionId, $payments[0]->mark]);
        $this->assertSame(PaymentType::CASH, $payments[1]->type);
        $this->assertNull($payments[1]->mark);
    }

    public function test_xml_returns_the_document_as_is(): void
    {
        $service = $this->service([new Response(200, ['Content-Type' => 'application/xml'], '<InvoicesDoc/>'), new Response(404, [], '{"message":"Not found."}')]);

        $this->assertSame('<InvoicesDoc/>', $service->xml('400001'));
        $this->assertSame('/v2/invoices/400001/mydata', $this->history[0]['request']->getUri()->getPath());

        $this->expectException(ProviderRejectionException::class);
        $this->expectExceptionCode(404);
        $service->xml('400009');
    }

    public function test_xml_does_not_pass_off_another_page_as_the_document(): void
    {
        foreach (['<html>Maintenance</html>', ''] as $body) {
            try {
                $this->service([new Response(200, [], $body)])->xml('400001');
                $this->fail('expected a ProviderRejectionException');
            } catch (ProviderRejectionException $e) {
                $this->assertStringContainsString('unreadable response', $e->getMessage());
            }
        }
    }

    private function service(array $responses): InvoiceService
    {
        return $this->registerGateway($responses)->invoices();
    }
}
