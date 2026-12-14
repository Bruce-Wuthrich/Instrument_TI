<?php

declare(strict_types=1);

namespace App\Tests\Service\Account;

use App\Entity\User;
use App\Service\Account\PasswordAttemptGuard;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Symfony\Component\Uid\UuidV7;

/** `PasswordAttemptGuard` : compteur d'échecs par utilisateur, sans effet de bord à la lecture. */
final class PasswordAttemptGuardTest extends TestCase
{
    private function garde(int $limite = 3): PasswordAttemptGuard
    {
        return new PasswordAttemptGuard(new RateLimiterFactory(
            ['id' => 'test', 'policy' => 'fixed_window', 'limit' => $limite, 'interval' => '24 hours'],
            new InMemoryStorage(),
        ));
    }

    private function utilisateur(): User
    {
        $user = new User(bin2hex(random_bytes(4)).'@test.fr', 'Camille', 'Dupont', 'hash');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, new UuidV7());

        return $user;
    }

    public function testLaLectureDeLEtatNeConsommeRien(): void
    {
        $garde = $this->garde();
        $user = $this->utilisateur();

        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(3, $garde->status($user)->getRemainingTokens(), 'status() ne consomme aucun jeton.');
            self::assertFalse($garde->isLocked($user));
        }
    }

    public function testChaqueEchecConsommeUnJetonEtLaLimiteVerrouille(): void
    {
        $garde = $this->garde();
        $user = $this->utilisateur();

        $garde->registerFailure($user);
        $garde->registerFailure($user);
        self::assertSame(1, $garde->status($user)->getRemainingTokens());
        self::assertFalse($garde->isLocked($user));

        $garde->registerFailure($user);
        self::assertSame(0, $garde->status($user)->getRemainingTokens());
        self::assertTrue($garde->isLocked($user), 'Limite atteinte : verrouillé.');
    }

    public function testLeVerrouNEstPasLeveParLaLectureEtRestePersistant(): void
    {
        $garde = $this->garde(1);
        $user = $this->utilisateur();
        $garde->registerFailure($user);

        self::assertTrue($garde->isLocked($user));
        self::assertTrue($garde->isLocked($user));
        self::assertSame(0, $garde->status($user)->getRemainingTokens());
    }

    public function testLesCompteursSontIndependantsParUtilisateur(): void
    {
        $garde = $this->garde(2);
        $a = $this->utilisateur();
        $b = $this->utilisateur();

        $garde->registerFailure($a);
        $garde->registerFailure($a);

        self::assertTrue($garde->isLocked($a));
        self::assertFalse($garde->isLocked($b));
        self::assertSame(2, $garde->status($b)->getRemainingTokens());
    }
}
