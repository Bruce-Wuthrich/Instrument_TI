<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\User;
use PHPUnit\Framework\TestCase;

/** `User::__serialize()` : le hash du mot de passe n'est pas écrit en session, seulement son empreinte crc32c. */
final class UserSerialisationTest extends TestCase
{
    private const string HASH = '$2y$13$abcdefghijklmnopqrstuuABCDEFGHIJKLMNOPQRSTUVWXYZ0123456';

    public function testLeHashCompletNApparaitPasDansLaSerialisation(): void
    {
        $user = new User('a@test.fr', 'Camille', 'Dupont', self::HASH);

        $serialise = serialize($user);

        self::assertStringNotContainsString(self::HASH, $serialise);
        self::assertStringNotContainsString('$2y$', $serialise);
        self::assertStringContainsString(hash('crc32c', self::HASH), $serialise, 'L\'empreinte crc32c (8 caractères) remplace le hash.');
        self::assertSame(8, \strlen(hash('crc32c', self::HASH)));
    }

    public function testLEmpreinteChangeQuandLeHashChange(): void
    {
        $user = new User('a@test.fr', 'Camille', 'Dupont', self::HASH);
        $avant = serialize($user);

        $user->setPassword(self::HASH.'x');

        self::assertNotSame($avant, serialize($user), 'Un nouveau hash donne une sérialisation différente (invalidation des autres sessions).');
    }

    public function testLEntiteDeserialiseeGardeLEmpreinteCommeMotDePasse(): void
    {
        $user = new User('a@test.fr', 'Camille', 'Dupont', self::HASH);

        $restauree = unserialize(serialize($user));

        self::assertInstanceOf(User::class, $restauree);
        self::assertSame('a@test.fr', $restauree->getEmail());
        self::assertSame('Camille', $restauree->getFirstName());
        self::assertSame(hash('crc32c', self::HASH), $restauree->getPassword());
    }

    public function testLEntiteOriginaleGardeSonHashComplet(): void
    {
        $user = new User('a@test.fr', 'Camille', 'Dupont', self::HASH);

        serialize($user);

        self::assertSame(self::HASH, $user->getPassword(), 'La sérialisation ne modifie pas l\'objet.');
    }
}
