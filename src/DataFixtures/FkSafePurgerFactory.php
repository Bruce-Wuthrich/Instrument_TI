<?php

declare(strict_types=1);

namespace App\DataFixtures;

use Doctrine\Bundle\FixturesBundle\Purger\PurgerFactory;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Remplace la factory « default » de `doctrine:fixtures:load` (voir config/services.yaml).
 *
 * @implements PurgerFactory<FkSafePurger>
 */
final class FkSafePurgerFactory implements PurgerFactory
{
    public function createForEntityManager(
        ?string $emName,
        EntityManagerInterface $em,
        array $excluded = [],
        bool $purgeWithTruncate = false,
    ): FkSafePurger {
        return new FkSafePurger($em, $excluded);
    }
}
