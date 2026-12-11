<?php

declare(strict_types=1);

namespace App\Service\Order;

use Symfony\Component\Uid\Uuid;

/** Bilan d'un passage d'annulation des commandes expirées. */
final readonly class ExpiredOrdersReport
{
    /**
     * @param list<Uuid>  $cancelledIds commandes annulées par ce passage
     * @param int         $skipped      commandes ignorées après revérification sous verrou (payée, annulée, délai non passé…)
     * @param bool        $limitReached le lot était plein : le reste sera traité au prochain passage
     * @param string|null $error        erreur technique ayant interrompu le lot (aucune donnée personnelle)
     */
    public function __construct(
        public array $cancelledIds = [],
        public int $skipped = 0,
        public bool $limitReached = false,
        public ?string $error = null,
    ) {
    }

    public function hasFailed(): bool
    {
        return null !== $this->error;
    }
}
