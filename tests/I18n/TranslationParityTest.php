<?php

declare(strict_types=1);

namespace App\Tests\I18n;

use App\I18n\Locales;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Parité des catalogues publics (ADR 0006) : en, es et nl portent exactement les clés de fr.
 * Le back-office reste en français : `translations/admin/` n'existe qu'en fr et n'est pas comparé.
 */
final class TranslationParityTest extends TestCase
{
    private const string DOSSIER = __DIR__.'/../../translations';

    /** @return iterable<string, array{string, string}> */
    public static function catalogues(): iterable
    {
        foreach (['messages', 'validators'] as $domaine) {
            foreach (Locales::TRANSLATED as $locale) {
                yield $domaine.' '.$locale => [$domaine, $locale];
            }
        }
    }

    #[DataProvider('catalogues')]
    public function testLesClesCorrespondentAuFrancais(string $domaine, string $locale): void
    {
        $reference = self::cles(self::charger($domaine, Locales::DEFAULT));
        $cles = self::cles(self::charger($domaine, $locale));

        self::assertSame([], array_values(array_diff($reference, $cles)), sprintf('Clés manquantes en %s (%s).', $locale, $domaine));
        self::assertSame([], array_values(array_diff($cles, $reference)), sprintf('Clés en trop en %s (%s).', $locale, $domaine));
    }

    #[DataProvider('catalogues')]
    public function testLesParametresIcuCorrespondentAuFrancais(string $domaine, string $locale): void
    {
        $reference = self::aplatir(self::charger($domaine, Locales::DEFAULT));
        $traduit = self::aplatir(self::charger($domaine, $locale));

        foreach ($reference as $cle => $message) {
            self::assertSame(self::parametres($message), self::parametres($traduit[$cle] ?? ''), sprintf('Paramètres ICU différents pour « %s » en %s.', $cle, $locale));
        }
    }

    public function testLesMessagesDuBackOfficeSontEnFrancaisSeulement(): void
    {
        self::assertSame(['validators+intl-icu.fr.yaml'], array_map('basename', glob(self::DOSSIER.'/admin/*') ?: []));
        // Le domaine public ne contient plus de clés `validation.admin.*`.
        foreach (Locales::SUPPORTED as $locale) {
            self::assertArrayNotHasKey('admin', self::charger('validators', $locale)['validation']);
        }
    }

    /** @return array<string, mixed> */
    private static function charger(string $domaine, string $locale): array
    {
        return Yaml::parseFile(sprintf('%s/%s+intl-icu.%s.yaml', self::DOSSIER, $domaine, $locale));
    }

    /**
     * @param array<string, mixed> $catalogue
     *
     * @return array<string, string>
     */
    private static function aplatir(array $catalogue, string $prefixe = ''): array
    {
        $plat = [];
        foreach ($catalogue as $cle => $valeur) {
            if (\is_array($valeur)) {
                $plat += self::aplatir($valeur, $prefixe.$cle.'.');
            } else {
                $plat[$prefixe.$cle] = (string) $valeur;
            }
        }

        return $plat;
    }

    /**
     * @param array<string, mixed> $catalogue
     *
     * @return list<string>
     */
    private static function cles(array $catalogue): array
    {
        $cles = array_keys(self::aplatir($catalogue));
        sort($cles);

        return $cles;
    }

    /**
     * Noms des paramètres ICU d'un message (hors sous-messages de pluriel, dont le contenu varie selon la langue).
     *
     * @return list<string>
     */
    private static function parametres(string $message): array
    {
        preg_match_all('/\{\s*([a-z_]+)\s*[,}]/i', $message, $m);
        $noms = array_values(array_unique($m[1]));
        $noms = array_values(array_diff($noms, ['one', 'other', 'few', 'many', 'zero', 'two']));
        sort($noms);

        return $noms;
    }
}
