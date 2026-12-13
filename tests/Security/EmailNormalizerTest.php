<?php

declare(strict_types=1);

namespace App\Tests\Security;

use App\Security\EmailNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EmailNormalizerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function adresses(): iterable
    {
        yield 'déjà normalisée' => ['julien@exemple.test', 'julien@exemple.test'];
        yield 'casse mixte' => ['Julien@Exemple.TEST', 'julien@exemple.test'];
        yield 'espaces autour' => ['  julien@exemple.test  ', 'julien@exemple.test'];
        yield 'tabulation et retour' => ["\tjulien@exemple.test\n", 'julien@exemple.test'];
        yield 'casse et espaces' => [' JULIEN@Exemple.Test ', 'julien@exemple.test'];
        yield 'accents (multioctet)' => ['ÉLODIE@Exemple.test', 'élodie@exemple.test'];
        yield 'vide' => ['', ''];
        yield 'espaces seuls' => ['   ', ''];
    }

    #[DataProvider('adresses')]
    public function testNormaliseEnMinusculesSansEspacesAutour(string $saisie, string $attendu): void
    {
        self::assertSame($attendu, (new EmailNormalizer())->normalize($saisie));
    }

    public function testLaNormalisationEstIdempotente(): void
    {
        $normaliseur = new EmailNormalizer();
        $une = $normaliseur->normalize('  Julien@Exemple.TEST ');

        self::assertSame($une, $normaliseur->normalize($une));
    }

    public function testLesEspacesInternesSontConserves(): void
    {
        // Le normaliseur ne « répare » pas une adresse invalide : c'est le rôle de la validation.
        self::assertSame('ju lien@exemple.test', (new EmailNormalizer())->normalize('Ju Lien@Exemple.test'));
    }
}
