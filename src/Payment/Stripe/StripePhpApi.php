<?php

declare(strict_types=1);

namespace App\Payment\Stripe;

use App\Payment\RefundStatus;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;
use Stripe\Webhook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Implémentation de `StripeApi` par le SDK officiel (ADR 0010, §12).
 *
 * Le client du SDK est créé paresseusement, au premier appel réseau : la clé n'est contrôlée qu'à ce moment
 * (mode test seulement). Seul un code court d'erreur sort d'ici, jamais l'exception du SDK (elle contient le corps HTTP).
 */
final class StripePhpApi implements StripeApi
{
    /**
     * Version d'API épinglée, écrite en dur : une montée de version du SDK doit être une décision explicite
     * (un test vérifie l'égalité avec `\Stripe\Util\ApiVersion::CURRENT`).
     */
    public const string API_VERSION = '2026-11-18.endive';

    /** Clé de métadonnée portant l'identifiant d'instance de l'application (ADR 0010, révision 1, P1). */
    public const string INSTANCE_METADATA_KEY = 'app_instance';

    private const int CONNECT_TIMEOUT_SECONDS = 5;
    private const int REQUEST_TIMEOUT_SECONDS = 15;
    private const int MAX_NETWORK_RETRIES = 2;

    /** Taille d'une page de la liste des remboursements (maximum de l'API). */
    private const int REFUNDS_PAGE_SIZE = 100;

    /** Plafond de pages lues (10 000 remboursements) : au-delà, erreur plutôt qu'une boucle sans fin. */
    private const int MAX_REFUND_PAGES = 100;

    private ?StripeClient $client = null;

    public function __construct(
        #[Autowire('%env(STRIPE_SECRET_KEY)%')]
        #[\SensitiveParameter]
        private readonly string $secretKey,
    ) {
    }

    public function createCheckoutSession(CheckoutSessionRequest $request): CreatedCheckoutSession
    {
        $client = $this->client();

        $lineItems = [];
        foreach ($request->lines as $line) {
            $lineItems[] = [
                'quantity' => $line->quantity,
                'price_data' => [
                    'currency' => $request->currency,
                    'unit_amount' => $line->unitAmountInCents,
                    'product_data' => ['name' => $line->name],
                ],
            ];
        }

        try {
            $session = $client->checkout->sessions->create([
                'mode' => 'payment',
                'payment_method_types' => ['card'],
                'line_items' => $lineItems,
                'expires_at' => $request->expiresAt,
                'client_reference_id' => $request->orderId,
                'metadata' => ['order_id' => $request->orderId, self::INSTANCE_METADATA_KEY => $request->instance],
                'payment_intent_data' => ['metadata' => ['order_id' => $request->orderId, self::INSTANCE_METADATA_KEY => $request->instance]],
                'customer_email' => $request->customerEmail,
                'locale' => $request->locale,
                'success_url' => $request->successUrl,
                'cancel_url' => $request->cancelUrl,
            ]);
        } catch (ApiErrorException $e) {
            throw $this->wrap($e);
        }

        return new CreatedCheckoutSession((string) $session->id, (string) $session->url);
    }

    public function expireCheckoutSession(string $sessionId): void
    {
        $client = $this->client();

        try {
            $client->checkout->sessions->expire($sessionId);
        } catch (ApiErrorException $e) {
            throw $this->wrap($e);
        }
    }

    public function refundPaymentIntent(string $paymentIntentId, string $orderId): StripeRefund
    {
        $client = $this->client();

        // Un remboursement déjà créé (réponse perdue, erreur 500 mémorisée par la clé d'idempotence) vaut succès.
        try {
            $existing = $this->findExistingRefund($client, $paymentIntentId, true);
        } catch (ApiErrorException $e) {
            throw $this->wrap($e);
        }
        if (null !== $existing) {
            return $existing;
        }

        try {
            $refund = $client->refunds->create(
                ['payment_intent' => $paymentIntentId, 'metadata' => ['order_id' => $orderId]],
                ['idempotency_key' => 'refund-'.$paymentIntentId],
            );

            return new StripeRefund((string) $refund->id, RefundStatus::fromProvider((string) $refund->status));
        } catch (ApiErrorException $e) {
            if ('charge_already_refunded' !== $e->getStripeCode()) {
                throw $this->wrap($e);
            }
        }

        // « Déjà remboursé » : succès, on renvoie le remboursement existant (le plus élevé non échoué).
        try {
            $existing = $this->findExistingRefund($client, $paymentIntentId, false);
        } catch (ApiErrorException $e) {
            throw $this->wrap($e);
        }
        if (null !== $existing) {
            return $existing;
        }

        throw new StripeApiException('charge_already_refunded');
    }

    public function retrieveRefundState(string $paymentIntentId): StripeRefund
    {
        $client = $this->client();

        try {
            $refunds = $this->listRefunds($client, $paymentIntentId);
            $received = (int) $client->paymentIntents->retrieve($paymentIntentId)->amount_received;
        } catch (ApiErrorException $e) {
            throw $this->wrap($e);
        }

        return StripeRefundAggregator::aggregate($refunds, $received);
    }

    public function verifyWebhookEvent(string $payload, string $signatureHeader, #[\SensitiveParameter] string $secret): VerifiedStripeEvent
    {
        try {
            $event = Webhook::constructEvent($payload, $signatureHeader, $secret);
        } catch (SignatureVerificationException|UnexpectedValueException) {
            // Aucune information du corps ni de l'en-tête dans le message.
            throw new InvalidStripeSignatureException('Signature de webhook Stripe invalide.');
        }

        // Événement signé mais sans `data.object` (jamais envoyé par Stripe) : rejeté comme une signature invalide (406).
        $data = isset($event->data) ? $event->data : null;
        $node = isset($data->object) ? $data->object : null;
        if (!$node instanceof \Stripe\StripeObject) {
            throw new InvalidStripeSignatureException('Événement Stripe sans objet de données.');
        }

        /** @var array<string, mixed> $object */
        $object = $node->toArray();
        if ([] === $object) {
            throw new InvalidStripeSignatureException('Événement Stripe sans objet de données.');
        }

        return new VerifiedStripeEvent((string) $event->id, (string) $event->type, (bool) $event->livemode, (int) $event->created, $object);
    }

    /**
     * Remboursement existant à réutiliser (état agrégé de TOUS les remboursements, voir `StripeRefundAggregator`),
     * ou null s'il faut en créer un.
     *
     * @param bool $requireCoverage exiger que les remboursements non échoués couvrent le montant encaissé (lu chez
     *                              Stripe) ; sans elle (Stripe a répondu « déjà remboursé »), la couverture est tenue
     *                              pour acquise : succès seulement si aucun remboursement n'est encore en cours
     *
     * @throws ApiErrorException
     */
    private function findExistingRefund(StripeClient $client, string $paymentIntentId, bool $requireCoverage): ?StripeRefund
    {
        $alive = array_values(array_filter($this->listRefunds($client, $paymentIntentId), static fn (array $r): bool => !$r['status']->isFailure()));
        if ([] === $alive) {
            return null;
        }

        if (!$requireCoverage) {
            return StripeRefundAggregator::aggregate($alive, array_sum(array_column($alive, 'amount')));
        }

        $received = (int) $client->paymentIntents->retrieve($paymentIntentId)->amount_received;

        return StripeRefundAggregator::existing($alive, $received);
    }

    /**
     * TOUS les remboursements de l'intention de paiement, page par page (`has_more` / `starting_after`).
     *
     * Garde-fous : un identifiant déjà lu est ignoré (aucun doublon) ; une page qui n'apporte aucun nouvel identifiant
     * alors que `has_more` est vrai, ou plus de `MAX_REFUND_PAGES` pages, lève une erreur transitoire (jamais de
     * boucle infinie ni de liste tronquée en silence, qui fausserait l'agrégation).
     *
     * @return list<array{id: string, status: RefundStatus, amount: int}>
     *
     * @throws ApiErrorException
     * @throws StripeApiException liste incohérente ou trop longue
     */
    private function listRefunds(StripeClient $client, string $paymentIntentId): array
    {
        $refunds = [];
        $params = ['payment_intent' => $paymentIntentId, 'limit' => self::REFUNDS_PAGE_SIZE];

        for ($page = 1;; ++$page) {
            if ($page > self::MAX_REFUND_PAGES) {
                throw new StripeApiException('refund_list_too_long', true);
            }

            $list = $client->refunds->all($params);
            $lastId = null;
            $new = 0;
            foreach ($list->data as $refund) {
                $id = (string) $refund->id;
                $lastId = $id;
                if (isset($refunds[$id])) {
                    continue;
                }
                $refunds[$id] = ['id' => $id, 'status' => RefundStatus::fromProvider((string) $refund->status), 'amount' => (int) $refund->amount];
                ++$new;
            }

            if (!$list->has_more) {
                return array_values($refunds);
            }
            if (0 === $new || null === $lastId) {
                throw new StripeApiException('refund_list_inconsistent', true);
            }
            $params['starting_after'] = $lastId;
        }
    }

    /** Contrôle de la clé : clé de test seulement ; vide, factice ou `live` refusée. */
    private function assertKeyUsable(): void
    {
        $key = $this->secretKey;

        if ('' === $key || str_contains($key, 'FAUX')) {
            throw new StripeConfigurationException('Renseignez STRIPE_SECRET_KEY dans .env.local.');
        }

        if (str_starts_with($key, 'sk_live_') || str_starts_with($key, 'rk_live_')) {
            throw new StripeConfigurationException('STRIPE_SECRET_KEY : les clés de production (live) sont refusées, mode test seulement.');
        }

        if (!str_starts_with($key, 'sk_test_') && !str_starts_with($key, 'rk_test_')) {
            throw new StripeConfigurationException('STRIPE_SECRET_KEY doit être une clé de test (sk_test_… ou rk_test_…).');
        }
    }

    private function client(): StripeClient
    {
        if (null !== $this->client) {
            return $this->client;
        }

        $this->assertKeyUsable();

        // Délais courts au lieu des 80 s par défaut du SDK.
        ApiRequestor::setHttpClient(
            (new CurlClient())->setConnectTimeout(self::CONNECT_TIMEOUT_SECONDS)->setTimeout(self::REQUEST_TIMEOUT_SECONDS),
        );

        return $this->client = new StripeClient([
            'api_key' => $this->secretKey,
            'stripe_version' => self::API_VERSION,
            'max_network_retries' => self::MAX_NETWORK_RETRIES,
        ]);
    }

    private function wrap(ApiErrorException $e): StripeApiException
    {
        $status = $e->getHttpStatus();
        $transient = $e instanceof ApiConnectionException || null === $status || $status >= 500 || 429 === $status;

        $code = $e->getStripeCode() ?? (null !== $status ? 'http_'.$status : 'connection_error');
        // Code court, alphabet restreint : jamais de contenu libre venant du corps de réponse.
        $code = substr((string) preg_replace('/[^a-z0-9_]/', '', strtolower($code)), 0, 64);

        // Pas de `previous` : l'exception du SDK contient le corps HTTP.
        return new StripeApiException('' !== $code ? $code : 'unknown', $transient);
    }
}
