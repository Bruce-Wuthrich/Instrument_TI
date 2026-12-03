<?php

declare(strict_types=1);

namespace App\DataFixtures;

use App\Story\AppStory;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Point d'entrée de `doctrine:fixtures:load` : délègue à la story Foundry.
 */
class AppFixtures extends Fixture
{
    public function __construct(
        #[Autowire('%kernel.project_dir%/public/uploads/products')]
        private readonly string $uploadDir,
    ) {
    }

    public function load(ObjectManager $manager): void
    {
        $this->purgeUploadedImages();

        AppStory::load();
    }

    /** Vide les images d'un chargement précédent (la base est purgée, pas le disque). */
    private function purgeUploadedImages(): void
    {
        if (!is_dir($this->uploadDir)) {
            return;
        }

        $files = new Finder()->files()->in($this->uploadDir)->depth(0)->notName('.gitignore');
        new Filesystem()->remove($files);
    }
}
