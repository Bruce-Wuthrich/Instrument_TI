<?php

declare(strict_types=1);

namespace App\Service\Admin;

/** Transition de commande refusée depuis le back-office (non autorisée ou impossible dans l'état actuel). */
final class OrderTransitionException extends \RuntimeException
{
}
