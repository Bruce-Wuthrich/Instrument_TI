<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\ResetPasswordRequest;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

final class ResetPasswordRequestTest extends KernelTestCase
{
    use Factories;
    use ResetDatabase;

    public function testLaDemandeEstSupprimeeEnCascadeAvecLUtilisateur(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $autre = UserFactory::createOne(['email' => 'b@test.fr']);
        $helper = self::getContainer()->get(ResetPasswordHelperInterface::class);
        $helper->generateResetToken($user);
        $helper->generateResetToken($autre);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertSame(2, $em->getRepository(ResetPasswordRequest::class)->count([]));

        $em->remove($em->getReference(\App\Entity\User::class, $user->getId()));
        $em->flush();

        $em->clear();
        $restantes = $em->getRepository(ResetPasswordRequest::class)->findAll();
        self::assertCount(1, $restantes, 'La demande de l\'utilisateur supprimé doit disparaître (FK en cascade).');
        self::assertSame('b@test.fr', $restantes[0]->getUser()->getEmail());
    }

    public function testSeulsLeSelecteurEtLEmpreinteSontStockesJamaisLeJetonEnClair(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        $jeton = self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user)->getToken();

        $ligne = self::getContainer()->get('doctrine')->getConnection()->fetchAssociative('SELECT selector, hashed_token FROM reset_password_request');

        self::assertSame(substr($jeton, 0, 20), $ligne['selector']);
        self::assertStringNotContainsString(substr($jeton, 20), (string) $ligne['hashed_token'], 'La partie secrète du jeton ne doit pas être en base.');
        self::assertNotSame($jeton, $ligne['hashed_token']);
    }

    public function testLIdentifiantEstUnUuidV7(): void
    {
        self::bootKernel();
        $user = UserFactory::createOne(['email' => 'a@test.fr']);
        self::getContainer()->get(ResetPasswordHelperInterface::class)->generateResetToken($user);

        $demande = self::getContainer()->get(EntityManagerInterface::class)->getRepository(ResetPasswordRequest::class)->findOneBy([]);

        self::assertInstanceOf(\Symfony\Component\Uid\UuidV7::class, $demande->getId());
    }
}
