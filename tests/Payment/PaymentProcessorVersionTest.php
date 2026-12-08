<?php

declare(strict_types=1);

namespace App\Tests\Payment;

use App\Entity\Product;
use App\Factory\OrderFactory;
use App\Factory\ProductFactory;
use App\Service\Payment\PaymentProcessor;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/** Le paiement reste correct avec le verrou optimiste `product.version` (audit étape 10, M4). */
final class PaymentProcessorVersionTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    private function enBase(Product $produit): array
    {
        return $this->em()->getConnection()->fetchAssociative('SELECT stock, version FROM product WHERE id = ?', [$produit->getId()->toBinary()]);
    }

    public function testPaiementSurProduitDontLaCopieEnMemoireEstPerimeeNeLeveAucuneException(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10]);
        $order = OrderFactory::createOne(['lines' => [[$produit, 3]]]);
        // Un autre processus (back-office) modifie le produit : la copie en mémoire (stock 10, version 1) est périmée.
        $this->em()->getConnection()->executeStatement('UPDATE product SET stock = 8, version = version + 1 WHERE id = ?', [$produit->getId()->toBinary()]);

        $resultat = self::getContainer()->get(PaymentProcessor::class)->process($order, 'succes');

        self::assertTrue($resultat->applied, 'Le paiement doit aboutir : le verrou pessimiste relit l\'état réel.');
        $bd = $this->enBase($produit);
        self::assertSame(5, (int) $bd['stock'], 'Le stock réel (8) doit être décrémenté de 3.');
        self::assertSame(3, (int) $bd['version'], 'La version doit passer de 2 à 3.');
    }

    public function testPaiementDeDeuxCommandesSurLeMemeProduitIncrementeDeuxFoisLaVersion(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10]);
        $a = OrderFactory::createOne(['lines' => [[$produit, 2]]]);
        $b = OrderFactory::createOne(['lines' => [[$produit, 3]]]);
        $processeur = self::getContainer()->get(PaymentProcessor::class);

        $processeur->process($a, 'succes');
        $processeur->process($b, 'succes');

        $bd = $this->enBase($produit);
        self::assertSame(5, (int) $bd['stock']);
        self::assertSame(3, (int) $bd['version']);
    }

    public function testEcritureSurUneCopiePerimeeLeveOptimisticLockException(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10]);
        $em = $this->em();
        $copie = $em->find(Product::class, $produit->getId());
        $em->getConnection()->executeStatement('UPDATE product SET stock = 7, version = version + 1 WHERE id = ?', [$produit->getId()->toBinary()]);

        $copie->setStock(12);

        $this->expectException(OptimisticLockException::class);
        $em->flush();
    }

    public function testLEcritureConcurrenteRefuseeNEcraseRien(): void
    {
        $produit = ProductFactory::createOne(['stock' => 10]);
        $em = $this->em();
        $copie = $em->find(Product::class, $produit->getId());
        $em->getConnection()->executeStatement('UPDATE product SET stock = 7, version = version + 1 WHERE id = ?', [$produit->getId()->toBinary()]);
        $copie->setStock(12);

        try {
            $em->flush();
            self::fail('Une OptimisticLockException était attendue.');
        } catch (OptimisticLockException) {
            // attendu
        }

        $conn = self::getContainer()->get('doctrine')->getConnection();
        self::assertSame(7, (int) $conn->fetchOne('SELECT stock FROM product WHERE id = ?', [$produit->getId()->toBinary()]), 'Le stock réel ne doit pas être écrasé.');
    }
}
