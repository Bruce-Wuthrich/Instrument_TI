<?php

declare(strict_types=1);

namespace App\Service\Checkout;

use Symfony\Component\Translation\TranslatableMessage;

/** La transition `checkout` est bloquée par une garde du workflow ; le panier reste intact. */
final class OrderBlockedException extends \RuntimeException
{
    /** @param list<TranslatableMessage> $messages motifs du blocage, destinés au client (à traduire à l'affichage) */
    public function __construct(public readonly array $messages)
    {
        parent::__construct(implode(' ', array_map(static fn (TranslatableMessage $m): string => $m->getMessage(), $messages)));
    }
}
