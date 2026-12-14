<?php

declare(strict_types=1);

namespace App\Tests\Payment\Stripe;

use App\Entity\Order;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\PaymentFailureReason;
use App\Payment\PaymentOrderNotPendingException;
use App\Payment\PaymentProvider;
use App\Payment\PaymentRefundException;
use App\Payment\PaymentUnavailableException;
use App\Payment\Stripe\StripeCheckoutSessionFactory;
use App\Payment\Stripe\StripeConfigurationException;
use App\Payment\Stripe\StripeInstance;
use App\Payment\Stripe\StripePaymentGateway;
use App\Routing\PublicUrlGenerator;
use App\Service\Order\OrderPaymentDeadline;
use App\Tests\Support\InMemoryStripeApi;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\AbstractLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * `StripePaymentGateway` avec l'API en mémoire (aucun réseau), la base réelle et une horloge figée (ADR 0010, §10).
 */
final class StripePaymentGatewayTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private InMemoryStripeApi $api;

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $journal = [];

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function commande(string $locale = 'fr'): Order
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true, 'priceInCents' => 1999, 'name' => 'Archet']);

        return OrderFactory::createOne(['locale' => $locale, 'lines' => [[$produit, 2]]]);
    }

    private function sessionEnBase(Order $order): ?string
    {
        $valeur = $this->em()->getConnection()->fetchOne('SELECT stripe_checkout_session_id FROM orders WHERE id = ?', [$order->getId()->toBinary()]);

        return false === $valeur ? null : $valeur;
    }

    /** Passerelle câblée à la main : horloge figée `$secondes` après la création de la commande. */
    private function passerelle(Order $order, int $secondes = 0, string $ttl = 'PT24H', ?string $localeRequete = null): StripePaymentGateway
    {
        $clock = new MockClock($order->getCreatedAt()->modify(sprintf('+%d seconds', $secondes)));
        $deadline = new OrderPaymentDeadline($clock, $ttl);
        $urls = new PublicUrlGenerator(self::getContainer()->get('router'), 'https://boutique.test');
        $pile = new RequestStack();
        if (null !== $localeRequete) {
            $requete = Request::create('/');
            $requete->setLocale($localeRequete);
            $pile->push($requete);
        }

        $this->api = new InMemoryStripeApi();
        $this->journal = [];
        $journal = &$this->journal;
        $logger = new class($journal) extends AbstractLogger {
            /** @param list<array{level: string, message: string, context: array<string, mixed>}> $records */
            public function __construct(private array &$records)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => (string) $level, 'message' => (string) $message, 'context' => $context];
            }
        };

        return new StripePaymentGateway($this->api, new StripeCheckoutSessionFactory($clock, $deadline, $urls, new StripeInstance('instance-test', 'https://boutique.test')), $deadline, $this->em(), $pile, $logger, $clock);
    }

    /** La session attachée n'a plus que `$secondes` de validité (horloge des tests : création de la commande) : non réutilisable. */
    private function sessionPresqueExpiree(Order $order, int $secondes = 60): void
    {
        $this->em()->getConnection()->executeStatement(
            'UPDATE orders SET stripe_checkout_expires_at = ? WHERE id = ?',
            [$order->getCreatedAt()->modify(sprintf('+%d seconds', $secondes))->format('Y-m-d H:i:s'), $order->getId()->toBinary()],
        );
    }

    public function testLaPasserelleSeNommeStripe(): void
    {
        self::assertSame(PaymentProvider::Stripe, $this->passerelle($this->commande())->provider());
    }

    public function testInitiateCreeUneSessionEtLEnregistreSurLaCommande(): void
    {
        $order = $this->commande('nl');
        $passerelle = $this->passerelle($order, 0, 'PT24H', 'es');

        $url = $passerelle->initiate($order);

        self::assertCount(1, $this->api->createdSessions, 'Une seule session doit être créée.');
        self::assertSame('https://checkout.stripe.com/c/pay/cs_test_000000000001', $url);
        self::assertSame('cs_test_000000000001', $this->sessionEnBase($order), 'La session doit être enregistrée sur la commande en base.');
        $requete = $this->api->createdSessions[0];
        self::assertSame($order->getId()->toRfc4122(), $requete->orderId, 'client_reference_id et métadonnée portent l\'UUID de la commande.');
        self::assertSame($order->getCustomer()->getEmail(), $requete->customerEmail);
        self::assertSame('nl', $requete->locale, 'La langue de Checkout est celle de la commande.');
        self::assertSame('https://boutique.test/es/pedido/'.$order->getId()->toRfc4122().'?payment=return', $requete->successUrl, 'URL absolue dans la langue de la requête.');
        self::assertSame('https://boutique.test/es/pedido/'.$order->getId()->toRfc4122().'?payment=cancelled', $requete->cancelUrl);
        self::assertSame($order->getTotalInCents(), $requete->totalInCents(), 'Σ des lignes = total de la commande, en centimes entiers.');
        self::assertSame([], $this->api->expiredSessions, 'Aucune session précédente à expirer.');
    }

    public function testSansRequeteLaLangueDeLaCommandeEstUtilisee(): void
    {
        $order = $this->commande('en');

        $this->passerelle($order)->initiate($order);

        self::assertStringContainsString('/en/order/', $this->api->createdSessions[0]->successUrl);
    }

    public function testExpirationDeLaSessionEgaleEcheanceMoinsQuinzeMinutes(): void
    {
        $order = $this->commande();

        $this->passerelle($order, 600, 'PT2H')->initiate($order);

        self::assertSame($order->getCreatedAt()->getTimestamp() + 7200 - 900, $this->api->createdSessions[0]->expiresAt);
    }

    public function testExpirationPlafonneAVingtQuatreHeuresDepuisMaintenant(): void
    {
        $order = $this->commande();

        $this->passerelle($order, 3600, 'P3D')->initiate($order);

        self::assertSame($order->getCreatedAt()->getTimestamp() + 3600 + 86400, $this->api->createdSessions[0]->expiresAt);
    }

    public function testRefusSousTrenteEtUneMinutesSansAucuneSession(): void
    {
        $order = $this->commande();
        // TTL 1 h, 30 min écoulées : expiration = maintenant + 15 min < 31 min.
        $passerelle = $this->passerelle($order, 1800, 'PT1H');

        try {
            $passerelle->initiate($order);
            self::fail('Une PaymentUnavailableException était attendue.');
        } catch (PaymentUnavailableException $e) {
            self::assertSame(PaymentFailureReason::TooLate, $e->reason);
        }

        self::assertSame([], $this->api->createdSessions);
        self::assertNull($this->sessionEnBase($order));
    }

    public function testErreurDeConfigurationSiLeDelaiDeLaCommandeEstInferieurAUneHeure(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order, 0, 'PT59M');

        $this->expectException(StripeConfigurationException::class);
        $this->expectExceptionMessage('Avec APP_PAYMENT_GATEWAY=stripe, ORDER_PAYMENT_TTL doit valoir au moins PT1H.');

        try {
            $passerelle->initiate($order);
        } finally {
            self::assertSame([], $this->api->createdSessions, 'Aucun appel à Stripe avec une configuration invalide.');
        }
    }

    public function testUneErreurDeConfigurationEstUneLogicExceptionDoncUneErreur500Explicite(): void
    {
        self::assertTrue((new \ReflectionClass(StripeConfigurationException::class))->isSubclassOf(\LogicException::class));
    }

    public function testPlafondDePaiementStripeRefuseSansSession(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true, 'priceInCents' => StripePaymentGateway::MAX_AMOUNT_IN_CENTS + 1]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 1]]]);
        $passerelle = $this->passerelle($order);

        try {
            $passerelle->initiate($order);
            self::fail('Une PaymentUnavailableException était attendue.');
        } catch (PaymentUnavailableException $e) {
            self::assertSame(PaymentFailureReason::AmountTooHigh, $e->reason);
        }

        self::assertSame([], $this->api->createdSessions);
    }

    public function testUneSessionEncoreValideEstReutiliseeSansAppelAStripe(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $premiere = $passerelle->initiate($order);

        $seconde = $passerelle->initiate($order);

        self::assertSame($premiere, $seconde, 'La session faisant autorité est réutilisée (STRIPE-SESSION-RACE-003).');
        self::assertCount(1, $this->api->createdSessions, 'Aucune nouvelle session.');
        self::assertSame([], $this->api->expiredSessions, 'Aucune URL déjà renvoyée n\'est expirée.');
    }

    public function testLaSessionPrecedenteProcheDeSonExpirationEstRemplaceeEtExpiree(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $passerelle->initiate($order);
        $premiere = $this->sessionEnBase($order);
        $this->sessionPresqueExpiree($order, StripePaymentGateway::MIN_REUSE_REMAINING_SECONDS - 1);

        $passerelle->initiate($order);

        self::assertSame([$premiere], $this->api->expiredSessions, 'La session précédente doit être expirée.');
        self::assertCount(2, $this->api->createdSessions);
        self::assertSame('cs_test_000000000002', $this->sessionEnBase($order), 'La dernière session remplace la précédente.');
    }

    public function testLaSessionPorteLIdentifiantDInstance(): void
    {
        $order = $this->commande();

        $this->passerelle($order)->initiate($order);

        self::assertSame('instance-test', $this->api->createdSessions[0]->instance, 'Métadonnée app_instance (P1).');
    }

    public function testUneSessionAttacheeParUnDemarrageConcurrentEstExpireeEtNonPerdue(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $em = $this->em();
        // Pendant l'appel réseau de création, un autre démarrage attache sa propre session à la commande.
        $this->api->afterCreate = static function () use ($em, $order): void {
            $em->getConnection()->executeStatement("UPDATE orders SET stripe_checkout_session_id = 'cs_test_concurrente' WHERE id = ?", [$order->getId()->toBinary()]);
        };

        $passerelle->initiate($order);

        self::assertSame(['cs_test_concurrente'], $this->api->expiredSessions, 'La session attachée entre-temps serait orpheline : elle doit être expirée (P5).');
        self::assertSame('cs_test_000000000001', $this->sessionEnBase($order));
    }

    public function testLaSessionPrecedenteEstLueSousVerrouEtLaMemeNEstPasExpireeDeuxFois(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $passerelle->initiate($order);
        $this->sessionPresqueExpiree($order);

        $passerelle->initiate($order);

        self::assertSame(['cs_test_000000000001'], $this->api->expiredSessions, 'Une seule expiration : la session remplacée n\'est pas expirée une seconde fois à l\'attache.');
    }

    public function testEchecDeLExpirationPrecedenteNeBloquePasLaNouvelleSession(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $passerelle->initiate($order);

        foreach (['failNextWithTransient', 'failNextWithDefinitive', 'failNextWithConfiguration'] as $panne) {
            $this->sessionPresqueExpiree($order);
            $this->api->$panne('expireCheckoutSession');
            $url = $passerelle->initiate($order);

            self::assertStringStartsWith('https://checkout.stripe.com/', $url, 'Avec '.$panne.', le paiement doit pouvoir démarrer.');
        }

        self::assertCount(4, $this->api->createdSessions);
        self::assertSame('cs_test_000000000004', $this->sessionEnBase($order));
    }

    public function testUneUrlHorsDeCheckoutStripeEstRefuseeEtLaSessionExpiree(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $this->api->checkoutUrlPrefix = 'https://pirate.example/c/pay/';

        try {
            $passerelle->initiate($order);
            self::fail('Une PaymentUnavailableException était attendue.');
        } catch (PaymentUnavailableException $e) {
            self::assertSame(PaymentFailureReason::ProviderUnavailable, $e->reason);
        }

        self::assertSame(['cs_test_000000000001'], $this->api->expiredSessions, 'La session créée doit être expirée au mieux.');
        self::assertNull($this->sessionEnBase($order), 'Aucune redirection ouverte, rien d\'enregistré.');
    }

    public function testUneUrlAvecUnFauxDomaineProcheEstRefusee(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $this->api->checkoutUrlPrefix = 'https://checkout.stripe.com.pirate.example/';

        $this->expectException(PaymentUnavailableException::class);

        $passerelle->initiate($order);
    }

    public function testUneErreurDeCreationDonneProviderUnavailableEtUnJournalSansDonneePersonnelle(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $this->api->failNextWithTransient('createCheckoutSession');

        try {
            $passerelle->initiate($order);
            self::fail('Une PaymentUnavailableException était attendue.');
        } catch (PaymentUnavailableException $e) {
            self::assertSame(PaymentFailureReason::ProviderUnavailable, $e->reason);
        }

        self::assertNull($this->sessionEnBase($order));
        self::assertCount(1, $this->journal);
        self::assertSame('warning', $this->journal[0]['level']);
        self::assertSame(['order', 'code'], array_keys($this->journal[0]['context']), 'Contexte limité à l\'UUID de commande et au code d\'erreur.');
        self::assertStringNotContainsString($order->getCustomer()->getEmail(), json_encode($this->journal, \JSON_THROW_ON_ERROR));
    }

    public function testCommandeDevenueNonPayableEntreTempsExpireLaSessionEtLeSignale(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        // Un paiement concurrent a annulé la commande pendant l'appel à Stripe ; la copie en mémoire est périmée.
        $this->em()->getConnection()->executeStatement("UPDATE orders SET status = 'cancelled' WHERE id = ?", [$order->getId()->toBinary()]);

        $this->expectException(PaymentOrderNotPendingException::class);

        try {
            $passerelle->initiate($order);
        } finally {
            self::assertSame(['cs_test_000000000001'], $this->api->expiredSessions, 'La nouvelle session doit être expirée au mieux.');
            self::assertNull($this->sessionEnBase($order), 'La session ne doit pas être attachée à une commande annulée.');
        }
    }

    public function testRefundTransmetLIntentionDePaiementEtRenvoieLaReference(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $order->recordPayment(PaymentProvider::Stripe, 'pi_test_remb');

        $reference = $passerelle->refund($order)->reference;

        self::assertStringStartsWith('re_test_', $reference);
        self::assertSame([['paymentIntent' => 'pi_test_remb', 'orderId' => $order->getId()->toRfc4122(), 'idempotencyKey' => 'refund-pi_test_remb']], $this->api->refunds);
        self::assertSame($reference, $passerelle->refund($order)->reference, 'Même paiement : même remboursement (clé d\'idempotence).');
    }

    public function testRefundSansReferenceDePaiementEstRefuse(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);

        try {
            $passerelle->refund($order);
            self::fail('Une PaymentRefundException était attendue.');
        } catch (PaymentRefundException $e) {
            self::assertSame('missing_payment_reference', $e->errorCode);
        }

        self::assertSame([], $this->api->refunds);
    }

    public function testRefundTraduitLesErreursDeStripeEnCodesCourts(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $order->recordPayment(PaymentProvider::Stripe, 'pi_test_err');

        $cas = [
            'transitoire' => [fn () => $this->api->failNextWithTransient('refundPaymentIntent'), 'api_connection_error', true],
            'définitive' => [fn () => $this->api->failNextWithDefinitive('refundPaymentIntent', 'charge_disputed'), 'charge_disputed', false],
            'configuration' => [fn () => $this->api->failNextWithConfiguration('refundPaymentIntent'), 'configuration', false],
        ];
        foreach ($cas as $nom => [$programmer, $code, $transitoire]) {
            $programmer();
            try {
                $passerelle->refund($order);
                self::fail('Une PaymentRefundException était attendue ('.$nom.').');
            } catch (PaymentRefundException $e) {
                self::assertSame($code, $e->errorCode, $nom);
                self::assertSame($transitoire, $e->transient, $nom);
                self::assertNull($e->getPrevious(), 'Aucune exception du SDK ne doit être propagée.');
            }
        }

        self::assertSame([], $this->api->refunds);
    }

    public function testAbandonExpireLaSessionEnCoursAuMieux(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);

        $passerelle->abandon($order);
        self::assertSame([], $this->api->expiredSessions, 'Sans session ouverte, rien à expirer.');

        $passerelle->initiate($order);
        $passerelle->abandon($order);
        self::assertSame(['cs_test_000000000001'], $this->api->expiredSessions);

        $this->api->failNextWithTransient('expireCheckoutSession');
        $passerelle->abandon($order);
        $this->api->failNextWithConfiguration('expireCheckoutSession');
        $passerelle->abandon($order);
        self::assertSame(['cs_test_000000000001'], $this->api->expiredSessions, 'Les échecs sont avalés (aucune exception).');
    }

    /**
     * STRIPE-TXN-NETWORK-002 : chaque appel à Stripe (création, expiration de la précédente, de la session perdante,
     * d'une commande devenue non payable, abandon) a lieu hors transaction, donc hors du verrou pessimiste.
     */
    public function testAucunAppelReseauNALieuSousTransactionNiVerrou(): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $connexion = $this->em()->getConnection();
        $appels = [];
        $this->api->beforeNetworkCall = static function (string $methode) use ($connexion, &$appels): void {
            $appels[] = [$methode, $connexion->isTransactionActive()];
        };

        // Création, puis remplacement d'une session proche de son expiration (création + expiration de la précédente).
        $passerelle->initiate($order);
        $this->sessionPresqueExpiree($order);
        $passerelle->initiate($order);
        // Démarrage concurrent gagnant : la session perdante est expirée.
        $this->sessionPresqueExpiree($order);
        $concurrent = $this->passerelle($order);
        $this->api->beforeNetworkCall = static function (string $methode) use ($connexion, &$appels): void {
            $appels[] = [$methode, $connexion->isTransactionActive()];
        };
        $imbrique = false;
        $this->api->afterCreate = static function () use (&$imbrique, $concurrent, $order): void {
            if (!$imbrique) {
                $imbrique = true;
                $concurrent->initiate($order);
            }
        };
        $concurrent->initiate($order);
        $this->api->afterCreate = null;
        // Abandon, puis commande devenue non payable pendant la création.
        $concurrent->abandon($order);
        $connexion->executeStatement("UPDATE orders SET status = 'cancelled' WHERE id = ?", [$order->getId()->toBinary()]);
        try {
            $concurrent->initiate($order);
        } catch (PaymentOrderNotPendingException) {
        }

        $methodes = array_unique(array_column($appels, 0));
        sort($methodes);
        self::assertSame(['createCheckoutSession', 'expireCheckoutSession'], $methodes, 'Les deux appels réseau doivent avoir été exercés.');
        self::assertGreaterThanOrEqual(7, \count($appels));
        foreach ($appels as [$methode, $sousTransaction]) {
            self::assertFalse($sousTransaction, $methode.' ne doit jamais être appelé dans une transaction (verrou pessimiste).');
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function sessionsPrecedentes(): iterable
    {
        yield 'sans session précédente' => [false];
        yield 'avec une session précédente proche de son expiration' => [true];
    }

    /**
     * STRIPE-SESSION-RACE-003 : deux démarrages concurrents (le second pendant l'appel réseau du premier) renvoient
     * tous deux l'URL d'une session encore valide, celle qui fait autorité ; seule la session perdante est expirée.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('sessionsPrecedentes')]
    public function testDeuxDemarragesConcurrentsRenvoientDesUrlsEncoreValides(bool $precedente): void
    {
        $order = $this->commande();
        $passerelle = $this->passerelle($order);
        $ancienne = null;
        if ($precedente) {
            $passerelle->initiate($order);
            $ancienne = $this->sessionEnBase($order);
            $this->sessionPresqueExpiree($order);
        }

        $urlConcurrente = null;
        $imbrique = false;
        $this->api->afterCreate = static function () use (&$imbrique, &$urlConcurrente, $passerelle, $order): void {
            if (!$imbrique) {
                $imbrique = true;
                $urlConcurrente = $passerelle->initiate($order);
            }
        };

        $url = $passerelle->initiate($order);

        self::assertNotNull($urlConcurrente);
        $autorite = $this->sessionEnBase($order);
        self::assertNotNull($autorite);
        self::assertSame('https://checkout.stripe.com/c/pay/'.$autorite, $url, 'Première requête : URL de la session faisant autorité.');
        self::assertSame($url, $urlConcurrente, 'Seconde requête : même session valide.');
        self::assertNotContains($autorite, $this->api->expiredSessions, 'La session renvoyée aux deux requêtes n\'est jamais expirée.');
        $creees = $precedente ? 3 : 2;
        self::assertCount($creees, $this->api->createdSessions);
        $perdante = 'cs_test_'.str_pad((string) ($precedente ? 2 : 1), 12, '0', \STR_PAD_LEFT);
        self::assertSame(array_values(array_filter([$ancienne, $perdante])), $this->api->expiredSessions, 'Seules la session perdante (et l\'ancienne, proche de son expiration) sont expirées.');
        self::assertSame($url, $passerelle->initiate($order), 'Un démarrage ultérieur réutilise la même URL.');
    }
}
