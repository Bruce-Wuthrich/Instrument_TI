<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

use App\Entity\Order;
use App\Payment\PaymentFailureReason;
use App\Payment\PaymentUnavailableException;
use App\Routing\PublicUrlGenerator;
use App\Service\Order\OrderPaymentDeadline;
use Symfony\Component\Clock\ClockInterface;

/**
 * Construit les paramètres d'une session Checkout à partir d'une commande (ADR 0010, §10, D9, D12, D13).
 * Aucun appel réseau : le résultat est testable seul.
 */
final class StripeCheckoutSessionFactory
{
    /** Plafond d'un paiement Stripe en EUR (centimes). */
    public const int MAX_AMOUNT_IN_CENTS = 99_999_999;

    /** La session expire 15 minutes avant l'échéance de la commande : marge pour la livraison du webhook. */
    public const int DEADLINE_MARGIN_SECONDS = 900;

    /** 30 minutes exigées par Stripe + 1 minute de marge (écart d'horloge, latence). */
    public const int MIN_SESSION_LIFETIME_SECONDS = 1860;

    public const int MAX_SESSION_LIFETIME_SECONDS = 86400;

    public function __construct(
        private readonly ClockInterface $clock,
        private readonly OrderPaymentDeadline $deadline,
        private readonly PublicUrlGenerator $urls,
        private readonly StripeInstance $instance,
    ) {
    }

    /**
     * @param string $routeLocale langue des URL de retour (celle de la requête)
     *
     * @throws PaymentUnavailableException total trop élevé pour Stripe, ou échéance trop proche
     * @throws \LogicException             somme des lignes différente du total (invariant cassé)
     */
    public function create(Order $order, string $routeLocale): CheckoutSessionRequest
    {
        $lines = [];
        $sum = 0;
        foreach ($order->getItems() as $item) {
            $lines[] = new CheckoutLineItem($item->getProductName(), $item->getUnitPriceInCents(), $item->getQuantity());
            $sum += $item->getUnitPriceInCents() * $item->getQuantity();
        }

        if ($sum !== $order->getTotalInCents()) {
            throw new \LogicException(sprintf('Commande %s : la somme des lignes (%d) diffère du total (%d).', $order->getId()->toRfc4122(), $sum, $order->getTotalInCents()));
        }

        if ($order->getTotalInCents() > self::MAX_AMOUNT_IN_CENTS) {
            throw new PaymentUnavailableException(PaymentFailureReason::AmountTooHigh);
        }

        $now = $this->clock->now()->getTimestamp();
        $expiresAt = min(
            $this->deadline->expiresAt($order)->getTimestamp() - self::DEADLINE_MARGIN_SECONDS,
            $now + self::MAX_SESSION_LIFETIME_SECONDS,
        );
        if ($expiresAt < $now + self::MIN_SESSION_LIFETIME_SECONDS) {
            throw new PaymentUnavailableException(PaymentFailureReason::TooLate);
        }

        $id = $order->getId()->toRfc4122();
        $route = ['id' => $id, '_locale' => $routeLocale];

        return new CheckoutSessionRequest(
            orderId: $id,
            customerEmail: $order->getCustomer()->getEmail(),
            locale: $order->getLocale(),
            currency: strtolower($order->getCurrency()),
            lines: $lines,
            expiresAt: $expiresAt,
            successUrl: $this->urls->absolute('app_order_show', $route + ['payment' => 'return']),
            cancelUrl: $this->urls->absolute('app_order_show', $route + ['payment' => 'cancelled']),
            instance: $this->instance->id(),
        );
    }
}
