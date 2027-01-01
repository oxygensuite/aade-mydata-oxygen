<?php

namespace OxygenSuite\AadeMyData\Api;

use GuzzleHttp\Exception\GuzzleException;
use RuntimeException;

/**
 * The provider could not be reached or refused the request at the HTTP level.
 */
class ProviderException extends RuntimeException
{
    public const CONNECTION_FAILED = 0;
    public const TIMED_OUT = 28;

    /** Guzzle 8 only, so named by string: under Guzzle 7 a ::class reference is an unknown class to PHPStan. */
    private const TIMEOUT_EXCEPTIONS = [
        'GuzzleHttp\Exception\ConnectTimeoutException',
        'GuzzleHttp\Exception\NetworkTimeoutException',
        'GuzzleHttp\Exception\ResponseTimeoutException',
    ];

    public static function fromGuzzle(GuzzleException $exception): self
    {
        $code = self::isTimeout($exception) ? self::TIMED_OUT : self::CONNECTION_FAILED;

        return new self($exception->getMessage(), $code, $exception);
    }

    /**
     * Guzzle 8 has an exception for each phase a timeout can hit. Guzzle 7 has none of them
     * and leaves the cURL errno in the handler context, which Guzzle 8 dropped.
     */
    private static function isTimeout(GuzzleException $exception): bool
    {
        foreach (self::TIMEOUT_EXCEPTIONS as $timeout) {
            if (is_a($exception, $timeout)) {
                return true;
            }
        }

        $context = method_exists($exception, 'getHandlerContext') ? $exception->getHandlerContext() : null;

        return is_array($context) && ($context['errno'] ?? null) === self::TIMED_OUT;
    }
}
