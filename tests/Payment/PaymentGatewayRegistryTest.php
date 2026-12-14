<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Payment\FakePaymentGateway;
use App\Payment\PaymentGatewayInterface;
use App\Payment\PaymentGatewayRegistry;
use App\Payment\PaymentProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class PaymentGatewayRegistryTest extends TestCase
{
    private function registre(PaymentProvider $actif): PaymentGatewayRegistry
    {
        $fake = new FakePaymentGateway($this->createStub(UrlGeneratorInterface::class));

        return new PaymentGatewayRegistry(new ServiceLocator(['fake' => static fn (): PaymentGatewayInterface => $fake]), $actif);
    }

    public function testActiveRenvoieLaPasserelleChoisie(): void
    {
        $r = $this->registre(PaymentProvider::Fake);

        self::assertSame(PaymentProvider::Fake, $r->activeProvider());
        self::assertSame(PaymentProvider::Fake, $r->active()->provider());
    }

    public function testPasserelleAbsenteEnErreur(): void
    {
        $this->expectException(\LogicException::class);

        $this->registre(PaymentProvider::Fake)->for(PaymentProvider::Stripe);
    }
}
