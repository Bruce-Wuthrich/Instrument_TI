<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Payment\RefundStatus;
use App\Payment\Stripe\CheckoutSessionRequest;
use App\Payment\Stripe\CreatedCheckoutSession;
use App\Payment\Stripe\StripeApi;
use App\Payment\Stripe\StripeApiException;
use App\Payment\Stripe\StripeConfigurationException;
use App\Payment\Stripe\StripePhpApi;
use App\Payment\Stripe\StripeRefund;
use App\Payment\Stripe\StripeRefundAggregator;
use App\Payment\Stripe\VerifiedStripeEvent;

/**
 * Remplaçant de `StripeApi` en test (ADR 0010, §12) : aucun appel réseau. Enregistre les appels, renvoie des
 * identifiants factices et peut être programmé pour échouer. La vérification de signature est celle, réelle, du SDK.
 */
final class InMemoryStripeApi implements StripeApi
{
    /** @var list<CheckoutSessionRequest> */
    public array $createdSessions = [];

    /** @var list<string> */
    public array $expiredSessions = [];

    /** @var list<array{paymentIntent: string, orderId: string, idempotencyKey: string}> */
    public array $refunds = [];

    /** URL renvoyée à la création (modifiable pour tester le refus d'une URL hors Stripe). */
    public string $checkoutUrlPrefix = 'https://checkout.stripe.com/c/pay/';

    /** Appelée juste après chaque création de session (simule un événement concurrent pendant l'appel réseau). */
    public ?\Closure $afterCreate = null;

    /** Appelée avant chaque appel « réseau » avec le nom de la méthode (ex. : vérifier qu'aucune transaction n'est ouverte). */
    public ?\Closure $beforeNetworkCall = null;

    /** Statut renvoyé par `refundPaymentIntent()` (succès par défaut). */
    public RefundStatus $refundStatus = RefundStatus::Succeeded;

    /** @var array<string, RefundStatus> statut actuel du remboursement unique créé par `refundPaymentIntent()`, par identifiant */
    public array $refundStatuses = [];

    /**
     * Remboursements de l'intention de paiement lus par `retrieveRefundState()` ; sans entrée, le seul remboursement
     * créé par `refundPaymentIntent()` (statut de `$refundStatuses`), couvrant le montant encaissé.
     *
     * @var array<string, list<array{id: string, status: RefundStatus, amount: int}>>
     */
    public array $paymentIntentRefunds = [];

    /** @var array<string, int> montant encaissé par intention de paiement (défaut : 10000) */
    public array $amountsReceived = [];

    /** @var list<string> intentions de paiement dont l'état des remboursements a été relu */
    public array $retrievedRefundStates = [];

    /** @var array<string, list<\Throwable>> échecs programmés, consommés un par appel (clé : nom de méthode) */
    private array $failures = [];

    private int $counter = 0;

    /** Programme l'échec du prochain appel à `$method` (createCheckoutSession, expireCheckoutSession, refundPaymentIntent, retrieveRefundState). */
    public function failNext(string $method, \Throwable $failure): void
    {
        $this->failures[$method][] = $failure;
    }

    public function failNextWithTransient(string $method): void
    {
        $this->failNext($method, new StripeApiException('api_connection_error', true));
    }

    public function failNextWithDefinitive(string $method, string $code = 'card_declined'): void
    {
        $this->failNext($method, new StripeApiException($code, false));
    }

    public function failNextWithConfiguration(string $method): void
    {
        $this->failNext($method, new StripeConfigurationException('Renseignez STRIPE_SECRET_KEY dans .env.local.'));
    }

    public function createCheckoutSession(CheckoutSessionRequest $request): CreatedCheckoutSession
    {
        $this->probe(__FUNCTION__);
        $this->throwIfProgrammed(__FUNCTION__);
        $this->createdSessions[] = $request;
        $id = 'cs_test_'.str_pad((string) ++$this->counter, 12, '0', STR_PAD_LEFT);

        if (null !== $this->afterCreate) {
            ($this->afterCreate)($id);
        }

        return new CreatedCheckoutSession($id, $this->checkoutUrlPrefix.$id);
    }

    public function expireCheckoutSession(string $sessionId): void
    {
        $this->probe(__FUNCTION__);
        $this->throwIfProgrammed(__FUNCTION__);
        $this->expiredSessions[] = $sessionId;
    }

    public function refundPaymentIntent(string $paymentIntentId, string $orderId): StripeRefund
    {
        $this->probe(__FUNCTION__);
        $this->throwIfProgrammed(__FUNCTION__);
        $this->refunds[] = ['paymentIntent' => $paymentIntentId, 'orderId' => $orderId, 'idempotencyKey' => 'refund-'.$paymentIntentId];

        // Même remboursement pour la même intention de paiement (idempotence de Stripe).
        $id = self::refundIdFor($paymentIntentId);
        $this->refundStatuses[$id] ??= $this->refundStatus;

        return new StripeRefund($id, $this->refundStatus);
    }

    public function retrieveRefundState(string $paymentIntentId): StripeRefund
    {
        $this->probe(__FUNCTION__);
        $this->throwIfProgrammed(__FUNCTION__);
        $this->retrievedRefundStates[] = $paymentIntentId;
        $received = $this->amountsReceived[$paymentIntentId] ?? 10000;

        $refunds = $this->paymentIntentRefunds[$paymentIntentId] ?? null;
        if (null === $refunds) {
            $id = self::refundIdFor($paymentIntentId);
            $refunds = isset($this->refundStatuses[$id]) ? [['id' => $id, 'status' => $this->refundStatuses[$id], 'amount' => $received]] : [];
        }

        return StripeRefundAggregator::aggregate($refunds, $received);
    }

    /** Identifiant de remboursement déterministe d'une intention de paiement. */
    public static function refundIdFor(string $paymentIntentId): string
    {
        return 're_test_'.substr(hash('sha256', $paymentIntentId), 0, 12);
    }

    public function verifyWebhookEvent(string $payload, string $signatureHeader, #[\SensitiveParameter] string $secret): VerifiedStripeEvent
    {
        return (new StripePhpApi(''))->verifyWebhookEvent($payload, $signatureHeader, $secret);
    }

    private function probe(string $method): void
    {
        if (null !== $this->beforeNetworkCall) {
            ($this->beforeNetworkCall)($method);
        }
    }

    private function throwIfProgrammed(string $method): void
    {
        if ([] === ($this->failures[$method] ?? [])) {
            return;
        }

        throw array_shift($this->failures[$method]);
    }
}
