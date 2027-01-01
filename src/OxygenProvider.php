<?php

namespace OxygenSuite\AadeMyData;

use Firebed\AadeMyData\Exceptions\MyDataAuthenticationException;
use Firebed\AadeMyData\Http\Connection;
use Firebed\AadeMyData\Http\Environment;
use Firebed\AadeMyData\Http\MyDataRequest;
use InvalidArgumentException;
use LogicException;
use OxygenSuite\AadeMyData\Api\ProviderClient;
use OxygenSuite\AadeMyData\Api\ProviderException;
use OxygenSuite\AadeMyData\Catering\CateringService;
use OxygenSuite\AadeMyData\Exceptions\ProviderRejectionException;
use OxygenSuite\AadeMyData\Invoices\InvoiceService;
use OxygenSuite\AadeMyData\Signatures\SignatureService;

/**
 * Bootstrap for integrators:
 *
 *     OxygenProvider::register(token: 'company-api-token');
 *
 * From then on SendInvoices and CancelInvoice go through the Oxygen provider while
 * every other package request keeps talking to AADE.
 */
final class OxygenProvider
{
    private static ?string $env = null;

    /**
     * @param string $token The company's provider API token (Bearer).
     * @param string|null $env 'prod' or 'dev'; when null, each request follows the environment of its own connection.
     *
     * @throws InvalidArgumentException when $env is neither 'prod' nor 'dev'
     */
    public static function register(string $token, ?string $env = null): void
    {
        // Anything unrecognised used to mean the sandbox, so a typo ('production', 'live')
        // transmitted real invoices to it and answered Success with a sandbox mark.
        if ($env !== null && ! in_array(strtolower($env), ['prod', 'dev'], true)) {
            throw new InvalidArgumentException(sprintf("Unknown provider environment '%s': use 'prod' or 'dev', or omit it to follow the connection.", $env));
        }

        self::$env = $env;

        // The base URL is resolved per request so register() may run before MyDataRequest::init().
        // $env is captured: registering again must not move a gateway a connection still holds.
        $client = ProviderClient::create($token, static fn (Connection $connection): string => self::resolveUrl($env, $connection));

        MyDataRequest::setGateway(new OxygenGateway($client));
    }

    public static function unregister(): void
    {
        MyDataRequest::setGateway(null);
    }

    /**
     * POS signatures: a card payment transmitted through the provider must carry a
     * signature only the provider can issue.
     *
     * Read off the registered gateway rather than kept here, so unregistering — or a
     * per-request gateway — can never leave a stale connection behind.
     *
     * @throws LogicException when the provider has not been registered
     */
    public static function signatures(): SignatureService
    {
        return self::gateway()->signatures();
    }

    /**
     * Validating an invoice without issuing it, and reading the payments and the myDATA XML
     * of an issued one.
     *
     * @throws LogicException when the provider has not been registered
     */
    public static function invoices(): InvoiceService
    {
        return self::gateway()->invoices();
    }

    /**
     * The 8.6 delivery orders that are still open.
     *
     * @throws LogicException when the provider has not been registered
     */
    public static function catering(): CateringService
    {
        return self::gateway()->catering();
    }

    /**
     * Whether the provider can be reached. It does not check the token; echo() does.
     *
     * @throws LogicException when the provider has not been registered
     */
    public static function ping(): bool
    {
        return self::gateway()->ping();
    }

    /**
     * Posts $payload and returns the request as the provider received it: version, method,
     * headers and body. The headers include the API token, so keep them out of logs.
     *
     * @throws LogicException when the provider has not been registered
     * @throws ProviderRejectionException|ProviderException|MyDataAuthenticationException
     *
     * @param array<array-key, mixed> $payload
     *
     * @return array<array-key, mixed>
     */
    public static function echo(array $payload = []): array
    {
        return self::gateway()->echo($payload);
    }

    public static function isRegistered(): bool
    {
        return MyDataRequest::gateway() instanceof OxygenGateway;
    }

    public static function baseUrl(): string
    {
        return self::resolveUrl(self::$env, MyDataRequest::defaultConnection());
    }

    private static function gateway(): OxygenGateway
    {
        $gateway = MyDataRequest::gateway();

        return $gateway instanceof OxygenGateway
            ? $gateway
            : throw new LogicException('OxygenProvider::register() must run first.');
    }

    private static function resolveUrl(?string $env, Connection $connection): string
    {
        $environment = $env !== null ? Environment::parse($env) : $connection->environment();

        return $environment->isProduction() ? Endpoints::PRODUCTION : Endpoints::SANDBOX;
    }
}
