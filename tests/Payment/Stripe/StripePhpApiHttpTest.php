<?php

declare(strict_types=1);

namespace App\Tests\Payment\Stripe;

use App\Payment\RefundStatus;
use App\Payment\Stripe\CheckoutLineItem;
use App\Payment\Stripe\CheckoutSessionRequest;
use App\Payment\Stripe\StripeApiException;
use App\Payment\Stripe\StripePhpApi;
use PHPUnit\Framework\TestCase;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

/**
 * Traduction des appels et des erreurs du SDK par `StripePhpApi` (ADR 0010, §8.3, §12), avec un faux client HTTP
 * injecté dans le SDK : AUCUN appel réseau. Seuls un code court et l'indicateur « transitoire » sortent de l'adaptateur.
 */
final class StripePhpApiHttpTest extends TestCase
{
    private const CLE = 'sk_test_cle_locale_sans_valeur';

    /** @var list<array{method: string, url: string, headers: list<string>, params: array<string, mixed>}> */
    private array $appels = [];

    /** @var list<array{0: string, 1: int}|\Throwable> réponses programmées, consommées dans l'ordre */
    private array $reponses = [];

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient(CurlClient::instance());
        parent::tearDown();
    }

    private function api(): StripePhpApi
    {
        $faux = new class($this->appels, $this->reponses) implements ClientInterface {
            /** @param list<array<string, mixed>> $appels @param list<mixed> $reponses */
            public function __construct(private array &$appels, private array &$reponses)
            {
            }

            public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
            {
                $this->appels[] = ['method' => $method, 'url' => $absUrl, 'headers' => $headers, 'params' => $params];
                $reponse = array_shift($this->reponses) ?? throw new \LogicException('Aucune réponse programmée : appel inattendu.');
                if ($reponse instanceof \Throwable) {
                    throw $reponse;
                }

                return [$reponse[0], $reponse[1], []];
            }
        };
        ApiRequestor::setHttpClient($faux);

        // Le client du SDK est normalement créé au premier appel ; on le pose pour éviter le CurlClient réel.
        $api = new StripePhpApi(self::CLE);
        $client = new StripeClient(['api_key' => self::CLE, 'stripe_version' => StripePhpApi::API_VERSION, 'max_network_retries' => 0]);
        (new \ReflectionProperty(StripePhpApi::class, 'client'))->setValue($api, $client);

        return $api;
    }

    private function erreur(int $statut, string $code, string $message = 'Message de Stripe avec des détails confidentiels'): array
    {
        return [(string) json_encode(['error' => ['type' => 'invalid_request_error', 'code' => $code, 'message' => $message]]), $statut];
    }

    /** Réponse « aucun remboursement existant » à la liste faite avant toute création de remboursement. */
    private function listeVide(): array
    {
        return $this->liste([]);
    }

    /** @param list<array<string, mixed>> $remboursements */
    private function liste(array $remboursements): array
    {
        return [(string) json_encode(['object' => 'list', 'url' => '/v1/refunds', 'has_more' => false, 'data' => $remboursements]), 200];
    }

    private function enteteContient(string $debut, int $appel = 0): bool
    {
        foreach ($this->appels[$appel]['headers'] as $entete) {
            if (str_starts_with(strtolower($entete), strtolower($debut))) {
                return true;
            }
        }

        return false;
    }

    public function testRemboursementEnvoieLIntentionDePaiementLaMetadonneeEtLaCleDIdempotence(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->listeVide();
        $this->reponses[] = [(string) json_encode(['id' => 're_test_1', 'object' => 'refund', 'status' => 'succeeded']), 200];

        $remboursement = $api->refundPaymentIntent('pi_test_abc', '0192f5c0-0000-7000-8000-000000000001');

        self::assertSame('re_test_1', $remboursement->id);
        self::assertSame(RefundStatus::Succeeded, $remboursement->status);
        self::assertCount(2, $this->appels, 'Liste des remboursements existants, puis création.');
        self::assertSame('get', $this->appels[0]['method']);
        self::assertSame('pi_test_abc', $this->appels[0]['params']['payment_intent']);
        self::assertSame('post', $this->appels[1]['method']);
        self::assertStringEndsWith('/v1/refunds', $this->appels[1]['url']);
        self::assertSame(['payment_intent' => 'pi_test_abc', 'metadata' => ['order_id' => '0192f5c0-0000-7000-8000-000000000001']], $this->appels[1]['params'], 'Paramètres toujours identiques, quel que soit l\'appelant.');
        self::assertTrue($this->enteteContient('Idempotency-Key: refund-pi_test_abc', 1), 'Clé d\'idempotence refund-{payment_intent}.');
        self::assertTrue($this->enteteContient('Stripe-Version: '.StripePhpApi::API_VERSION, 1), 'Version d\'API épinglée.');
    }

    public function testDejaRembourseEstUnSuccesQuiRenvoieLeRemboursementExistant(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->listeVide();
        $this->reponses[] = $this->erreur(400, 'charge_already_refunded');
        $this->reponses[] = $this->liste([
            ['id' => 're_echoue', 'object' => 'refund', 'status' => 'failed', 'amount' => 9000],
            ['id' => 're_petit', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 1000],
            ['id' => 're_existant', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 4000],
        ]);

        $id = $api->refundPaymentIntent('pi_test_deja', 'order')->id;

        self::assertSame('re_existant', $id, 'Un paiement déjà remboursé est traité comme un succès : le plus élevé non échoué.');
        self::assertCount(3, $this->appels);
        self::assertSame('get', $this->appels[2]['method']);
        self::assertSame('pi_test_deja', $this->appels[2]['params']['payment_intent']);
    }

    public function testDejaRembourseSansRemboursementRetrouveResteUneErreurDefinitive(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->listeVide();
        $this->reponses[] = $this->erreur(400, 'charge_already_refunded');
        $this->reponses[] = $this->listeVide();

        try {
            $api->refundPaymentIntent('pi_test_x', 'order');
            self::fail('Une StripeApiException était attendue.');
        } catch (StripeApiException $e) {
            self::assertSame('charge_already_refunded', $e->errorCode);
            self::assertFalse($e->transient);
        }
    }

    public function testUnRemboursementDejaCreeEvitelEnCreationEtVautSucces(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->liste([['id' => 're_deja', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 3998]]);
        $this->reponses[] = [(string) json_encode(['id' => 'pi_test_couvre', 'object' => 'payment_intent', 'amount_received' => 3998]), 200];

        $id = $api->refundPaymentIntent('pi_test_couvre', 'order')->id;

        self::assertSame('re_deja', $id, 'Un remboursement existant non échoué contourne l\'erreur 500 mémorisée par la clé d\'idempotence.');
        self::assertCount(2, $this->appels, 'Aucune création de remboursement.');
        self::assertSame('get', $this->appels[1]['method']);
        self::assertStringContainsString('/v1/payment_intents/pi_test_couvre', $this->appels[1]['url']);
    }

    public function testUnRemboursementPartielOuEchoueNEmpecchePasLaCreation(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->liste([
            ['id' => 're_echoue', 'object' => 'refund', 'status' => 'failed', 'amount' => 3998],
            ['id' => 're_partiel', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 1000],
        ]);
        $this->reponses[] = [(string) json_encode(['id' => 'pi_test_partiel', 'object' => 'payment_intent', 'amount_received' => 3998]), 200];
        $this->reponses[] = [(string) json_encode(['id' => 're_nouveau', 'object' => 'refund', 'status' => 'succeeded']), 200];

        self::assertSame('re_nouveau', $api->refundPaymentIntent('pi_test_partiel', 'order')->id);
        self::assertSame('post', $this->appels[2]['method']);
    }

    public function testUnEvenementDeWebhookSansObjetDeDonneesEstUneSignatureInvalide(): void
    {
        $secret = 'whsec_cle_de_test_locale_sans_valeur';
        $corps = (string) json_encode(['id' => 'evt_x', 'object' => 'event', 'type' => 'checkout.session.completed', 'livemode' => false, 'created' => 1_800_000_000]);
        $t = time();
        $entete = 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$corps, $secret);

        $this->expectException(\App\Payment\Stripe\InvalidStripeSignatureException::class);

        (new StripePhpApi(self::CLE))->verifyWebhookEvent($corps, $entete, $secret);
    }

    /** @return iterable<string, array{int, string, string, bool}> statut, code Stripe, code attendu, transitoire ? */
    public static function erreursDeRemboursement(): iterable
    {
        yield 'refus définitif 400' => [400, 'charge_disputed', 'charge_disputed', false];
        yield 'carte refusée 402' => [402, 'card_declined', 'card_declined', false];
        yield 'clé invalide 401' => [401, 'api_key_expired', 'api_key_expired', false];
        yield 'ressource absente 404' => [404, 'resource_missing', 'resource_missing', false];
        yield 'panne Stripe 500' => [500, 'api_error', 'api_error', true];
        yield 'indisponible 503' => [503, 'service_unavailable', 'service_unavailable', true];
        yield 'limitation de débit 429' => [429, 'rate_limit', 'rate_limit', true];
        yield 'code absent' => [500, '', 'http_500', true];
        yield 'code malicieux nettoyé' => [400, 'Bad Code!<script>alert(1)</script>', 'badcodescriptalert1script', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('erreursDeRemboursement')]
    public function testLesErreursSontReduitesAUnCodeCourtEtUnIndicateurTransitoire(int $statut, string $codeStripe, string $codeAttendu, bool $transitoire): void
    {
        $api = $this->api();
        $corps = '' === $codeStripe
            ? [(string) json_encode(['error' => ['message' => 'Détails confidentiels']]), $statut]
            : $this->erreur($statut, $codeStripe);
        $this->reponses[] = $this->listeVide();
        $this->reponses[] = $corps;

        try {
            $api->refundPaymentIntent('pi_test_err', 'order');
            self::fail('Une StripeApiException était attendue.');
        } catch (StripeApiException $e) {
            self::assertSame($codeAttendu, $e->errorCode);
            self::assertSame($transitoire, $e->transient);
            self::assertNull($e->getPrevious(), 'L\'exception du SDK (corps HTTP) ne doit jamais être propagée.');
            self::assertStringNotContainsString('confidentiel', $e->getMessage());
            self::assertLessThanOrEqual(64, \strlen($e->errorCode));
        }
    }

    public function testUneCoupureReseauEstTransitoire(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->listeVide();
        $this->reponses[] = new ApiConnectionException('cURL error 7: connexion refusée à https://api.stripe.com');

        try {
            $api->refundPaymentIntent('pi_test_net', 'order');
            self::fail('Une StripeApiException était attendue.');
        } catch (StripeApiException $e) {
            self::assertTrue($e->transient);
            self::assertSame('connection_error', $e->errorCode);
            self::assertStringNotContainsString('cURL', $e->getMessage());
        }
    }

    public function testCreationDeSessionEnvoieLesParametresDeLADrEnCentimesEntiers(): void
    {
        $api = $this->api();
        $this->reponses[] = [(string) json_encode(['id' => 'cs_test_42', 'object' => 'checkout.session', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_42']), 200];
        $requete = new CheckoutSessionRequest(
            orderId: '0192f5c0-0000-7000-8000-000000000001',
            customerEmail: 'anne@example.test',
            locale: 'nl',
            currency: 'eur',
            lines: [new CheckoutLineItem('Archet', 1999, 2), new CheckoutLineItem('Colophane', 850, 1)],
            expiresAt: 1_900_000_000,
            successUrl: 'https://boutique.test/nl/bestelling/x?payment=return',
            cancelUrl: 'https://boutique.test/nl/bestelling/x?payment=cancelled',
            instance: 'instance-test',
        );

        $session = $api->createCheckoutSession($requete);

        self::assertSame('cs_test_42', $session->id);
        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_42', $session->url);
        $p = $this->appels[0]['params'];
        self::assertStringEndsWith('/v1/checkout/sessions', $this->appels[0]['url']);
        self::assertSame('payment', $p['mode']);
        self::assertSame(['card'], $p['payment_method_types']);
        self::assertSame(1_900_000_000, $p['expires_at']);
        self::assertSame('0192f5c0-0000-7000-8000-000000000001', $p['client_reference_id']);
        self::assertSame(['order_id' => '0192f5c0-0000-7000-8000-000000000001', 'app_instance' => 'instance-test'], $p['metadata'], 'Identifiant d\'instance dans la session (P1).');
        self::assertSame(['metadata' => ['order_id' => '0192f5c0-0000-7000-8000-000000000001', 'app_instance' => 'instance-test']], $p['payment_intent_data'], 'Et dans l\'intention de paiement.');
        self::assertSame('anne@example.test', $p['customer_email']);
        self::assertSame('nl', $p['locale']);
        self::assertSame('https://boutique.test/nl/bestelling/x?payment=return', $p['success_url']);
        self::assertSame('https://boutique.test/nl/bestelling/x?payment=cancelled', $p['cancel_url']);
        self::assertSame(
            [
                ['quantity' => 2, 'price_data' => ['currency' => 'eur', 'unit_amount' => 1999, 'product_data' => ['name' => 'Archet']]],
                ['quantity' => 1, 'price_data' => ['currency' => 'eur', 'unit_amount' => 850, 'product_data' => ['name' => 'Colophane']]],
            ],
            $p['line_items'],
            'Montants en centimes entiers (int), jamais de flottant ; aucune image.',
        );
        foreach ($p['line_items'] as $ligne) {
            self::assertIsInt($ligne['price_data']['unit_amount']);
        }
    }

    public function testCreationDeSessionTraduitLesErreursEnCodeCourt(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->erreur(400, 'parameter_invalid_integer');

        try {
            $api->createCheckoutSession(new CheckoutSessionRequest('o', 'a@b.test', 'fr', 'eur', [new CheckoutLineItem('x', 1, 1)], 1, 'https://a.test', 'https://b.test'));
            self::fail('Une StripeApiException était attendue.');
        } catch (StripeApiException $e) {
            self::assertSame('parameter_invalid_integer', $e->errorCode);
            self::assertFalse($e->transient);
        }
    }

    public function testExpirationDeSessionVisLaBonneRessourceEtTraduitLesErreurs(): void
    {
        $api = $this->api();
        $this->reponses[] = [(string) json_encode(['id' => 'cs_test_9', 'object' => 'checkout.session', 'status' => 'expired']), 200];
        $api->expireCheckoutSession('cs_test_9');
        self::assertStringEndsWith('/v1/checkout/sessions/cs_test_9/expire', $this->appels[0]['url']);

        $this->reponses[] = $this->erreur(400, 'checkout_session_expired');
        try {
            $api->expireCheckoutSession('cs_test_9');
            self::fail('Une StripeApiException était attendue.');
        } catch (StripeApiException $e) {
            self::assertSame('checkout_session_expired', $e->errorCode);
            self::assertFalse($e->transient);
        }
    }

    /** @return iterable<string, array{string, RefundStatus}> */
    public static function statutsDeRemboursement(): iterable
    {
        yield 'succeeded' => ['succeeded', RefundStatus::Succeeded];
        yield 'pending' => ['pending', RefundStatus::Pending];
        yield 'requires_action' => ['requires_action', RefundStatus::RequiresAction];
        yield 'failed' => ['failed', RefundStatus::Failed];
        yield 'canceled' => ['canceled', RefundStatus::Canceled];
        yield 'inconnu : jamais un succès' => ['statut_futur', RefundStatus::Pending];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statutsDeRemboursement')]
    public function testLeStatutReelDuRemboursementCreeEstRenvoye(string $statutStripe, RefundStatus $attendu): void
    {
        $api = $this->api();
        $this->reponses[] = $this->listeVide();
        $this->reponses[] = [(string) json_encode(['id' => 're_statut', 'object' => 'refund', 'status' => $statutStripe]), 200];

        $remboursement = $api->refundPaymentIntent('pi_test_statut', 'order');

        self::assertSame('re_statut', $remboursement->id);
        self::assertSame($attendu, $remboursement->status, 'Seul succeeded est un succès (STRIPE-REFUND-STATUS-001).');
    }

    public function testUnRemboursementExistantEnAttenteEstRenvoyeAvecSonStatutSansEnCreerUnSecond(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->liste([['id' => 're_attente', 'object' => 'refund', 'status' => 'pending', 'amount' => 3998]]);
        $this->reponses[] = [(string) json_encode(['id' => 'pi_test_attente', 'object' => 'payment_intent', 'amount_received' => 3998]), 200];

        $remboursement = $api->refundPaymentIntent('pi_test_attente', 'order');

        self::assertSame('re_attente', $remboursement->id);
        self::assertSame(RefundStatus::Pending, $remboursement->status, 'Un remboursement pending existant n\'est pas présenté comme un succès.');
        self::assertCount(2, $this->appels, 'Aucune création de second remboursement.');
    }

    /** @return iterable<string, array{list<array{string, string, int}>, string, RefundStatus}> */
    public static function etatsAgreges(): iterable
    {
        yield 'pending 6000 + requires_action 4000 réussi : toujours en cours' => [[['re_a', 'pending', 6000], ['re_b', 'succeeded', 4000]], 're_a', RefundStatus::Pending];
        yield 'les deux réussis : succès' => [[['re_a', 'succeeded', 6000], ['re_b', 'succeeded', 4000]], 're_a', RefundStatus::Succeeded];
        yield 'succeeded 6000 + failed 4000 : échec' => [[['re_a', 'succeeded', 6000], ['re_b', 'failed', 4000]], 're_b', RefundStatus::Failed];
    }

    /** @param list<array{string, string, int}> $remboursements */
    #[\PHPUnit\Framework\Attributes\DataProvider('etatsAgreges')]
    public function testLEtatDeRapprochementLitTousLesRemboursementsEtLeMontantEncaisse(array $remboursements, string $idAttendu, RefundStatus $attendu): void
    {
        $api = $this->api();
        $this->reponses[] = $this->liste(array_map(static fn (array $r): array => ['id' => $r[0], 'object' => 'refund', 'status' => $r[1], 'amount' => $r[2]], $remboursements));
        $this->reponses[] = [(string) json_encode(['id' => 'pi_test_etat', 'object' => 'payment_intent', 'amount_received' => 10000]), 200];

        $etat = $api->retrieveRefundState('pi_test_etat');

        self::assertSame([$idAttendu, $attendu], [$etat->id, $etat->status]);
        self::assertCount(2, $this->appels, 'Liste des remboursements puis intention de paiement, rien d\'autre.');
        self::assertSame('pi_test_etat', $this->appels[0]['params']['payment_intent']);
        self::assertStringContainsString('/v1/payment_intents/pi_test_etat', $this->appels[1]['url']);
    }

    /**
     * Régression : la couverture se juge sur les seuls remboursements `succeeded` ; `failed` / `canceled` ne comptent
     * jamais. Montant encaissé : 10000.
     *
     * @return iterable<string, array{list<array{string, string, int}>, ?string, ?RefundStatus}>
     */
    public static function remboursementsExistants(): iterable
    {
        yield 'succeeded 6000 + pending 4000 : en cours, pas succès' => [[['re_ok', 'succeeded', 6000], ['re_att', 'pending', 4000]], 're_att', RefundStatus::Pending];
        yield 'succeeded 6000 + requires_action 4000 : en cours' => [[['re_ok', 'succeeded', 6000], ['re_act', 'requires_action', 4000]], 're_act', RefundStatus::RequiresAction];
        yield 'requires_action prioritaire sur un pending plus élevé' => [[['re_att', 'pending', 6000], ['re_act', 'requires_action', 4000]], 're_act', RefundStatus::RequiresAction];
        yield 'succeeded 10000 + pending 4000 : succès' => [[['re_ok', 'succeeded', 10000], ['re_att', 'pending', 4000]], 're_ok', RefundStatus::Succeeded];
        yield 'succeeded 6000 + succeeded 4000 : succès (le plus élevé)' => [[['re_petit', 'succeeded', 4000], ['re_grand', 'succeeded', 6000]], 're_grand', RefundStatus::Succeeded];
        yield 'succeeded 6000 + failed 4000 : non couvert, création' => [[['re_ok', 'succeeded', 6000], ['re_ko', 'failed', 4000]], null, null];
        yield 'succeeded 6000 + canceled 4000 : non couvert, création' => [[['re_ok', 'succeeded', 6000], ['re_ann', 'canceled', 4000]], null, null];
        yield 'failed 10000 seul : création' => [[['re_ko', 'failed', 10000]], null, null];
        yield 'canceled 10000 seul : création' => [[['re_ann', 'canceled', 10000]], null, null];
    }

    /** @param list<array{string, string, int}> $existants */
    #[\PHPUnit\Framework\Attributes\DataProvider('remboursementsExistants')]
    public function testLaCouvertureNeCompteQueLesRemboursementsReussis(array $existants, ?string $idAttendu, ?RefundStatus $statutAttendu): void
    {
        $api = $this->api();
        $this->reponses[] = $this->liste(array_map(static fn (array $r): array => ['id' => $r[0], 'object' => 'refund', 'status' => $r[1], 'amount' => $r[2]], $existants));
        $nonEchoues = array_filter($existants, static fn (array $r): bool => !\in_array($r[1], ['failed', 'canceled'], true));
        if ([] !== $nonEchoues) {
            // Montant encaissé lu seulement s'il reste un remboursement non échoué à évaluer.
            $this->reponses[] = [(string) json_encode(['id' => 'pi_test_couv', 'object' => 'payment_intent', 'amount_received' => 10000]), 200];
        }
        $this->reponses[] = [(string) json_encode(['id' => 're_cree', 'object' => 'refund', 'status' => 'pending']), 200];

        $remboursement = $api->refundPaymentIntent('pi_test_couv', 'order');

        if (null === $idAttendu) {
            self::assertSame('re_cree', $remboursement->id, 'Non couvert : un remboursement est créé.');
            self::assertSame('post', $this->appels[\count($this->appels) - 1]['method']);

            return;
        }
        self::assertSame([$idAttendu, $statutAttendu], [$remboursement->id, $remboursement->status]);
        self::assertCount(2, $this->appels, 'Couvert : aucune création.');
    }

    public function testDejaRembourseAvecUnRemboursementEnCoursNEstPasUnSucces(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->listeVide();
        $this->reponses[] = $this->erreur(400, 'charge_already_refunded');
        $this->reponses[] = $this->liste([
            ['id' => 're_ok', 'object' => 'refund', 'status' => 'succeeded', 'amount' => 6000],
            ['id' => 're_att', 'object' => 'refund', 'status' => 'pending', 'amount' => 4000],
        ]);

        $remboursement = $api->refundPaymentIntent('pi_test_deja_att', 'order');

        self::assertSame(['re_att', RefundStatus::Pending], [$remboursement->id, $remboursement->status]);
    }

    // --- Pagination de la liste des remboursements (tous les remboursements, au-delà de 100) ---------------------

    /**
     * Page de liste de remboursements.
     *
     * @param list<array{string, string, int}> $remboursements [id, statut, montant]
     */
    private function page(array $remboursements, bool $suite): array
    {
        $data = array_map(static fn (array $r): array => ['id' => $r[0], 'object' => 'refund', 'status' => $r[1], 'amount' => $r[2]], $remboursements);

        return [(string) json_encode(['object' => 'list', 'url' => '/v1/refunds', 'has_more' => $suite, 'data' => $data]), 200];
    }

    /** @return list<array{string, string, int}> `$n` remboursements `re_{prefixe}_{i}` */
    private static function serie(string $prefixe, int $n, string $statut, int $montant): array
    {
        $serie = [];
        for ($i = 1; $i <= $n; ++$i) {
            $serie[] = ['re_'.$prefixe.'_'.$i, $statut, $montant];
        }

        return $serie;
    }

    private function intentionDePaiement(int $encaisse = 10000): array
    {
        return [(string) json_encode(['id' => 'pi_test_pages', 'object' => 'payment_intent', 'amount_received' => $encaisse]), 200];
    }

    /** @return list<array<string, mixed>> appels de liste des remboursements */
    private function appelsDeListe(): array
    {
        return array_values(array_filter($this->appels, static fn (array $a): bool => str_ends_with((string) parse_url($a['url'], \PHP_URL_PATH), '/v1/refunds') && 'get' === $a['method']));
    }

    public function testLesSuccesRepartisSurPlusieursPagesCouvrentLeMontant(): void
    {
        $api = $this->api();
        // 250 remboursements réussis de 40 : 4000 + 4000 + 2000 = 10000 ; la première page seule ne couvrirait pas.
        $this->reponses[] = $this->page(self::serie('a', 100, 'succeeded', 40), true);
        $this->reponses[] = $this->page(self::serie('b', 100, 'succeeded', 40), true);
        $this->reponses[] = $this->page(self::serie('c', 50, 'succeeded', 40), false);
        $this->reponses[] = $this->intentionDePaiement();

        $etat = $api->retrieveRefundState('pi_test_pages');

        self::assertSame(RefundStatus::Succeeded, $etat->status, 'Les succeeded des pages 2 et 3 sont agrégés.');
        $listes = $this->appelsDeListe();
        self::assertCount(3, $listes);
        self::assertSame(['payment_intent' => 'pi_test_pages', 'limit' => 100], $listes[0]['params']);
        self::assertSame('re_a_100', $listes[1]['params']['starting_after'], 'Page suivante après le dernier élément lu.');
        self::assertSame('re_b_100', $listes[2]['params']['starting_after']);
    }

    /** @return iterable<string, array{string, RefundStatus}> */
    public static function enCoursEnPageSuivante(): iterable
    {
        yield 'pending en page 2' => ['pending', RefundStatus::Pending];
        yield 'requires_action en page 2' => ['requires_action', RefundStatus::RequiresAction];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('enCoursEnPageSuivante')]
    public function testUnRemboursementEnCoursDUnePageSuivanteEmpecheLaFinalisation(string $statut, RefundStatus $attendu): void
    {
        $api = $this->api();
        // Page 1 : 100 succeeded de 60 (6000) ; page 2 : 30 succeeded de 100 (3000) + un remboursement en cours de 1000.
        $this->reponses[] = $this->page(self::serie('a', 100, 'succeeded', 60), true);
        $this->reponses[] = $this->page([...self::serie('b', 30, 'succeeded', 100), ['re_en_cours', $statut, 1000]], false);
        $this->reponses[] = $this->intentionDePaiement();

        $etat = $api->retrieveRefundState('pi_test_pages');

        self::assertSame(['re_en_cours', $attendu], [$etat->id, $etat->status], '9000 réussis seulement : l\'état en cours de la page 2 est conservé.');
    }

    public function testRequiresActionDeLaTroisiemePagePrimeSurPendingDeLaDeuxieme(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->page(self::serie('a', 100, 'succeeded', 30), true);
        $this->reponses[] = $this->page(self::serie('b', 100, 'pending', 20), true);
        $this->reponses[] = $this->page([['re_action', 'requires_action', 5000]], false);
        $this->reponses[] = $this->intentionDePaiement();

        $etat = $api->retrieveRefundState('pi_test_pages');

        self::assertSame(['re_action', RefundStatus::RequiresAction], [$etat->id, $etat->status]);
    }

    public function testLeControleAvantCreationLitAussiLesPagesSuivantes(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->page(self::serie('a', 100, 'succeeded', 50), true);
        $this->reponses[] = $this->page(self::serie('b', 100, 'succeeded', 50), false);
        $this->reponses[] = $this->intentionDePaiement();

        $remboursement = $api->refundPaymentIntent('pi_test_pages', 'order');

        self::assertSame(RefundStatus::Succeeded, $remboursement->status, '10000 couverts sur deux pages : aucun nouveau remboursement.');
        self::assertCount(3, $this->appels, 'Deux pages et l\'intention de paiement, aucune création.');
    }

    public function testUnElementRepeteDUnePageALAutreNEstCompteQuUneFois(): void
    {
        $api = $this->api();
        $page1 = self::serie('a', 100, 'succeeded', 60);
        // Page 2 : 70 doublons de la page 1 et un seul nouveau remboursement. Compter les doublons donnerait 10300.
        $this->reponses[] = $this->page($page1, true);
        $this->reponses[] = $this->page([...\array_slice($page1, 30), ['re_nouveau', 'succeeded', 100]], false);
        $this->reponses[] = $this->intentionDePaiement();

        $etat = $api->retrieveRefundState('pi_test_pages');

        self::assertSame(RefundStatus::Failed, $etat->status, '6100 réussis distincts seulement : pas de succès.');
    }

    public function testUnePageSansNouvelElementAvecHasMoreArreteLaLectureEnErreur(): void
    {
        $api = $this->api();
        $page = self::serie('a', 100, 'succeeded', 100);
        $this->reponses[] = $this->page($page, true);
        $this->reponses[] = $this->page($page, true);
        $this->reponses[] = $this->page($page, true);

        try {
            $api->retrieveRefundState('pi_test_pages');
            self::fail('Une StripeApiException était attendue.');
        } catch (StripeApiException $e) {
            self::assertSame('refund_list_inconsistent', $e->errorCode);
            self::assertTrue($e->transient, 'Réessayé au passage suivant.');
        }

        self::assertCount(2, $this->appels, 'Arrêt dès la page sans nouvel élément : aucune boucle infinie.');
    }

    public function testUnePageVideAvecHasMoreArreteLaLectureEnErreur(): void
    {
        $api = $this->api();
        $this->reponses[] = $this->page([], true);

        $this->expectException(StripeApiException::class);

        $api->retrieveRefundState('pi_test_pages');
    }

    public function testLeNombreDePagesEstPlafonne(): void
    {
        $api = $this->api();
        for ($i = 1; $i <= 100; ++$i) {
            $this->reponses[] = $this->page([['re_p'.$i, 'pending', 1]], true);
        }

        try {
            $api->retrieveRefundState('pi_test_pages');
            self::fail('Une StripeApiException était attendue.');
        } catch (StripeApiException $e) {
            self::assertSame('refund_list_too_long', $e->errorCode);
        }

        self::assertCount(100, $this->appels, 'Aucune page lue au-delà du plafond.');
    }
}
