<?php

declare(strict_types=1);

namespace App\Tests\Service\Order;

use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Service\Admin\OrderTransitionHandler;
use App\Service\Payment\PaymentProcessor;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Non-régression (ADR 0007, §6) : seule l'annulation automatique envoie un email.
 * L'annulation par l'administrateur et l'abandon du paiement factice restent silencieux ;
 * l'email de confirmation de paiement reste inchangé.
 */
final class AnnulationSansEmailTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testLAnnulationParLAdministrateurNEnvoieAucunEmail(): void
    {
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-30 hours')]);

        self::getContainer()->get(OrderTransitionHandler::class)->apply($order, 'cancel');

        self::assertEmailCount(0, message: 'L\'annulation du back-office ne doit pas envoyer d\'email.');
    }

    public function testLAbandonDuPaiementFactifNEnvoieAucunEmail(): void
    {
        $order = OrderFactory::createOne();

        $resultat = self::getContainer()->get(PaymentProcessor::class)->process($order, 'abandon');

        self::assertTrue($resultat->applied);
        self::assertEmailCount(0, message: 'L\'abandon ne doit pas envoyer d\'email.');
    }

    public function testLEmailDeConfirmationDePaiementResteInchange(): void
    {
        $produit = ProductFactory::createOne(['stock' => 5, 'isPublished' => true]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 1]]]);

        self::getContainer()->get(PaymentProcessor::class)->process($order, 'succes');

        self::assertEmailCount(1);
        $email = self::getMailerMessage();
        self::assertEmailSubjectContains($email, 'Confirmation de votre commande');
        self::assertEmailHtmlBodyNotContains($email, 'annulée');
    }
}
