<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

/**
 * Encapsulation du SDK Stripe (ADR 0010, D15) : types applicatifs seulement, aucun objet du SDK n'en sort.
 */
interface StripeApi
{
    /**
     * @throws StripeApiException           erreur de l'API (code court, drapeau transitoire)
     * @throws StripeConfigurationException clé absente, factice ou de production
     */
    public function createCheckoutSession(CheckoutSessionRequest $request): CreatedCheckoutSession;

    /**
     * @throws StripeApiException
     * @throws StripeConfigurationException
     */
    public function expireCheckoutSession(string $sessionId): void;

    /**
     * Rembourse intégralement l'intention de paiement et renvoie le remboursement avec son statut RÉEL : `pending` ou
     * `requires_action` ne sont pas des succès (seul `succeeded` l'est). Clé d'idempotence `refund-{payment_intent}`,
     * paramètres toujours identiques ; un remboursement existant non échoué (« déjà remboursé ») est renvoyé tel quel.
     *
     * @throws StripeApiException
     * @throws StripeConfigurationException
     */
    public function refundPaymentIntent(string $paymentIntentId, string $orderId): StripeRefund;

    /**
     * État agrégé des remboursements de l'intention de paiement, pour le rapprochement : lit TOUS ses remboursements
     * et le montant encaissé. `succeeded` seulement si la somme des remboursements réussis couvre `amount_received` ;
     * sinon l'état en cours le plus prudent, ou un échec (voir `StripeRefundAggregator::aggregate()`).
     *
     * @throws StripeApiException
     * @throws StripeConfigurationException
     */
    public function retrieveRefundState(string $paymentIntentId): StripeRefund;

    /**
     * Vérifie la signature d'un webhook (aucun appel réseau, aucune clé secrète d'API).
     *
     * @throws InvalidStripeSignatureException
     */
    public function verifyWebhookEvent(string $payload, string $signatureHeader, #[\SensitiveParameter] string $secret): VerifiedStripeEvent;
}
