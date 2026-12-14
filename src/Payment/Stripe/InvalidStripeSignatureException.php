<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

/** Signature de webhook absente, fausse ou trop ancienne. Le message ne contient ni corps ni en-tête. */
final class InvalidStripeSignatureException extends \RuntimeException
{
}
