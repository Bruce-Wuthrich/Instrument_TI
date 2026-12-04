<?php

declare(strict_types=1);

namespace App\Service\Checkout;

/** La transition `checkout` est bloquée par une garde du workflow ; le panier reste intact. */
final class OrderBlockedException extends \RuntimeException
{
    /** @param list<string> $messages motifs du blocage, destinés au client */
    public function __construct(public readonly array $messages)
    {
        parent::__construct(implode(' ', $messages));
    }
}
