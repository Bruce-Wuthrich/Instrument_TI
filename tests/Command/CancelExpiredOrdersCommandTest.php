<?php

declare(strict_types=1);

namespace App\Tests\Command;

use App\Factory\OrderFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class CancelExpiredOrdersCommandTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function commande(): CommandTester
    {
        $application = new Application(self::bootKernel());

        return new CommandTester($application->find('app:orders:cancel-expired'));
    }

    private function statut(string $uuid): string
    {
        return (string) self::getContainer()->get(EntityManagerInterface::class)->getConnection()
            ->fetchOne('SELECT status FROM orders WHERE id = ?', [\Symfony\Component\Uid\Uuid::fromString($uuid)->toBinary()]);
    }

    public function testSortieNormaleListeLesCommandesAnnuleesEtEnvoieLesEmails(): void
    {
        $expiree = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-30 hours')]);
        $recente = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-1 hour')]);
        $tester = $this->commande();

        $code = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $code);
        $sortie = $tester->getDisplay();
        self::assertStringContainsString('1 commande(s) annulée(s), 0 ignorée(s).', $sortie);
        self::assertStringContainsString($expiree->getId()->toRfc4122(), $sortie);
        self::assertStringNotContainsString($recente->getId()->toRfc4122(), $sortie);
        self::assertSame('cancelled', $this->statut($expiree->getId()->toRfc4122()));
        self::assertSame('pending_payment', $this->statut($recente->getId()->toRfc4122()));
        self::assertEmailCount(1);
    }

    public function testRienAFaireRenvoieSuccess(): void
    {
        OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-1 hour')]);
        $tester = $this->commande();

        $code = $tester->execute([]);

        self::assertSame(Command::SUCCESS, $code, 'Aucune commande expirée n\'est pas une erreur.');
        self::assertStringContainsString('0 commande(s) annulée(s), 0 ignorée(s).', $tester->getDisplay());
        self::assertEmailCount(0);
    }

    public function testDryRunListeSansRienModifierNiEnvoyer(): void
    {
        $expiree = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-30 hours')]);
        $tester = $this->commande();

        $code = $tester->execute(['--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $code);
        $sortie = $tester->getDisplay();
        self::assertStringContainsString($expiree->getId()->toRfc4122(), $sortie);
        self::assertStringContainsString('simulation', $sortie);
        self::assertSame('pending_payment', $this->statut($expiree->getId()->toRfc4122()), '--dry-run ne doit rien modifier.');
        self::assertEmailCount(0);
    }

    public function testDryRunSansCandidateRenvoieSuccess(): void
    {
        $tester = $this->commande();

        $code = $tester->execute(['--dry-run' => true]);

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('Aucune commande expirée', $tester->getDisplay());
    }

    public function testLimiteInvalideRenvoieInvalideSansRienFaire(): void
    {
        $expiree = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-30 hours')]);
        $tester = $this->commande();

        foreach (['0', '-3'] as $limite) {
            $code = $tester->execute(['--limit' => $limite]);

            self::assertSame(Command::INVALID, $code, sprintf('--limit=%s doit être refusée.', $limite));
            self::assertStringContainsString('--limit', $tester->getDisplay());
        }
        self::assertSame('pending_payment', $this->statut($expiree->getId()->toRfc4122()));
        self::assertEmailCount(0);
    }

    public function testLaLimiteBorneLeLotEtAvertit(): void
    {
        $a = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-50 hours')]);
        $b = OrderFactory::createOne(['createdAt' => new \DateTimeImmutable('-40 hours')]);
        $tester = $this->commande();

        $code = $tester->execute(['--limit' => '1']);

        self::assertSame(Command::SUCCESS, $code);
        self::assertStringContainsString('Limite du lot atteinte', $tester->getDisplay());
        self::assertSame('cancelled', $this->statut($a->getId()->toRfc4122()), 'La plus ancienne est traitée d\'abord.');
        self::assertSame('pending_payment', $this->statut($b->getId()->toRfc4122()));
    }
}
