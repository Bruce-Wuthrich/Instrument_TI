<?php

declare(strict_types=1);

namespace App\Tests\Story;

use App\DataFixtures\AppFixtures;
use App\Service\DemoPasswordGuard;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** Les fixtures refusent de s'exécuter (avant toute écriture) si le garde-fou l'interdit. */
final class FixturesRefusTest extends KernelTestCase
{
    public function testFixturesRefuseesEnProd(): void
    {
        self::bootKernel();
        $fixtures = new AppFixtures('/nonexistent', '/nonexistent', new DemoPasswordGuard('prod', 'un-mot-de-passe-tres-solide'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/APP_ENV=prod/');
        $fixtures->load(self::getContainer()->get(EntityManagerInterface::class));
    }

    public function testFixturesRefuseesAvecMotDePassePublicEnModeStrict(): void
    {
        self::bootKernel();
        $fixtures = new AppFixtures('/nonexistent', '/nonexistent', new DemoPasswordGuard('dev', 'password', true));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/DEMO_PASSWORD/');
        $fixtures->load(self::getContainer()->get(EntityManagerInterface::class));
    }
}
