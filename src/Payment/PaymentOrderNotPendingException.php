<?php

declare(strict_types=1);

namespace App\Payment;

/** La commande n'est plus en attente de paiement (payée ou annulée pendant la création de la tentative de paiement). */
final class PaymentOrderNotPendingException extends \RuntimeException
{
    public function __construct(?\Throwable $previous = null)
    {
        parent::__construct('La commande n\'est plus en attente de paiement.', 0, $previous);
    }
}
