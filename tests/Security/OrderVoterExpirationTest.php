<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Factory\OrderFactory;
use App\Security\Voter\OrderVoter;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** `ORDER_PAY` face au délai de paiement (ADR 0007) ; la consultation n'est pas concernée. */
final class OrderVoterExpirationTest extends KernelTestCase
{
    use ClockSensitiveTrait;
    use Factories;
    use ResetDatabase;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('2026-12-11 12:00:00'));
        self::bootKernel();
    }

    private function vote(\App\Entity\Order $order, string $attribut): int
    {
        $user = $order->getCustomer();
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());

        return self::getContainer()->get(OrderVoter::class)->vote($token, $order, [$attribut]);
    }

    public function testLePaiementEstRefuseAuProprietaireUneFoisLeDelaiDepasse(): void
    {
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('2026-12-10 12:00:00')]);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($order, OrderVoter::PAY), 'À 24 h pile, ORDER_PAY doit être refusé.');
    }

    public function testLePaiementResteAccordeJusteAvantLEcheance(): void
    {
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('2026-12-10 12:00:01')]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($order, OrderVoter::PAY));
    }

    public function testLaConsultationDUneCommandeExpireeResteAccordee(): void
    {
        $order = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('2026-12-08 12:00:00')]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($order, OrderVoter::VIEW));
    }
}
