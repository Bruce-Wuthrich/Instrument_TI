<?php

declare(strict_types=1);

namespace App\Service\Payment;

use Symfony\Component\Translation\TranslatableMessage;

/** Pré-contrôle de la garde `pay` : paiement inutile (stock, produit retiré, échéance). Aucune session de paiement créée. */
final class PaymentBlockedException extends \RuntimeException
{
    /** @param list<TranslatableMessage> $messages */
    public function __construct(public readonly array $messages)
    {
        parent::__construct('Paiement bloqué par la garde « pay ».');
    }
}
