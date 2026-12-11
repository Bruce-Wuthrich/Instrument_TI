<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Entity\Order;
use App\Enum\OrderStatus;
use App\Factory\OrderFactory;
use App\Factory\UserFactory;
use App\Security\Voter\OrderVoter;
use App\Service\Order\OrderPaymentDeadline;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class OrderVoterTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function vote(?object $user, Order $order, string $attribut): int
    {
        $token = null === $user ? new NullToken() : new UsernamePasswordToken($user, 'main', $user->getRoles());

        return (new OrderVoter(self::getContainer()->get('security.access.decision_manager'), new OrderPaymentDeadline(new NativeClock(), 'PT24H')))->vote($token, $order, [$attribut]);
    }

    /** @return iterable<string, array{OrderStatus}> */
    public static function statuts(): iterable
    {
        foreach (OrderStatus::cases() as $s) {
            if (OrderStatus::Cart !== $s) {
                yield $s->value => [$s];
            }
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statuts')]
    public function testConsultationProprietaireEtAdminSeulement(OrderStatus $statut): void
    {
        $proprio = UserFactory::createOne();
        $autre = UserFactory::createOne();
        $admin = UserFactory::new()->admin()->create();
        $order = OrderFactory::new(['customer' => $proprio])->create(['status' => $statut]);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($proprio, $order, OrderVoter::VIEW), 'Le propriétaire consulte sa commande.');
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($admin, $order, OrderVoter::VIEW), 'Un admin consulte toute commande.');
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($autre, $order, OrderVoter::VIEW), 'Un autre client ne consulte pas la commande.');
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(null, $order, OrderVoter::VIEW), 'Un anonyme ne consulte rien.');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('statuts')]
    public function testPaiementReserveAuProprietaireEnAttenteDePaiement(OrderStatus $statut): void
    {
        $proprio = UserFactory::createOne();
        $autre = UserFactory::createOne();
        $admin = UserFactory::new()->admin()->create();
        $order = OrderFactory::new(['customer' => $proprio])->create(['status' => $statut]);

        $attendu = OrderStatus::PendingPayment === $statut ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED;
        self::assertSame($attendu, $this->vote($proprio, $order, OrderVoter::PAY), sprintf('Propriétaire, statut %s.', $statut->value));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($autre, $order, OrderVoter::PAY), 'Un autre client ne paie jamais.');
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($admin, $order, OrderVoter::PAY), 'Un admin non propriétaire ne paie pas.');
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(null, $order, OrderVoter::PAY), 'Un anonyme ne paie pas.');
    }

    public function testAdminViaLaHierarchieDesRolesConsulteToutCommande(): void
    {
        $proprio = UserFactory::createOne();
        $order = OrderFactory::new(['customer' => $proprio])->create();
        $admin = UserFactory::new()->admin()->create();

        // Jeton dont les rôles ne contiennent que ROLE_ADMIN : ROLE_USER n'est atteint que via la hiérarchie.
        $token = new UsernamePasswordToken($admin, 'main', ['ROLE_ADMIN']);
        $voter = new OrderVoter(self::getContainer()->get('security.access.decision_manager'), new OrderPaymentDeadline(new NativeClock(), 'PT24H'));

        self::assertSame(VoterInterface::ACCESS_GRANTED, $voter->vote($token, $order, [OrderVoter::VIEW]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, $order, [OrderVoter::PAY]), 'Un admin non propriétaire ne paie pas.');
    }
}
