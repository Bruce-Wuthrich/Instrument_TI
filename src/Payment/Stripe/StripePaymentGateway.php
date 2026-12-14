<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\I18n\Locales;
use App\Payment\PaymentFailureReason;
use App\Payment\PaymentGatewayInterface;
use App\Payment\PaymentOrderNotPendingException;
use App\Payment\PaymentProvider;
use App\Payment\PaymentRefund;
use App\Payment\PaymentRefundException;
use App\Payment\PaymentUnavailableException;
use App\Service\Order\OrderPaymentDeadline;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Passerelle Stripe Checkout hébergée, mode test (ADR 0010). Elle ne confirme jamais un paiement :
 * la confirmation vient exclusivement du webhook signé.
 *
 * Aucun appel réseau n'a lieu dans une transaction ni sous le verrou de la commande (STRIPE-TXN-NETWORK-002).
 * Journaux : identifiants Stripe, UUID de commande et code d'erreur seulement (jamais d'exception du SDK ni d'email).
 */
#[AsTaggedItem(index: 'stripe')]
final class StripePaymentGateway implements PaymentGatewayInterface
{
    /** Plafond d'un paiement Stripe en EUR (centimes). */
    public const int MAX_AMOUNT_IN_CENTS = StripeCheckoutSessionFactory::MAX_AMOUNT_IN_CENTS;

    /** Délai de paiement minimal de la commande avec Stripe (expiration de session 15 min avant l'échéance, mini 31 min). */
    private const int MIN_ORDER_TTL_SECONDS = 3600;

    private const string CHECKOUT_URL_PREFIX = 'https://checkout.stripe.com/';

    /** Validité restante minimale pour réutiliser l'URL de la session attachée plutôt que d'en créer une autre. */
    public const int MIN_REUSE_REMAINING_SECONDS = 600;

    public function __construct(
        private readonly StripeApi $api,
        private readonly StripeCheckoutSessionFactory $sessionFactory,
        private readonly OrderPaymentDeadline $deadline,
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStack $requestStack,
        private readonly LoggerInterface $logger,
        private readonly ClockInterface $clock,
    ) {
    }

    public function provider(): PaymentProvider
    {
        return PaymentProvider::Stripe;
    }

    public function initiate(Order $order): string
    {
        if ($this->deadline->ttlInSeconds() < self::MIN_ORDER_TTL_SECONDS) {
            throw new StripeConfigurationException('Avec APP_PAYMENT_GATEWAY=stripe, ORDER_PAYMENT_TTL doit valoir au moins PT1H.');
        }

        // 1. Sous verrou, SANS appel réseau : réutilise la session faisant autorité si elle reste valide, sinon relève
        // la session attachée (à remplacer). Le verrou est relâché avant tout appel à Stripe.
        $previous = null;
        $reused = $this->entityManager->wrapInTransaction(function () use ($order, &$previous): ?string {
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);
            $previous = $order->getStripeCheckoutSessionId();

            return $order->reusableStripeCheckoutUrl($this->now(), self::MIN_REUSE_REMAINING_SECONDS);
        });
        if (null !== $reused) {
            return $reused;
        }

        $locale = Locales::normalize($this->requestStack->getCurrentRequest()?->getLocale() ?? $order->getLocale());
        $request = $this->sessionFactory->create($order, $locale);

        // 2. Hors transaction : appel réseau de création.
        try {
            $session = $this->api->createCheckoutSession($request);
        } catch (StripeApiException $e) {
            $this->logger->warning('Création de la session Stripe refusée.', ['order' => $order->getId()->toRfc4122(), 'code' => $e->errorCode]);

            throw new PaymentUnavailableException(PaymentFailureReason::ProviderUnavailable);
        }

        // Pas de redirection ouverte : l'URL doit pointer vers la page hébergée de Stripe.
        if (!str_starts_with($session->url, self::CHECKOUT_URL_PREFIX)) {
            $this->logger->error('URL de session Stripe inattendue.', ['order' => $order->getId()->toRfc4122(), 'session' => $session->id]);
            $this->expireBestEffort($order, $session->id);

            throw new PaymentUnavailableException(PaymentFailureReason::ProviderUnavailable);
        }

        // 3. Sous verrou, SANS appel réseau : comparaison avec la session relevée en 1 (version). Si un démarrage
        // concurrent a attaché entre-temps une session encore valide, elle fait autorité : on renvoie son URL et la
        // nôtre est expirée. Sinon la nôtre est attachée et remplace la précédente (non réutilisable).
        $expiresAt = (new \DateTimeImmutable())->setTimestamp($request->expiresAt);
        $toExpire = [];
        $url = $this->entityManager->wrapInTransaction(function () use ($order, $session, $expiresAt, $previous, &$toExpire): ?string {
            $this->entityManager->refresh($order, LockMode::PESSIMISTIC_WRITE);
            if (OrderStatus::PendingPayment !== $order->getStatus()) {
                $toExpire = [$session->id];

                return null;
            }

            $current = $order->getStripeCheckoutSessionId();
            if ($current !== $previous) {
                $winner = $order->reusableStripeCheckoutUrl($this->now(), self::MIN_REUSE_REMAINING_SECONDS);
                if (null !== $winner) {
                    $toExpire = [$session->id];

                    return $winner;
                }
            }

            $order->attachStripeCheckoutSession($session->id, $session->url, $expiresAt);
            // Session remplacée (la précédente, ou une concurrente sans URL réutilisable) : expirée après le commit.
            if (null !== $current && $current !== $session->id) {
                $toExpire = [$current];
            }

            return $session->url;
        });

        // 4. Après le commit, hors verrou : expirations au mieux.
        foreach ($toExpire as $sessionId) {
            $this->expireBestEffort($order, $sessionId);
        }

        if (null === $url) {
            throw new PaymentOrderNotPendingException();
        }

        return $url;
    }

    public function refund(Order $order): PaymentRefund
    {
        $paymentIntent = $order->getPaymentReference();
        if (null === $paymentIntent) {
            throw new PaymentRefundException('missing_payment_reference');
        }

        try {
            $refund = $this->api->refundPaymentIntent($paymentIntent, $order->getId()->toRfc4122());
        } catch (StripeApiException $e) {
            $this->logger->warning('Remboursement Stripe refusé.', ['order' => $order->getId()->toRfc4122(), 'payment_intent' => $paymentIntent, 'code' => $e->errorCode]);

            throw new PaymentRefundException($e->errorCode, $e->transient);
        } catch (StripeConfigurationException $e) {
            $this->logger->error('Remboursement Stripe impossible : configuration invalide.', ['order' => $order->getId()->toRfc4122()]);

            throw new PaymentRefundException('configuration', false);
        }

        if ($refund->status->isFailure()) {
            $this->logger->error('Remboursement Stripe en échec.', ['order' => $order->getId()->toRfc4122(), 'payment_intent' => $paymentIntent, 'refund' => $refund->id, 'status' => $refund->status->value]);

            throw new PaymentRefundException('refund_'.$refund->status->value, false);
        }

        return new PaymentRefund($refund->id, $refund->status);
    }

    public function abandon(Order $order): void
    {
        $sessionId = $order->getStripeCheckoutSessionId();
        if (null !== $sessionId) {
            $this->expireBestEffort($order, $sessionId);
        }
    }

    private function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }

    /** Expiration d'une session au mieux : session déjà terminée ou expirée, panne, configuration : jamais bloquant. */
    private function expireBestEffort(Order $order, string $sessionId): void
    {
        try {
            $this->api->expireCheckoutSession($sessionId);
        } catch (StripeApiException $e) {
            $this->logger->info('Expiration de la session Stripe impossible (déjà terminée ou panne).', ['order' => $order->getId()->toRfc4122(), 'session' => $sessionId, 'code' => $e->errorCode]);
        } catch (StripeConfigurationException) {
            $this->logger->warning('Expiration de la session Stripe impossible : configuration invalide.', ['order' => $order->getId()->toRfc4122(), 'session' => $sessionId]);
        }
    }
}
