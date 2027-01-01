<?php

namespace OxygenSuite\AadeMyData\Signatures;

use OxygenSuite\AadeMyData\Exceptions\ProviderRejectionException;

/**
 * The provider answered and refused to issue, read or cancel a signature.
 *
 * Creating a signature must never be retried blindly: POST /signatures has no idempotency,
 * so a retry mints a second signature. A wrong or missing issuer VAT number is a 403 with no
 * field information, because the provider authorises before it validates.
 */
final class SignatureException extends ProviderRejectionException {}
