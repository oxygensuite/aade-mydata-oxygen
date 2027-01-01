<?php

namespace OxygenSuite\AadeMyData\Api;

use Firebed\AadeMyData\Exceptions\MyDataAuthenticationException;

/**
 * @internal
 */
trait CallsProvider
{
    /**
     * A rejected token surfaces as the exception an ERP already catches around SendInvoices,
     * with the provider's reason: the package's default message points at the myDATA user id
     * and subscription key, which this route does not use.
     *
     * @throws MyDataAuthenticationException|ProviderException
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     */
    private function call(callable $call): mixed
    {
        try {
            return $call();
        } catch (UnauthorizedException $e) {
            throw new MyDataAuthenticationException(401, $e, $e->getMessage());
        }
    }
}
