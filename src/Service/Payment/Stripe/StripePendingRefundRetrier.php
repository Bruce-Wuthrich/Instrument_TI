<?php

declare(strict_types=1);

namespace App\Service\Payment\Stripe;

use App\Repository\StripeProcessedEventRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;

/**
 * Reprise planifiée des remboursements automatiques restés `refund_pending` (ADR 0010, révision 1, P2) : le message
 * Messenger a épuisé ses réessais (panne prolongée de Stripe, clé absente…) ou a été perdu.
 *
 * Chaque événement est réservé par une mise à jour conditionnelle atomique (`updatedAt`), puis `StripeAutomaticRefunder`
 * est relancé : la clé d'idempotence `refund-{payment_intent}` garantit qu'un paiement n'est jamais remboursé deux fois.
 * Les journaux ne portent que des identifiants (UUID, ids Stripe).
 */
class StripePendingRefundRetrier
{
    /** Ancienneté minimale (en secondes) d'un événement `refund_pending` avant reprise : laisse sa chance au message initial. */
    public const int MIN_AGE_SECONDS = 1800;

    public const int DEFAULT_LIMIT = 50;

    public function __construct(
        private readonly StripeProcessedEventRepository $events,
        private readonly StripeAutomaticRefunder $refunder,
        private readonly EntityManagerInterface $entityManager,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{retried: int, skipped: int, failed: int}
     */
    public function retry(int $limit = self::DEFAULT_LIMIT): array
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $before = $now->modify('-'.self::MIN_AGE_SECONDS.' seconds');

        $retried = $skipped = $failed = 0;
        foreach ($this->events->findPendingRefundsBefore($before, $limit) as $event) {
            // Réservation atomique : un autre passage (ou le message initial) peut déjà s'en occuper.
            if (!$this->events->claimPendingRefund($event, $before, $now)) {
                ++$skipped;
                continue;
            }
            $this->entityManager->refresh($event);

            $order = $event->getOrder();
            if (null === $order) {
                // Ne devrait pas arriver (aucun remboursement automatique sans commande de confiance).
                $this->logger->critical('Remboursement Stripe en attente sans commande : traitement manuel nécessaire.', ['event' => $event->getEventId(), 'payment_intent' => $event->getPaymentIntentId()]);
                ++$failed;
                continue;
            }

            try {
                // Montant inconnu ici (non stocké) : l'email de remboursement s'en passe.
                $this->refunder->refund($event, $order->getId()->toRfc4122(), null);
                ++$retried;
            } catch (\Throwable $e) {
                // Panne transitoire (réessayée au prochain passage) ou refus définitif (`refund_failed`, déjà journalisé).
                $this->logger->warning('Reprise du remboursement Stripe en attente : échec.', ['event' => $event->getEventId(), 'class' => $e::class]);
                ++$failed;
            }
        }

        return ['retried' => $retried, 'skipped' => $skipped, 'failed' => $failed];
    }
}
