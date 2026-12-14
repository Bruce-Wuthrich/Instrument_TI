<?php

declare(strict_types=1);

namespace App\Service\Order;

use App\Entity\Order;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Règle unique d'expiration d'une commande en attente de paiement (ADR 0007).
 *
 * Référence de temps : `createdAt` (instant d'entrée en `pending_payment`, immuable). Les comparaisons se font
 * en PHP avec l'horloge injectée, jamais avec `NOW()` en SQL. Borne incluse : à l'échéance exacte, la commande est expirée.
 */
final class OrderPaymentDeadline
{
    /** Bornes inclusives du délai : 5 minutes à 7 jours. */
    public const MIN_TTL_IN_SECONDS = 300;
    public const MAX_TTL_IN_SECONDS = 604800;

    /** Délai en secondes : un nombre fixe, donc exactement cohérent entre `expiresAt()`, `isPassed()` et `cutoff()`. */
    private readonly int $ttlInSeconds;

    public function __construct(
        private readonly ClockInterface $clock,
        #[Autowire('%app.order_payment_ttl%')]
        string $ttl,
    ) {
        $this->ttlInSeconds = self::toSeconds($ttl);
    }

    /** Délai de paiement en secondes (nombre fixe, entre 300 et 604 800). */
    public function ttlInSeconds(): int
    {
        return $this->ttlInSeconds;
    }

    public function expiresAt(Order $order): \DateTimeImmutable
    {
        return $order->getCreatedAt()->setTimestamp($order->getCreatedAt()->getTimestamp() + $this->ttlInSeconds);
    }

    public function isPassed(Order $order): bool
    {
        return $this->clock->now() >= $this->expiresAt($order);
    }

    /** Une commande est expirée si `createdAt <= cutoff()` (même borne que `isPassed()`). */
    public function cutoff(): \DateTimeImmutable
    {
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return $now->setTimestamp($now->getTimestamp() - $this->ttlInSeconds);
    }

    /**
     * Durée exprimée exactement pour l'affichage : en heures si c'est un nombre entier d'heures, sinon en minutes
     * (le délai est toujours un nombre entier de minutes).
     *
     * @return array{unit: 'hours'|'minutes', count: int}
     */
    public function displayDuration(): array
    {
        $minutes = intdiv($this->ttlInSeconds, 60);

        return 0 === $minutes % 60
            ? ['unit' => 'hours', 'count' => intdiv($minutes, 60)]
            : ['unit' => 'minutes', 'count' => $minutes];
    }

    private static function toSeconds(string $ttl): int
    {
        try {
            $interval = new \DateInterval($ttl);
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(sprintf('ORDER_PAYMENT_TTL invalide : « %s » n\'est pas une durée ISO 8601 (exemple : PT24H). Bornes : PT5M à P7D.', $ttl), 0, $e);
        }

        if (0 !== $interval->y || 0 !== $interval->m || 0.0 !== $interval->f || 1 === $interval->invert) {
            throw new \InvalidArgumentException(sprintf('ORDER_PAYMENT_TTL invalide : « %s » ne doit contenir ni année, ni mois, ni fraction de seconde (jours, heures, minutes, secondes seulement ; exemple : PT24H).', $ttl));
        }

        $seconds = $interval->d * 86400 + $interval->h * 3600 + $interval->i * 60 + $interval->s;

        if ($seconds < self::MIN_TTL_IN_SECONDS || $seconds > self::MAX_TTL_IN_SECONDS) {
            throw new \InvalidArgumentException(sprintf('ORDER_PAYMENT_TTL invalide : « %s » est hors bornes ; la durée doit être comprise entre PT5M (5 minutes) et P7D (7 jours) inclus.', $ttl));
        }

        if (0 !== $seconds % 60) {
            throw new \InvalidArgumentException(sprintf('ORDER_PAYMENT_TTL invalide : « %s » doit être un nombre entier de minutes.', $ttl));
        }

        return $seconds;
    }
}
