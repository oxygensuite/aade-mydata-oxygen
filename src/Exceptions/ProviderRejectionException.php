<?php

namespace OxygenSuite\AadeMyData\Exceptions;

use OxygenSuite\AadeMyData\Api\ProviderResponse;
use RuntimeException;

/**
 * The provider answered and refused, or answered with something unreadable.
 *
 * Deliberately not a ProviderException: that one means "could not reach the provider, try
 * again", while this one means "the provider decided". getCode() is the HTTP status.
 */
class ProviderRejectionException extends RuntimeException
{
    /**
     * @param array<array-key, list<string>> $errors Field name (or relayed myDATA code) => messages, in Greek.
     */
    final private function __construct(string $message, int $status, public readonly array $errors)
    {
        parent::__construct($message, $status);
    }

    /**
     * A 4xx/5xx answer.
     */
    public static function rejected(ProviderResponse $response): static
    {
        return new static($response->message() ?? $response->excerpt(), $response->status, $response->errors());
    }

    /**
     * The response itself, unless the provider refused.
     */
    public static function unlessSuccessful(ProviderResponse $response): ProviderResponse
    {
        return $response->isSuccessful() ? $response : throw static::rejected($response);
    }

    /**
     * A success the bridge cannot read: not JSON, or a record missing the fields it is made
     * of. Worded like the gateway's 9002 so support recognises it.
     */
    public static function unreadable(ProviderResponse $response, ?string $hint = null): static
    {
        $message = 'The provider returned an unreadable response: '.$response->excerpt();

        return new static($hint === null ? $message : $message.' '.$hint, $response->status, []);
    }
}
