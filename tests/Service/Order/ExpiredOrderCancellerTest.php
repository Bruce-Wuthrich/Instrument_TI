<?php

declare(strict_types=1);

namespace App\Tests\Service\Order;

use App\Entity\Order;
use App\Entity\Product;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Factory\UserFactory;
use App\Payment\PaymentGatewayRegistry;
use App\Repository\OrderRepository;
use App\Service\Order\ExpiredOrderCanceller;
use App\Service\Order\OrderCancellationMailer;
use App\Service\Order\OrderEmailContextFactory;
use App\Service\Order\OrderPaymentDeadline;
use App\Service\PriceFormatter;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Annulation automatique des commandes expirées : un passage complet avec la vraie base, le vrai workflow et le vrai email. */
final class ExpiredOrderCancellerTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function service(): ExpiredOrderCanceller
    {
        return self::getContainer()->get(ExpiredOrderCanceller::class);
    }

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function statut(Order|Uuid $order): string
    {
        $id = $order instanceof Order ? $order->getId() : $order;

        return (string) $this->em()->getConnection()->fetchOne('SELECT status FROM orders WHERE id = ?', [$id->toBinary()]);
    }

    private function stock(Product $produit): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    private function ilYa(string $duree): \DateTimeImmutable
    {
        return new \DateTimeImmutable('-'.$duree);
    }

    /** Service d'annulation dont le dépôt renvoie une liste d'identifiants imposée (simule une course avec un paiement). */
    private function serviceAvecSelection(array $ids, ?OrderCancellationMailer $mailer = null, ?LoggerInterface $logger = null): ExpiredOrderCanceller
    {
        $depot = $this->createStub(OrderRepository::class);
        $depot->method('findExpiredPendingPaymentIds')->willReturn($ids);

        return new ExpiredOrderCanceller(
            $depot,
            $this->em(),
            self::getContainer()->get('state_machine.order_process'),
            self::getContainer()->get(OrderPaymentDeadline::class),
            $mailer ?? self::getContainer()->get(OrderCancellationMailer::class),
            self::getContainer()->get(PaymentGatewayRegistry::class),
            $logger ?? $this->createStub(LoggerInterface::class),
        );
    }

    public function testAnnuleLaCommandeExpireeEtLaisseLaRecente(): void
    {
        $expiree = OrderFactory::createOne(['createdAt' => $this->ilYa('25 hours')]);
        $recente = OrderFactory::createOne(['createdAt' => $this->ilYa('23 hours')]);

        $rapport = $this->service()->cancelExpired();

        self::assertSame([$expiree->getId()->toRfc4122()], array_map(static fn (Uuid $u): string => $u->toRfc4122(), $rapport->cancelledIds));
        self::assertSame(0, $rapport->skipped);
        self::assertFalse($rapport->hasFailed());
        self::assertSame('cancelled', $this->statut($expiree), 'La commande expirée doit être annulée.');
        self::assertSame('pending_payment', $this->statut($recente), 'La commande récente doit rester en attente.');
    }

    public function testLaSessionStripeOuverteEstExpireeApresLAnnulation(): void
    {
        $expiree = OrderFactory::createOne(['createdAt' => $this->ilYa('25 hours')]);
        $expiree->attachStripeCheckoutSession('cs_test_expiree_auto');
        $sansSession = OrderFactory::createOne(['createdAt' => $this->ilYa('26 hours')]);
        $this->em()->flush();

        $this->service()->cancelExpired();

        $api = self::getContainer()->get(\App\Payment\Stripe\StripeApi::class);
        self::assertInstanceOf(\App\Tests\Support\InMemoryStripeApi::class, $api);
        self::assertSame(['cs_test_expiree_auto'], $api->expiredSessions, 'Seule la commande qui porte une session Stripe est concernée (P6).');
        self::assertSame('cancelled', $this->statut($expiree));
        self::assertSame('cancelled', $this->statut($sansSession));
    }

    public function testUnEchecDExpirationDeSessionNEmpecheNiLAnnulationNiLeLot(): void
    {
        $premiere = OrderFactory::createOne(['createdAt' => $this->ilYa('25 hours')]);
        $premiere->attachStripeCheckoutSession('cs_test_panne');
        $seconde = OrderFactory::createOne(['createdAt' => $this->ilYa('26 hours')]);
        $this->em()->flush();
        $api = self::getContainer()->get(\App\Payment\Stripe\StripeApi::class);
        self::assertInstanceOf(\App\Tests\Support\InMemoryStripeApi::class, $api);
        $api->failNextWithTransient('expireCheckoutSession');

        $rapport = $this->service()->cancelExpired();

        self::assertCount(2, $rapport->cancelledIds);
        self::assertFalse($rapport->hasFailed());
        self::assertSame('cancelled', $this->statut($premiere));
        self::assertSame('cancelled', $this->statut($seconde));
    }

    public function testSecondPassageNAnnuleRienEtNEnvoieAucunEmail(): void
    {
        OrderFactory::createOne(['createdAt' => $this->ilYa('30 hours')]);

        $premier = $this->service()->cancelExpired();
        self::assertCount(1, $premier->cancelledIds);
        self::assertEmailCount(1);

        $second = $this->service()->cancelExpired();

        self::assertCount(0, $second->cancelledIds, 'Un second passage ne doit rien annuler (idempotence).');
        self::assertSame(0, $second->skipped);
        self::assertEmailCount(1, message: 'Aucun second email ne doit partir.');
    }

    public function testLeStockNEstPasModifie(): void
    {
        $produit = ProductFactory::createOne(['stock' => 7, 'isPublished' => true]);
        $order = OrderFactory::createOne(['createdAt' => $this->ilYa('30 hours'), 'lines' => [[$produit, 3]]]);

        $this->service()->cancelExpired();

        self::assertSame('cancelled', $this->statut($order));
        self::assertSame(7, $this->stock($produit), 'Pas de réservation de stock : l\'annulation ne doit pas toucher au stock.');
    }

    public function testLesCommandesPayeesEtAutresStatutsAnciensNeSontPasTouchees(): void
    {
        $ancienne = $this->ilYa('72 hours');
        $payee = OrderFactory::createOne(['status' => OrderStatus::Paid, 'createdAt' => $ancienne]);
        $expediee = OrderFactory::createOne(['status' => OrderStatus::Shipped, 'createdAt' => $ancienne]);

        $rapport = $this->service()->cancelExpired();

        self::assertSame([], $rapport->cancelledIds);
        self::assertSame('paid', $this->statut($payee));
        self::assertSame('shipped', $this->statut($expediee));
        self::assertEmailCount(0);
    }

    public function testUneCommandePayeeEntreLaSelectionEtLeTraitementEstIgnoreeSansEmail(): void
    {
        $payee = OrderFactory::createOne(['status' => OrderStatus::Paid, 'createdAt' => $this->ilYa('30 hours')]);
        $expiree = OrderFactory::createOne(['createdAt' => $this->ilYa('30 hours')]);
        // La sélection contenait la commande payée (elle était encore en attente à ce moment-là).
        $service = $this->serviceAvecSelection([$payee->getId(), $expiree->getId()]);

        $rapport = $service->cancelExpired();

        self::assertSame(1, $rapport->skipped, 'La commande payée entre-temps doit être ignorée après revérification sous verrou.');
        self::assertCount(1, $rapport->cancelledIds);
        self::assertSame($expiree->getId()->toRfc4122(), $rapport->cancelledIds[0]->toRfc4122());
        self::assertSame('paid', $this->statut($payee), 'La commande payée ne doit jamais être annulée.');
        self::assertSame('cancelled', $this->statut($expiree));
        self::assertEmailCount(1, message: 'Un seul email : aucun pour la commande ignorée.');
    }

    public function testUneCommandeDontLeDelaiNEstPasPasseEstIgnoreeApresRevérification(): void
    {
        $recente = OrderFactory::createOne(['createdAt' => $this->ilYa('1 hour')]);
        $service = $this->serviceAvecSelection([$recente->getId()]);

        $rapport = $service->cancelExpired();

        self::assertSame(1, $rapport->skipped);
        self::assertSame([], $rapport->cancelledIds);
        self::assertSame('pending_payment', $this->statut($recente));
        self::assertEmailCount(0);
    }

    public function testUneCommandeInexistanteEstIgnoree(): void
    {
        $service = $this->serviceAvecSelection([Uuid::v7()]);

        $rapport = $service->cancelExpired();

        self::assertSame(1, $rapport->skipped);
        self::assertFalse($rapport->hasFailed());
    }

    public function testLaLimiteDuLotEstSignaleeEtLeResteTraiteAuPassageSuivant(): void
    {
        foreach (['50 hours', '40 hours', '30 hours'] as $age) {
            OrderFactory::createOne(['createdAt' => $this->ilYa($age)]);
        }

        $premier = $this->service()->cancelExpired(2);

        self::assertCount(2, $premier->cancelledIds);
        self::assertTrue($premier->limitReached, 'Le lot plein doit être signalé.');

        $second = $this->service()->cancelExpired(2);

        self::assertCount(1, $second->cancelledIds, 'Le reste doit être traité au passage suivant.');
        self::assertFalse($second->limitReached);
        self::assertEmailCount(3);
    }

    public function testSansCommandeExpireeLeRapportEstVideEtLaLimiteNonAtteinte(): void
    {
        OrderFactory::createOne(['createdAt' => $this->ilYa('1 hour')]);

        $rapport = $this->service()->cancelExpired(5);

        self::assertSame([], $rapport->cancelledIds);
        self::assertFalse($rapport->limitReached);
        self::assertFalse($rapport->hasFailed());
        self::assertEmailCount(0);
    }

    /** @return iterable<string, array{string, string, string, string}> */
    public static function languesDeLEmail(): iterable
    {
        yield 'français' => ['fr', 'Votre commande a été annulée', '24 heures', 'Aucun montant n&#039;a été débité'];
        yield 'anglais' => ['en', 'Your order has been cancelled', '24 hours', 'No amount has been charged'];
        yield 'espagnol' => ['es', 'Su pedido ha sido cancelado', '24 horas', 'No se ha cobrado ningún importe'];
        yield 'néerlandais' => ['nl', 'Uw bestelling is geannuleerd', '24 uur', 'Er is geen bedrag afgeschreven'];
    }

    #[DataProvider('languesDeLEmail')]
    public function testUnEmailEstEnvoyeDansLaLangueDeLaCommande(string $locale, string $sujet, string $duree, string $mentionSansDebit): void
    {
        $client = UserFactory::createOne(['email' => 'cliente@annulation.test', 'firstName' => 'Ada']);
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['customer' => $client, 'locale' => $locale, 'createdAt' => $this->ilYa('30 hours'), 'lines' => [[$produit, 1]]]);

        $this->service()->cancelExpired();

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertEmailAddressContains($email, 'to', 'cliente@annulation.test');
        self::assertEmailSubjectContains($email, $sujet);
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString('<html lang="'.$locale.'">', $html, 'La langue du document doit être celle de la commande.');
        self::assertStringContainsString($order->getId()->toRfc4122(), $html, 'La référence de commande doit figurer.');
        self::assertStringContainsString($duree, $html, 'La durée du délai doit être indiquée dans la langue de la commande.');
        self::assertStringContainsString($mentionSansDebit, $html);
        self::assertStringContainsString('Ada', $html);
        self::assertStringContainsString('/'.$locale.'/', $html, 'Le lien vers le catalogue doit être dans la langue de la commande.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function languesDeLEmailEnMinutes(): iterable
    {
        yield 'français' => ['fr', 'PT90M', '90 minutes'];
        yield 'anglais' => ['en', 'PT90M', '90 minutes'];
        yield 'espagnol' => ['es', 'PT90M', '90 minutos'];
        yield 'néerlandais' => ['nl', 'PT90M', '90 minuten'];
        yield 'français, une minute' => ['fr', 'PT1H1M', '61 minutes'];
        yield 'français, 30 minutes' => ['fr', 'PT30M', '30 minutes'];
        yield 'anglais, 2 heures exactes' => ['en', 'PT120M', '2 hours'];
    }

    #[DataProvider('languesDeLEmailEnMinutes')]
    public function testLEmailIndiqueUneDureeExacteQuandLeDelaiNEstPasEnHeuresEntieres(string $locale, string $ttl, string $attendu): void
    {
        $mailer = new OrderCancellationMailer(
            self::getContainer()->get(MailerInterface::class),
            self::getContainer()->get(TranslatorInterface::class),
            self::getContainer()->get(OrderEmailContextFactory::class),
            new OrderPaymentDeadline(new MockClock(), $ttl),
            self::getContainer()->get(UrlGeneratorInterface::class),
            self::getContainer()->getParameter('app.mailer_from'),
        );
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['locale' => $locale, 'lines' => [[$produit, 1]]]);

        $mailer->sendExpired($order);

        $email = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $email);
        self::assertStringContainsString($attendu, (string) $email->getHtmlBody());
    }

    public function testLEmailReprendLesLignesFigeesEtLeTotal(): void
    {
        $produit = ProductFactory::createOne(['name' => 'Archet figé', 'priceInCents' => 12345, 'stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['createdAt' => $this->ilYa('30 hours'), 'lines' => [[$produit, 2]]]);
        $produit->setName('Nom modifié après achat');
        $this->em()->flush();

        $this->service()->cancelExpired();

        $message = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $message);
        $html = (string) $message->getHtmlBody();
        self::assertStringContainsString('Archet figé', $html);
        self::assertStringNotContainsString('Nom modifié après achat', $html);
        self::assertStringContainsString(self::getContainer()->get(PriceFormatter::class)->format(24690), $html, 'Total attendu : 2 × 123,45 €.');
        self::assertSame('cancelled', $this->statut($order));
    }

    public function testUnEmailParAnnulation(): void
    {
        OrderFactory::createOne(['createdAt' => $this->ilYa('30 hours')]);
        OrderFactory::createOne(['createdAt' => $this->ilYa('31 hours')]);
        OrderFactory::createOne(['createdAt' => $this->ilYa('1 hour')]);

        $this->service()->cancelExpired();

        self::assertEmailCount(2, message: 'Un email par commande annulée, aucun pour la commande récente.');
    }

    public function testUneErreurDEnvoiEstJournaliseeSansAnnulerLAnnulation(): void
    {
        $order = OrderFactory::createOne(['createdAt' => $this->ilYa('30 hours')]);
        $transport = $this->createStub(MailerInterface::class);
        $transport->method('send')->willThrowException(new TransportException('SMTP indisponible'));
        $mailer = new OrderCancellationMailer(
            $transport,
            self::getContainer()->get('translator'),
            new OrderEmailContextFactory(new PriceFormatter()),
            self::getContainer()->get(OrderPaymentDeadline::class),
            self::getContainer()->get('router'),
            'boutique@test.local',
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(self::stringContains('email'), self::arrayHasKey('order'));
        $service = $this->serviceAvecSelection([$order->getId()], $mailer, $logger);

        $rapport = $service->cancelExpired();

        self::assertCount(1, $rapport->cancelledIds, 'L\'annulation validée ne doit pas être remise en cause par une panne d\'email.');
        self::assertFalse($rapport->hasFailed());
        self::assertSame('cancelled', $this->statut($order));
    }

    public function testLesJournauxNeContiennentAucuneDonneePersonnelle(): void
    {
        $client = UserFactory::createOne(['email' => 'secret@journal.test', 'firstName' => 'Prenomsecret', 'lastName' => 'Nomsecret']);
        $order = OrderFactory::createOne(['customer' => $client, 'createdAt' => $this->ilYa('30 hours')]);
        $traces = [];
        $logger = $this->createStub(LoggerInterface::class);
        foreach (['info', 'warning', 'error'] as $niveau) {
            $logger->method($niveau)->willReturnCallback(static function (string|\Stringable $message, array $contexte = []) use (&$traces): void {
                $traces[] = $message.' '.json_encode($contexte);
            });
        }
        $service = $this->serviceAvecSelection([$order->getId()], null, $logger);

        $service->cancelExpired();

        $journal = implode("\n", $traces);
        self::assertStringContainsString($order->getId()->toRfc4122(), $journal, 'La commande est identifiée par son UUID.');
        foreach (['secret@journal.test', 'Prenomsecret', 'Nomsecret'] as $donnee) {
            self::assertStringNotContainsString($donnee, $journal, 'Aucune donnée personnelle ne doit être journalisée.');
        }
    }

    public function testCandidatesListeSansRienModifierNiEnvoyer(): void
    {
        $expiree = OrderFactory::createOne(['createdAt' => $this->ilYa('30 hours')]);
        OrderFactory::createOne(['createdAt' => $this->ilYa('1 hour')]);

        $candidates = $this->service()->candidates();

        self::assertCount(1, $candidates);
        self::assertSame($expiree->getId()->toRfc4122(), $candidates[0]['id']->toRfc4122());
        self::assertSame('pending_payment', $this->statut($expiree), 'La simulation ne doit rien modifier.');
        self::assertEmailCount(0);
    }

    public function testLAnnulationPasseParLeWorkflowEtLaisseLaDateDeCreation(): void
    {
        $createdAt = $this->ilYa('30 hours');
        $order = OrderFactory::createOne(['createdAt' => $createdAt]);
        $id = $order->getId();

        $this->service()->cancelExpired();

        $this->em()->clear();
        $relue = $this->em()->find(Order::class, $id);
        self::assertSame(OrderStatus::Cancelled, $relue->getStatus());
        self::assertSame($createdAt->format('Y-m-d H:i:s'), $relue->getCreatedAt()->format('Y-m-d H:i:s'), 'createdAt est immuable.');
    }
}
