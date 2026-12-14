<?php

declare(strict_types=1);

namespace App\Tests\Webhook;

use App\Entity\Order;
use App\Entity\Product;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Payment\Stripe\StripeApi;
use App\Service\Order\ExpiredOrderCanceller;
use App\Tests\Support\InMemoryStripeApi;
use App\Tests\Support\StripeWebhookTrait;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mime\Email;
use Symfony\Component\Uid\UuidV7;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Webhook Stripe de bout en bout (ADR 0010, §7 et §8) : POST `/webhook/stripe` signé localement, transport Messenger
 * `sync` en test, API Stripe en mémoire. Complète `StripeWebhookSmokeTest` (paiement appliqué une fois, montant
 * incohérent, signature invalide) sans le répéter. Aucun appel réseau.
 */
final class StripeWebhookTest extends WebTestCase
{
    use Factories;
    use ResetDatabase;
    use StripeWebhookTrait;

    private KernelBrowser $client;

    private TestHandler $journalDuTest;

    /** @var list<Email> emails réellement envoyés (non mis en file), cumulés sur toutes les requêtes du test */
    private array $courriels = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Le même conteneur (donc la même API en mémoire) sert toutes les requêtes du test : compteurs cumulés.
        $this->client->disableReboot();
        $this->journalDuTest = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($this->journalDuTest);
        // Le collecteur d'emails de Symfony est remis à zéro à chaque requête : on cumule soi-même.
        self::getContainer()->get('event_dispatcher')->addListener(MessageEvent::class, function (MessageEvent $evenement): void {
            $message = $evenement->getMessage();
            if (!$evenement->isQueued() && $message instanceof Email) {
                $this->courriels[] = $message;
            }
        });
    }

    private function journalContient(string $niveau, string $fragment): bool
    {
        return $this->journalDuTest->hasRecordThatContains($fragment, Level::fromName(ucfirst($niveau)));
    }

    private function sqlExec(string $requete, array $parametres = []): void
    {
        self::getContainer()->get('doctrine')->getConnection()->executeStatement($requete, $parametres);
    }

    private function api(): InMemoryStripeApi
    {
        $api = self::getContainer()->get(StripeApi::class);
        self::assertInstanceOf(InMemoryStripeApi::class, $api);

        return $api;
    }

    private function sql(string $requete, array $parametres = []): mixed
    {
        $valeur = self::getContainer()->get('doctrine')->getConnection()->fetchOne($requete, $parametres);

        return false === $valeur ? null : $valeur;
    }

    private function statut(Order $order): string
    {
        return (string) $this->sql('SELECT status FROM orders WHERE id = ?', [$order->getId()->toBinary()]);
    }

    private function stock(Product $produit): int
    {
        return (int) $this->sql('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    private function issue(string $eventId): ?string
    {
        return $this->sql('SELECT outcome FROM stripe_processed_events WHERE event_id = ?', [$eventId]);
    }

    private function motif(string $eventId): ?string
    {
        return $this->sql('SELECT refund_reason FROM stripe_processed_events WHERE event_id = ?', [$eventId]);
    }

    private function nombreEvenements(): int
    {
        return (int) $this->sql('SELECT COUNT(*) FROM stripe_processed_events');
    }

    /** @return array{Order, Product} commande en attente de 2 × 1999 centimes, stock 10 */
    private function commande(string $locale = 'fr', array $options = []): array
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true, 'priceInCents' => 1999]);

        return [OrderFactory::createOne($options + ['locale' => $locale, 'lines' => [[$produit, 2]]]), $produit];
    }

    private function envoyer(string $eventId, Order|string $order, ?int $montant = null, string $paymentIntent = 'pi_test_1', array $session = [], array $evenement = []): void
    {
        $uuid = $order instanceof Order ? $order->getId()->toRfc4122() : $order;
        $montant ??= $order instanceof Order ? $order->getTotalInCents() : 0;
        $this->envoyerWebhook($this->client, $this->evenementPaiement($eventId, $uuid, $montant, $paymentIntent, $session, $evenement));
    }

    private function sujets(): array
    {
        return array_map(static fn (Email $m): string => (string) $m->getSubject(), $this->courriels);
    }

    private function sujet(string $cle, string $locale): string
    {
        return self::getContainer()->get(TranslatorInterface::class)->trans($cle, [], null, $locale);
    }

    public function testPaiementAppliqueAvecTousSesEffetsEtEmailDansLaLangueDeLaCommande(): void
    {
        [$order, $produit] = $this->commande('nl');

        $this->envoyer('evt_ok', $order, paymentIntent: 'pi_test_ok');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('paid', $this->statut($order));
        self::assertSame(8, $this->stock($produit), 'Le stock doit passer de 10 à 8.');
        self::assertNotNull($this->sql('SELECT paid_at FROM orders WHERE id = ?', [$order->getId()->toBinary()]));
        self::assertSame('stripe', $this->sql('SELECT payment_provider FROM orders WHERE id = ?', [$order->getId()->toBinary()]));
        self::assertSame('pi_test_ok', $this->sql('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]));
        self::assertSame('applied', $this->issue('evt_ok'));
        self::assertSame([], $this->api()->refunds, 'Un paiement appliqué n\'est jamais remboursé.');
        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailAddressContains($email, 'to', $order->getCustomer()->getEmail());
        self::assertEmailSubjectContains($email, $this->sujet('email.confirmation.subject', 'nl'));
        self::assertNotSame('email.confirmation.subject', $this->sujet('email.confirmation.subject', 'nl'));
    }

    public function testSecondEvenementPourLeMemePaymentIntentEstIgnoreSansRemboursement(): void
    {
        [$order, $produit] = $this->commande();
        $this->envoyer('evt_premier', $order, paymentIntent: 'pi_test_meme');
        self::assertSame('applied', $this->issue('evt_premier'));

        $this->envoyer('evt_second', $order, paymentIntent: 'pi_test_meme', session: ['id' => 'cs_test_autre']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('ignored', $this->issue('evt_second'));
        self::assertSame([], $this->api()->refunds, 'Le même paiement déjà appliqué ne doit jamais être remboursé.');
        self::assertSame('paid', $this->statut($order));
        self::assertSame(8, $this->stock($produit), 'Pas de double décrément.');
        self::assertCount(1, $this->courriels, 'Pas de second email de confirmation.');
    }

    public function testEvenementEnModeProductionEstIgnoreSansRienToucher(): void
    {
        [$order, $produit] = $this->commande();

        $this->envoyer('evt_live', $order, evenement: ['livemode' => true]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('ignored', $this->issue('evt_live'));
        self::assertSame('pending_payment', $this->statut($order));
        self::assertSame(10, $this->stock($produit));
        self::assertSame([], $this->api()->refunds, 'Jamais de remboursement en production depuis ce code.');
        self::assertEmailCount(0);
    }

    public function testSessionSansMetadonneeDeCommandeEstIgnoree(): void
    {
        [$order] = $this->commande();

        $this->envoyer('evt_sans_meta', $order, session: ['metadata' => []]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('ignored', $this->issue('evt_sans_meta'));
        self::assertSame('pending_payment', $this->statut($order));
        self::assertSame([], $this->api()->refunds);
        self::assertEmailCount(0);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function sessionsNonPayees(): iterable
    {
        yield 'paiement non réglé' => [['payment_status' => 'unpaid']];
        yield 'paiement différé' => [['payment_status' => 'no_payment_required']];
        yield 'mode abonnement' => [['mode' => 'subscription']];
        yield 'sans intention de paiement' => [['payment_intent' => null]];
    }

    /** @param array<string, mixed> $session */
    #[DataProvider('sessionsNonPayees')]
    public function testSessionNonPayeeOuIncompleteEstIgnoree(array $session): void
    {
        [$order, $produit] = $this->commande();

        $this->envoyer('evt_non_paye', $order, session: $session);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('ignored', $this->issue('evt_non_paye'));
        self::assertSame('pending_payment', $this->statut($order));
        self::assertSame(10, $this->stock($produit));
        self::assertSame([], $this->api()->refunds, 'Rien n\'a été encaissé : rien à rembourser.');
        self::assertEmailCount(0);
    }

    /** @return iterable<string, array{int, string}> écart de montant, devise */
    public static function montantsOuDevisesIncoherents(): iterable
    {
        yield 'montant supérieur d\'un centime' => [1, 'eur'];
        yield 'montant inférieur d\'un centime' => [-1, 'eur'];
        yield 'devise différente' => [0, 'usd'];
    }

    #[DataProvider('montantsOuDevisesIncoherents')]
    public function testMontantOuDeviseIncoherentEstRembourseSansAppliquerLePaiement(int $ecart, string $devise): void
    {
        [$order, $produit] = $this->commande('es');

        $this->envoyer('evt_incoherent', $order, $order->getTotalInCents() + $ecart, 'pi_test_inc', ['currency' => $devise]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('refunded', $this->issue('evt_incoherent'));
        self::assertSame('amount_mismatch', $this->motif('evt_incoherent'));
        self::assertSame('pending_payment', $this->statut($order));
        self::assertSame(10, $this->stock($produit));
        self::assertCount(1, $this->api()->refunds);
        self::assertSame('pi_test_inc', $this->api()->refunds[0]['paymentIntent']);
        self::assertSame($order->getId()->toRfc4122(), $this->api()->refunds[0]['orderId']);
        self::assertContains($this->sujet('email.payment_refunded.subject', 'es'), $this->sujets(), 'Le client doit être prévenu dans la langue de sa commande.');
    }

    public function testSessionIncoherenteNEstNiRembourseeNiAppliqueeEtResteATraiterManuellement(): void
    {
        [$order, $produit] = $this->commande();
        $autre = (new UuidV7())->toRfc4122();

        // La référence client diffère de la métadonnée : session non fiable, aucune commande de confiance.
        $this->envoyer('evt_ref_diff', $order, session: ['client_reference_id' => $autre]);
        // Métadonnée qui n'est pas un UUID.
        $this->envoyer('evt_pas_uuid', 'pas-un-uuid', 100, 'pi_test_pasuuid', ['client_reference_id' => 'pas-un-uuid']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('manual_review', $this->issue('evt_ref_diff'));
        self::assertSame('amount_mismatch', $this->motif('evt_ref_diff'));
        self::assertSame('manual_review', $this->issue('evt_pas_uuid'));
        self::assertSame('pending_payment', $this->statut($order));
        self::assertSame(10, $this->stock($produit));
        self::assertSame([], $this->api()->refunds, 'Aucun remboursement automatique sans commande de confiance (P1).');
        self::assertEmailCount(0, message: 'Sans commande de confiance, aucun destinataire fiable.');
        self::assertSame([], $this->sujets());
        self::assertTrue($this->journalContient('critical', 'traitement manuel'), 'Un journal critical doit signaler le paiement à traiter à la main.');
    }

    public function testEvenementSansIdentifiantDInstanceOuAvecUneAutreInstanceEstIgnoreSansRemboursement(): void
    {
        [$order, $produit] = $this->commande();

        // Autre instance (autre environnement sur le même compte Stripe de test), puis métadonnée absente.
        $this->envoyer('evt_autre_instance', $order, session: ['metadata' => ['order_id' => $order->getId()->toRfc4122(), 'app_instance' => 'autre-poste']]);
        $this->envoyer('evt_sans_instance', $order, session: ['metadata' => ['order_id' => $order->getId()->toRfc4122()]]);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('ignored', $this->issue('evt_autre_instance'));
        self::assertSame('ignored', $this->issue('evt_sans_instance'));
        self::assertSame('pending_payment', $this->statut($order), 'Une autre instance ne doit pas modifier la commande.');
        self::assertSame(10, $this->stock($produit));
        self::assertSame([], $this->api()->refunds, 'Jamais de remboursement pour un événement d\'une autre instance.');
        self::assertSame([], $this->sujets());
    }

    public function testLaSessionPayeeExpireUneAutreSessionOuverteDeLaCommande(): void
    {
        [$order] = $this->commande();
        $this->sqlExec('UPDATE orders SET stripe_checkout_session_id = ? WHERE id = ?', ['cs_test_ancienne', $order->getId()->toBinary()]);

        $this->envoyer('evt_deux_sessions', $order, session: ['id' => 'cs_test_payee']);

        self::assertSame('applied', $this->issue('evt_deux_sessions'));
        self::assertSame(['cs_test_ancienne'], $this->api()->expiredSessions, 'L\'autre session ouverte doit être expirée au mieux (P5).');
    }

    public function testLaSessionPayeeNExpirePasSaPropreSession(): void
    {
        [$order] = $this->commande();
        $this->sqlExec('UPDATE orders SET stripe_checkout_session_id = ? WHERE id = ?', ['cs_test_payee', $order->getId()->toBinary()]);

        $this->envoyer('evt_meme_session', $order, session: ['id' => 'cs_test_payee']);

        self::assertSame('applied', $this->issue('evt_meme_session'));
        self::assertSame([], $this->api()->expiredSessions);
    }

    public function testCommandeAnnuleeEstRembourseeEtLeClientPrevenu(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::new()->cancelled()->create(['locale' => 'en', 'lines' => [[$produit, 1]]]);

        $this->envoyer('evt_annulee', $order, paymentIntent: 'pi_test_ann');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('refunded', $this->issue('evt_annulee'));
        self::assertSame('order_cancelled', $this->motif('evt_annulee'));
        self::assertSame('cancelled', $this->statut($order), 'La commande ne doit jamais passer en payée.');
        self::assertSame(10, $this->stock($produit));
        self::assertCount(1, $this->api()->refunds);
        self::assertSame([$this->sujet('email.payment_refunded.subject', 'en')], $this->sujets());
    }

    public function testDelaiDepasseEstRembourse(): void
    {
        [$order, $produit] = $this->commande('fr', ['createdAt' => new \DateTimeImmutable('-25 hours')]);

        $this->envoyer('evt_tard', $order, paymentIntent: 'pi_test_tard');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('refunded', $this->issue('evt_tard'));
        self::assertSame('expired', $this->motif('evt_tard'));
        self::assertSame('pending_payment', $this->statut($order), 'L\'annulation reste le travail de la tâche planifiée.');
        self::assertSame(10, $this->stock($produit));
        self::assertCount(1, $this->api()->refunds);
        self::assertCount(1, $this->courriels);
    }

    public function testStockEpuiseEstRembourseEtLaCommandeResteEnAttente(): void
    {
        [$order, $produit] = $this->commande();
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE product SET stock = 1 WHERE id = ?', [$produit->getId()->toBinary()]);

        $this->envoyer('evt_stock', $order);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('refunded', $this->issue('evt_stock'));
        self::assertSame('out_of_stock', $this->motif('evt_stock'));
        self::assertSame('pending_payment', $this->statut($order), 'La commande reste payable jusqu\'à son échéance.');
        self::assertSame(1, $this->stock($produit), 'Le stock ne doit pas bouger, ni devenir négatif.');
        self::assertCount(1, $this->api()->refunds);
    }

    public function testCommandeDejaPayeeParUneAutreSessionEstRemboursee(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10, 'isPublished' => true]);
        $order = OrderFactory::new()->paid()->create(['lines' => [[$produit, 1]]]);
        $referenceAvant = $order->getPaymentReference();
        $stockAvant = $this->stock($produit);

        $this->envoyer('evt_double', $order, paymentIntent: 'pi_test_second_paiement');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('refunded', $this->issue('evt_double'));
        self::assertSame('already_paid', $this->motif('evt_double'));
        self::assertSame('paid', $this->statut($order));
        self::assertSame($referenceAvant, $this->sql('SELECT payment_reference FROM orders WHERE id = ?', [$order->getId()->toBinary()]), 'La référence du premier paiement ne doit pas être écrasée.');
        self::assertSame($stockAvant, $this->stock($produit));
        self::assertSame('pi_test_second_paiement', $this->api()->refunds[0]['paymentIntent']);
        self::assertCount(1, $this->courriels);
    }

    public function testCommandeInconnueNEstPasRembourseeEtResteATraiterManuellement(): void
    {
        $inconnue = (new UuidV7())->toRfc4122();

        $this->envoyer('evt_inconnue', $inconnue, 4200, 'pi_test_inconnue');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('manual_review', $this->issue('evt_inconnue'));
        self::assertSame('order_not_found', $this->motif('evt_inconnue'));
        self::assertNull($this->sql('SELECT order_id FROM stripe_processed_events WHERE event_id = ?', ['evt_inconnue']));
        self::assertSame([], $this->api()->refunds, 'Aucun remboursement automatique pour une commande inconnue (P1).');
        self::assertEmailCount(0, message: 'On ne lit pas l\'email de la session Stripe : aucun destinataire fiable.');
        self::assertTrue($this->journalContient('critical', 'traitement manuel'));

        // Redélivrance : état terminal, rien de plus.
        $this->envoyer('evt_inconnue', $inconnue, 4200, 'pi_test_inconnue');
        self::assertSame(1, $this->nombreEvenements());
        self::assertSame([], $this->api()->refunds);
    }

    public function testPanneTransitoirePuisRedeliveranceDonneUnSeulRemboursementEtUnSeulEmail(): void
    {
        [$order] = $this->commande();
        $this->api()->failNextWithTransient('refundPaymentIntent');

        $this->envoyer('evt_panne', $order, $order->getTotalInCents() + 1, 'pi_test_panne');

        // Avec le transport `sync` de test l'échec remonte (en production, Messenger réessaie) ; rien n'est perdu.
        self::assertResponseStatusCodeSame(500);
        self::assertSame('refund_pending', $this->issue('evt_panne'), 'L\'événement doit rester à rembourser.');
        self::assertSame([], $this->api()->refunds);
        self::assertSame([], $this->courriels, 'Pas d\'email tant que le remboursement n\'a pas abouti.');

        // Redélivrance de Stripe (ou réessai Messenger) : reprise directe au remboursement.
        $this->envoyer('evt_panne', $order, $order->getTotalInCents() + 1, 'pi_test_panne');
        self::assertResponseStatusCodeSame(202);
        self::assertSame('refunded', $this->issue('evt_panne'));
        self::assertCount(1, $this->api()->refunds);
        self::assertSame('refund-pi_test_panne', $this->api()->refunds[0]['idempotencyKey']);
        self::assertCount(1, $this->courriels);

        // Troisième livraison : rien de plus.
        $this->envoyer('evt_panne', $order, $order->getTotalInCents() + 1, 'pi_test_panne');
        self::assertResponseStatusCodeSame(202);
        self::assertCount(1, $this->api()->refunds, 'Un seul remboursement au total.');
        self::assertCount(1, $this->courriels, 'Un seul email au total.');
        self::assertSame(1, $this->nombreEvenements());
    }

    public function testRefusDefinitifMarqueRefundFailedSansReessaiNiEmail(): void
    {
        [$order] = $this->commande();
        $this->api()->failNextWithDefinitive('refundPaymentIntent', 'charge_disputed');

        $this->envoyer('evt_refus', $order, $order->getTotalInCents() + 1, 'pi_test_refus');

        self::assertResponseStatusCodeSame(500, 'Erreur non réessayable remontée : traitement manuel chez Stripe.');
        self::assertSame('refund_failed', $this->issue('evt_refus'));
        self::assertSame([], $this->courriels);
        self::assertSame('pending_payment', $this->statut($order));

        // Une redélivrance de Stripe ne retente pas un remboursement définitivement refusé.
        $this->envoyer('evt_refus', $order, $order->getTotalInCents() + 1, 'pi_test_refus');
        self::assertResponseStatusCodeSame(202);
        self::assertSame('refund_failed', $this->issue('evt_refus'));
        self::assertSame([], $this->api()->refunds);
    }

    public function testDeuxEvenementsPourLeMemePaiementUtilisentLaMemeCleDIdempotence(): void
    {
        [$order] = $this->commande();
        $mauvaisMontant = $order->getTotalInCents() + 1;

        $this->envoyer('evt_a', $order, $mauvaisMontant, 'pi_test_deja');
        $this->envoyer('evt_b', $order, $mauvaisMontant, 'pi_test_deja');

        // Stripe renvoie le remboursement existant (« déjà remboursé » = succès) : même identifiant, deux événements finalisés.
        self::assertCount(2, $this->api()->refunds);
        self::assertSame($this->api()->refunds[0]['idempotencyKey'], $this->api()->refunds[1]['idempotencyKey']);
        self::assertSame('refund-pi_test_deja', $this->api()->refunds[0]['idempotencyKey']);
        $remboursements = array_column(self::getContainer()->get('doctrine')->getConnection()->fetchAllAssociative('SELECT refund_id FROM stripe_processed_events ORDER BY event_id'), 'refund_id');
        self::assertCount(1, array_unique($remboursements), 'Le même remboursement Stripe est lié aux deux événements.');
        self::assertSame('refunded', $this->issue('evt_a'));
        self::assertSame('refunded', $this->issue('evt_b'));
    }

    public function testTypeNonTraiteEstEnregistreIgnoreSansEffet(): void
    {
        [$order] = $this->commande();

        $this->envoyer('evt_expiree', $order, evenement: ['type' => 'checkout.session.expired']);

        self::assertResponseStatusCodeSame(202);
        self::assertSame('ignored', $this->issue('evt_expiree'));
        self::assertSame('pending_payment', $this->statut($order), 'L\'expiration d\'une session ne modifie pas la commande.');
        self::assertSame([], $this->api()->refunds);
    }

    public function testEvenementSigneSansDonneesEstRejeteProprement(): void
    {
        $this->envoyerWebhook($this->client, '{"id":"evt_sans_data","object":"event","type":"checkout.session.completed","livemode":false,"created":1800000000}');
        self::assertResponseStatusCodeSame(406);

        $this->envoyerWebhook($this->client, '{"id":"evt_objet_vide","object":"event","type":"checkout.session.completed","livemode":false,"created":1800000000,"data":{"object":{}}}');
        self::assertResponseStatusCodeSame(406);

        self::assertSame(0, $this->nombreEvenements());
    }

    public function testAucunCookieNiSessionNEstEmisParLeWebhook(): void
    {
        [$order] = $this->commande();
        $cas = [
            'appliqué' => fn () => $this->envoyer('evt_c1', $order),
            'remboursé' => fn () => $this->envoyer('evt_c2', $order, 1, 'pi_test_c2'),
            'ignoré' => fn () => $this->envoyer('evt_c3', $order, evenement: ['livemode' => true]),
            'signature fausse' => fn () => $this->envoyerWebhook($this->client, '{"id":"evt_c4"}', 'whsec_autre_secret'),
        ];

        foreach ($cas as $nom => $envoi) {
            $envoi();
            $reponse = $this->client->getResponse();
            self::assertSame([], $reponse->headers->getCookies(), 'Aucun cookie pour le cas « '.$nom.' ».');
            self::assertFalse($reponse->headers->has('Set-Cookie'), 'Aucun Set-Cookie pour le cas « '.$nom.' ».');
        }
    }

    public function testSignatureFausseNEnregistreRienEtNeTouchePasLaCommande(): void
    {
        [$order, $produit] = $this->commande();
        $evenement = $this->evenementPaiement('evt_pirate', $order->getId()->toRfc4122(), $order->getTotalInCents());

        $this->envoyerWebhook($this->client, $evenement, 'whsec_secret_du_pirate');

        self::assertResponseStatusCodeSame(406);
        self::assertSame(0, $this->nombreEvenements());
        self::assertSame('pending_payment', $this->statut($order));
        self::assertSame(10, $this->stock($produit));
        self::assertSame([], $this->api()->refunds);
    }

    public function testLaRouteDuWebhookNAPasDePrefixeDeLangue(): void
    {
        [$order] = $this->commande();
        $evenement = $this->evenementPaiement('evt_route', $order->getId()->toRfc4122(), $order->getTotalInCents());

        foreach (['/fr', '/en', '/es', '/nl'] as $prefixe) {
            $this->envoyerWebhook($this->client, $evenement, uri: $prefixe.'/webhook/stripe');
            self::assertResponseStatusCodeSame(404, 'Le webhook ne doit exister que sans préfixe de langue.');
        }
        self::assertSame(0, $this->nombreEvenements());

        $this->envoyerWebhook($this->client, $evenement);
        self::assertResponseStatusCodeSame(202);
        self::assertSame('applied', $this->issue('evt_route'));
    }

    public function testLeWebhookEstAccessibleSansAuthentificationNiRedirection(): void
    {
        $this->envoyerWebhook($this->client, '{"id":"evt_anonyme","object":"event","type":"autre.type","livemode":false,"created":1800000000,"data":{"object":{"id":"obj_1","object":"quelque_chose"}}}');

        // Ni redirection vers /connexion ni 401/403 : l'authenticité vient de la signature.
        self::assertResponseStatusCodeSame(202);
        self::assertFalse($this->client->getResponse()->isRedirection());
    }

    public function testAnnulationAutomatiqueAvantLeWebhookDonneUnRemboursement(): void
    {
        [$order, $produit] = $this->commande('fr', ['createdAt' => new \DateTimeImmutable('-25 hours')]);
        $rapport = self::getContainer()->get(ExpiredOrderCanceller::class)->cancelExpired();
        self::assertCount(1, $rapport->cancelledIds, 'Pré-condition : la tâche planifiée annule la commande expirée.');
        self::assertSame('cancelled', $this->statut($order));

        $this->envoyer('evt_apres_annulation', $order, paymentIntent: 'pi_test_aa');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('cancelled', $this->statut($order), 'Un paiement tardif ne ressuscite jamais une commande annulée.');
        self::assertSame('refunded', $this->issue('evt_apres_annulation'));
        self::assertSame('order_cancelled', $this->motif('evt_apres_annulation'));
        self::assertSame(10, $this->stock($produit));
        self::assertCount(1, $this->api()->refunds);
    }

    public function testPaiementAvantLAnnulationAutomatiqueLaTacheIgnoreLaCommande(): void
    {
        [$order, $produit] = $this->commande('fr', ['createdAt' => new \DateTimeImmutable('-23 hours')]);
        $this->envoyer('evt_avant_annulation', $order, paymentIntent: 'pi_test_pa');
        self::assertSame('paid', $this->statut($order), 'Pré-condition : payée à temps.');
        // Le temps passe : la commande aurait maintenant dépassé son échéance.
        self::getContainer()->get('doctrine')->getConnection()->executeStatement('UPDATE orders SET created_at = ? WHERE id = ?', [(new \DateTimeImmutable('-48 hours'))->format('Y-m-d H:i:s'), $order->getId()->toBinary()]);
        $emailsAvant = \count($this->courriels);

        $rapport = self::getContainer()->get(ExpiredOrderCanceller::class)->cancelExpired();

        self::assertCount(0, $rapport->cancelledIds, 'Une commande payée n\'est jamais annulée.');
        self::assertSame('paid', $this->statut($order));
        self::assertSame(8, $this->stock($produit));
        self::assertSame([], $this->api()->refunds);
        self::assertCount($emailsAvant, $this->courriels, 'Aucun email d\'annulation.');
    }

    public function testWebhookSurCommandeExpireeNonEncoreAnnuleePuisTacheAnnuleSansSecondRemboursement(): void
    {
        [$order] = $this->commande('fr', ['createdAt' => new \DateTimeImmutable('-25 hours')]);

        $this->envoyer('evt_expire_puis_tache', $order, paymentIntent: 'pi_test_ept');
        self::assertSame('expired', $this->motif('evt_expire_puis_tache'));
        self::assertSame('pending_payment', $this->statut($order));

        $rapport = self::getContainer()->get(ExpiredOrderCanceller::class)->cancelExpired();

        self::assertCount(1, $rapport->cancelledIds);
        self::assertSame('cancelled', $this->statut($order));
        self::assertCount(1, $this->api()->refunds, 'Un seul remboursement : celui du webhook.');
        // Remboursement + annulation : un email chacun, ni plus ni moins.
        self::assertCount(2, $this->courriels);
    }

    public function testLesJournauxNeContiennentNiCleNiSecretNiSignatureNiEmail(): void
    {
        $journal = new TestHandler();
        self::getContainer()->get('logger')->pushHandler($journal);
        [$order] = $this->commande();
        $this->api()->failNextWithTransient('refundPaymentIntent');
        $emailClient = $order->getCustomer()->getEmail();

        $this->envoyer('evt_j1', $order);                                              // appliqué
        $this->envoyer('evt_j2', $order, 1, 'pi_test_j2');                              // remboursement : panne transitoire
        $this->envoyer('evt_j2', $order, 1, 'pi_test_j2');                              // redélivrance : remboursé
        $this->envoyer('evt_j3', $order, evenement: ['livemode' => true]);              // mode production
        $this->envoyer('evt_j4', $order, session: ['metadata' => []]);                  // sans métadonnée
        $this->envoyer('evt_j5', $order, session: ['payment_status' => 'unpaid']);      // non payé
        $this->envoyerWebhook($this->client, '{"id":"evt_j6"}', 'whsec_secret_du_pirate'); // signature invalide

        $messages = array_map(static fn ($r): string => $r->message, $journal->getRecords());
        self::assertNotSame([], $messages, 'Le webhook doit journaliser ses décisions.');
        foreach (['Webhook Stripe rejeté : signature invalide.', 'Paiement Stripe appliqué à la commande.', 'Paiement Stripe remboursé automatiquement.'] as $attendu) {
            self::assertContains($attendu, $messages, 'Le scénario doit avoir produit l\'entrée de journal « '.$attendu.' ».');
        }
        $texte = '';
        foreach ($journal->getRecords() as $enregistrement) {
            $texte .= $enregistrement->message.' '.print_r($enregistrement->context, true)."\n";
            foreach ($enregistrement->context as $valeur) {
                self::assertNotInstanceOf(\Throwable::class, $valeur, 'Aucune exception (ni objet du SDK) dans le contexte : classe et code seulement.');
            }
        }

        $interdits = [
            'secret du webhook' => self::WEBHOOK_SECRET,
            'secret du pirate' => 'whsec_secret_du_pirate',
            'en-tête de signature' => 'v1=',
            'nom de l\'en-tête' => 'Stripe-Signature',
            'clé secrète Stripe' => 'sk_test_',
            'email du client' => $emailClient,
            'email de la session Stripe' => 'donnee.personnelle@example.test',
        ];
        foreach ($interdits as $nom => $valeur) {
            self::assertStringNotContainsString($valeur, $texte, sprintf('Le journal ne doit pas contenir %s.', $nom));
        }
        self::assertStringContainsString($order->getId()->toRfc4122(), $texte, 'L\'UUID de commande est autorisé et utile.');
    }
}
