<?php

declare(strict_types=1);

namespace App\Tests\Story;

use App\Entity\Category;
use App\Entity\Order;
use App\Entity\Product;
use App\Entity\ProductImage;
use App\Entity\User;
use App\Enum\OrderStatus;
use App\Story\AppStory;
use App\Story\CategoryStory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class DonneesDeDemoTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    private function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testCategoryStoryCreeExactementLArbreDuSchema(): void
    {
        CategoryStory::load();

        $repo = $this->em()->getRepository(Category::class);
        self::assertCount(16, $repo->findAll());
        self::assertCount(3, $repo->findBy(['parent' => null]));

        $attendu = [];
        foreach (CategoryStory::TREE as $racine => $donnees) {
            $attendu[$racine] = array_keys($donnees['children']);
        }
        foreach ($attendu as $slugRacine => $slugsEnfants) {
            $racine = $repo->findOneBy(['slug' => $slugRacine]);
            self::assertNotNull($racine, sprintf('Racine « %s » manquante.', $slugRacine));
            $reels = array_map(static fn (Category $c) => $c->getSlug(), $racine->getChildren()->toArray());
            self::assertSame($slugsEnfants, $reels, sprintf('Enfants de « %s » (ordre par position).', $slugRacine));
        }
        self::assertCount(13, CategoryStory::leafSlugs());
        self::assertSame('Housses et étuis de violoncelle', $repo->findOneBy(['slug' => 'etuis-violoncelle'])->getName());
    }

    /** Répété : le tirage des commandes de démo est aléatoire, une seule exécution ne prouve rien. @return iterable<string, array{int}> */
    public static function tirages(): iterable
    {
        for ($i = 1; $i <= 6; ++$i) {
            yield 'tirage '.$i => [$i];
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('tirages')]
    public function testLesCommandesDeDemoRespectentStockEtPublication(int $tirage): void
    {
        AppStory::load();

        $em = $this->em();
        $commandes = $em->getRepository(Order::class)->findAll();
        self::assertCount(7, $commandes, sprintf('Tirage %d : les 7 commandes de démo doivent être créées (dont une en attente déjà expirée).', $tirage));
        $statuts = array_map(static fn (Order $o) => $o->getStatus(), $commandes);
        self::assertContains(OrderStatus::Paid, $statuts);
        self::assertContains(OrderStatus::Shipped, $statuts);
        foreach ($commandes as $commande) {
            $ids = [];
            foreach ($commande->getItems() as $ligne) {
                $id = $ligne->getProduct()?->getId()->toRfc4122();
                self::assertNotNull($id);
                self::assertNotContains($id, $ids, 'Un produit ne doit apparaître qu\'une fois par commande.');
                $ids[] = $id;
            }
        }
        foreach ($em->getRepository(Product::class)->findAll() as $produit) {
            self::assertGreaterThanOrEqual(0, $produit->getStock(), sprintf('Tirage %d : stock négatif pour « %s ».', $tirage, $produit->getName()));
        }
    }

    public function testAppStoryChargeUnJeuCoherent(): void
    {
        AppStory::load();
        $em = $this->em();

        $produits = $em->getRepository(Product::class)->findAll();
        self::assertGreaterThanOrEqual(40, count($produits));
        self::assertLessThanOrEqual(60, count($produits));

        foreach ($produits as $produit) {
            self::assertNotNull($produit->getCategory()->getParent(), sprintf('« %s » doit être dans une sous-catégorie.', $produit->getName()));
            self::assertGreaterThanOrEqual(1, count($produit->getImages()));
            self::assertLessThanOrEqual(3, count($produit->getImages()));
            self::assertGreaterThan(0, $produit->getPriceInCents());
        }

        $nbRares = count(array_filter($produits, static fn (Product $p) => $p->isRare() && $p->hasCertificate()));
        self::assertGreaterThanOrEqual(1, $nbRares, 'Il faut des pièces rares avec certificat.');

        foreach ($em->getRepository(ProductImage::class)->findAll() as $image) {
            self::assertNotEmpty($image->getImageFilename(), 'imageFilename doit être renseigné par Vich.');
            self::assertFileExists(self::getContainer()->getParameter('kernel.project_dir').'/var/test-uploads/products/'.$image->getImageFilename());
        }

        foreach ($em->getRepository(Order::class)->findAll() as $commande) {
            self::assertNotSame(OrderStatus::Cart, $commande->getStatus(), 'Aucune commande ne doit être en cart (ADR 0005).');
            self::assertGreaterThan(0, $commande->getTotalInCents());
        }
    }

    public function testLesComptesDeDemoSontConnusEtLeMotDePasseEstHache(): void
    {
        AppStory::load();
        $repo = $this->em()->getRepository(User::class);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);

        $admin = $repo->findOneBy(['email' => 'admin@instruments.test']);
        $client = $repo->findOneBy(['email' => 'client@instruments.test']);

        self::assertNotNull($admin);
        self::assertNotNull($client);
        self::assertContains('ROLE_ADMIN', $admin->getRoles());
        self::assertNotContains('ROLE_ADMIN', $client->getRoles());
        foreach ([$admin, $client] as $compte) {
            self::assertNotSame('password', $compte->getPassword(), 'Le mot de passe ne doit jamais être stocké en clair.');
            self::assertTrue($hasher->isPasswordValid($compte, 'password'));
        }
    }
}
