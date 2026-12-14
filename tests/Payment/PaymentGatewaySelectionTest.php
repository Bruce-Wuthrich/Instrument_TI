<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Payment\FakePaymentGateway;
use App\Payment\PaymentGatewayInterface;
use App\Payment\PaymentGatewayRegistry;
use App\Payment\PaymentProvider;
use App\Payment\Stripe\StripeApi;
use App\Payment\Stripe\StripePaymentGateway;
use App\Service\Payment\PaymentAvailability;
use App\Tests\Support\InMemoryStripeApi;
use App\Tests\Support\StripeWebhookTrait;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;

/** Choix de la passerelle par `APP_PAYMENT_GATEWAY` dans le conteneur réel (ADR 0010, §2) : aucun appel réseau. */
final class PaymentGatewaySelectionTest extends KernelTestCase
{
    use StripeWebhookTrait;

    protected function tearDown(): void
    {
        $this->restaurerVariables();
        parent::tearDown();
    }

    public function testParDefautLaPasserelleActiveEstLaBanqueFactice(): void
    {
        self::bootKernel();
        $conteneur = self::getContainer();

        self::assertSame(PaymentProvider::Fake, $conteneur->getParameter('app.payment_gateway'));
        self::assertInstanceOf(FakePaymentGateway::class, $conteneur->get(PaymentGatewayInterface::class));
        self::assertSame(PaymentProvider::Fake, $conteneur->get(PaymentGatewayRegistry::class)->activeProvider());
    }

    public function testStripeActiveSelectionneLaPasserelleStripe(): void
    {
        $this->activerPasserelleStripe();
        self::bootKernel();
        $conteneur = self::getContainer();
        $registre = $conteneur->get(PaymentGatewayRegistry::class);

        self::assertSame(PaymentProvider::Stripe, $registre->activeProvider());
        self::assertInstanceOf(StripePaymentGateway::class, $conteneur->get(PaymentGatewayInterface::class));
        self::assertInstanceOf(StripePaymentGateway::class, $registre->active());
        self::assertInstanceOf(InMemoryStripeApi::class, $conteneur->get(StripeApi::class), 'En test, jamais l\'API réelle (aucun réseau).');
    }

    public function testForRenvoieLaPasserelleDemandeeIndependammentDeLaPasserelleActive(): void
    {
        foreach (['fake', 'stripe'] as $active) {
            $this->definirVariable('APP_PAYMENT_GATEWAY', $active);
            self::bootKernel();
            $registre = self::getContainer()->get(PaymentGatewayRegistry::class);

            self::assertInstanceOf(FakePaymentGateway::class, $registre->for(PaymentProvider::Fake), 'Active = '.$active);
            self::assertInstanceOf(StripePaymentGateway::class, $registre->for(PaymentProvider::Stripe), 'Active = '.$active);
            self::ensureKernelShutdown();
        }
    }

    public function testUneValeurInconnueFaitEchouerLaResolutionSansRepliSilencieux(): void
    {
        $this->definirVariable('APP_PAYMENT_GATEWAY', 'paypal');
        self::bootKernel();

        $this->expectException(\Throwable::class);

        self::getContainer()->get(PaymentGatewayRegistry::class);
    }

    public function testUneValeurVideFaitAussiEchouer(): void
    {
        $this->definirVariable('APP_PAYMENT_GATEWAY', '');
        self::bootKernel();

        $this->expectException(\Throwable::class);

        self::getContainer()->get(PaymentGatewayRegistry::class);
    }

    /** @return iterable<string, array{PaymentProvider, bool, bool}> passerelle active, interrupteur factice, paiement proposé */
    public static function disponibilites(): iterable
    {
        yield 'Stripe, interrupteur factice actif' => [PaymentProvider::Stripe, true, true];
        yield 'Stripe, interrupteur factice coupé' => [PaymentProvider::Stripe, false, true];
        yield 'factice, interrupteur actif' => [PaymentProvider::Fake, true, true];
        yield 'factice, interrupteur coupé' => [PaymentProvider::Fake, false, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('disponibilites')]
    public function testDisponibiliteDuPaiementEnLigne(PaymentProvider $actif, bool $interrupteur, bool $attendu): void
    {
        $registre = new PaymentGatewayRegistry(new ServiceLocator([]), $actif);

        self::assertSame($attendu, (new PaymentAvailability($registre, $interrupteur))->isAvailable());
    }
}
