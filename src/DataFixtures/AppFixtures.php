<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Service\DemoPasswordGuard;
use App\Story\AppStory;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;

/**
 * Point d'entrée de `doctrine:fixtures:load` : délègue à la story Foundry.
 */
class AppFixtures extends Fixture
{
    public function __construct(
        #[Autowire('%app.product_uploads_dir%')]
        private readonly string $uploadDir,
        #[Autowire('%app.order_uploads_dir%')]
        private readonly string $orderUploadDir,
        private readonly DemoPasswordGuard $demoPasswordGuard,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        // Avant toute purge : refuse de créer des comptes de démo à mot de passe public sur un environnement exposé.
        $this->demoPasswordGuard->assertAllowed();

        $this->purgeUploadedImages();

        AppStory::load();
    }

    /** Vide les images d'un chargement précédent (la base est purgée, pas le disque) : catalogue et copies des commandes. */
    private function purgeUploadedImages(): void
    {
        foreach ([$this->uploadDir, $this->orderUploadDir] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }

            $files = new Finder()->files()->in($dir)->depth(0)->notName('.gitignore');
            new Filesystem()->remove($files);
        }
    }
}
