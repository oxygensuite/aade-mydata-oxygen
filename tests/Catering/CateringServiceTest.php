<?php

namespace Tests\Catering;

use Firebed\AadeMyData\Exceptions\MyDataAuthenticationException;
use GuzzleHttp\Psr7\Response;
use OxygenSuite\AadeMyData\Catering\CateringService;
use OxygenSuite\AadeMyData\Exceptions\ProviderRejectionException;
use Tests\TestCase;

class CateringServiceTest extends TestCase
{
    private const ORDER = '{"id":"01mb8mazb0bg1266s4r54pwgge","uid":"0E35","mark":"400001978903281","series":"EP","number":"7","table_number":"T-7",'
        .'"issued_at":"2027-01-01T12:42:03.000000Z","invoice_type":"8.6","total_net_amount":10,"total_vat_amount":2.4,"total_gross_amount":12.4,'
        .'"seconds_until_expiration":86397,"expires_after":"1 day"}';

    public function test_pending_lists_the_open_orders_of_a_table(): void
    {
        [$order] = $this->service([new Response(200, [], '{"data":['.self::ORDER.'],"totals":{}}')])->pending('T-7');

        $this->assertSame('/v2/catering-documents?status=pending&table_number=T-7', $this->history[0]['request']->getRequestTarget());
        $this->assertSame('01mb8mazb0bg1266s4r54pwgge', $order->id);
        $this->assertSame('400001978903281', $order->mark);
        $this->assertSame('T-7', $order->tableNumber);
        $this->assertSame('2027-01-01T12:42:03+00:00', $order->issuedAt->format('c'));
        $this->assertSame([10.0, 2.4, 12.4], [$order->netAmount, $order->vatAmount, $order->grossAmount]);
        $this->assertSame(86397, $order->secondsUntilExpiration);
        $this->assertFalse($order->isExpired());
    }

    public function test_a_falsy_table_never_answers_with_the_orders_of_every_table(): void
    {
        $body = '{"data":['.self::ORDER.','.str_replace('"T-7"', '"0"', self::ORDER).']}';

        $orders = $this->service([new Response(200, [], $body)])->pending('0');
        $this->assertSame(['0'], array_column($orders, 'tableNumber'));

        $this->assertSame([], $this->service([new Response(200, [], $body)])->expired(''));
        $this->assertSame([], $this->service([new Response(200, [], $body)])->pending(' '));
        $this->assertCount(2, $this->service([new Response(200, [], $body)])->pending());
    }

    public function test_a_table_too_long_for_the_provider_filter_is_picked_from_every_table(): void
    {
        $table = 'Βεράντα θάλασσα τραπέζι 12';
        $body = '{"data":['.self::ORDER.','.str_replace('"T-7"', '"'.$table.'"', self::ORDER).']}';

        $orders = $this->service([new Response(200, [], $body)])->pending($table);

        $this->assertSame([$table], array_column($orders, 'tableNumber'));
        $this->assertSame('status=pending', $this->history[0]['request']->getUri()->getQuery());
    }

    public function test_an_expired_order_has_no_seconds_left(): void
    {
        $expired = str_replace('"seconds_until_expiration":86397,', '', self::ORDER);
        [$order] = $this->service([new Response(200, [], '{"data":['.$expired.']}')])->expired();

        $this->assertSame('status=expired', $this->history[0]['request']->getUri()->getQuery());
        $this->assertTrue($order->isExpired());
    }

    public function test_totals_sums_the_given_orders(): void
    {
        $totals = $this->service([new Response(200, [], '{"total_net_amount":20,"total_vat_amount":4.8,"total_gross_amount":24.8}')])->totals(['01A', '01B']);

        $this->assertSame('/v2/catering-documents/totals?ids%5B0%5D=01A&ids%5B1%5D=01B', $this->history[0]['request']->getRequestTarget());
        $this->assertSame([20.0, 4.8, 24.8], [$totals->netAmount, $totals->vatAmount, $totals->grossAmount]);
    }

    public function test_totals_of_many_orders_are_asked_for_in_parts(): void
    {
        $ids = array_map(static fn (int $i): string => sprintf('01%024d', $i), range(1, 101));
        $totals = $this->service([
            new Response(200, [], '{"total_net_amount":0.1,"total_vat_amount":4.8,"total_gross_amount":24.8}'),
            new Response(200, [], '{"total_net_amount":0.2,"total_vat_amount":2.4,"total_gross_amount":12.4}'),
        ])->totals([...$ids, $ids[0]]);

        $this->assertSame([0.3, 7.2, 37.2], [$totals->netAmount, $totals->vatAmount, $totals->grossAmount]);
        $this->assertCount(2, $this->history);
        $this->assertSame('ids%5B0%5D='.$ids[100], $this->history[1]['request']->getUri()->getQuery());
    }

    public function test_totals_are_rounded_to_cents(): void
    {
        $totals = $this->service([new Response(200, [], '{"total_net_amount":0.30000000000000004,"total_vat_amount":0.07200000000000001,"total_gross_amount":24.799999999999997}')])->totals(['01A']);

        $this->assertSame([0.3, 0.07, 24.8], [$totals->netAmount, $totals->vatAmount, $totals->grossAmount]);
    }

    public function test_a_rejection_carries_the_status_and_the_field_errors(): void
    {
        try {
            $this->service([new Response(422, [], '{"message":"Invalid.","errors":{"ids":["The selected ids is invalid."]}}')])->totals(['nope']);
            $this->fail('expected a ProviderRejectionException');
        } catch (ProviderRejectionException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertSame(['ids' => ['The selected ids is invalid.']], $e->errors);
        }
    }

    public function test_an_unreadable_answer_is_never_an_empty_list(): void
    {
        foreach (['<html>', '{}', '{"data":[{"id":"01A"}]}'] as $body) {
            try {
                $this->service([new Response(200, [], $body)])->pending();
                $this->fail("expected a ProviderRejectionException for $body");
            } catch (ProviderRejectionException $e) {
                $this->assertStringContainsString('unreadable response', $e->getMessage());
            }
        }

        $this->assertSame([], $this->service([new Response(200, [], '{"data":[]}')])->pending());
    }

    public function test_a_rejected_token_relays_the_reason_of_the_provider(): void
    {
        $this->expectException(MyDataAuthenticationException::class);
        $this->expectExceptionMessage('Token expired.');

        $this->service([new Response(401, [], '{"message":"Token expired."}')])->pending();
    }

    private function service(array $responses): CateringService
    {
        return new CateringService($this->providerClient($responses));
    }
}
