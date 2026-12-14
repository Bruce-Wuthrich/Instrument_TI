<?php

declare(strict_types=1);

namespace App\Tests\I18n;

use App\I18n\Locales;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Yaml\Yaml;

/** Concordance des listes de langues et complétude des routes publiques (ADR 0006). */
final class LocalesTest extends KernelTestCase
{
    public function testListesDeLanguesConcordantes(): void
    {
        self::bootKernel();
        $conteneur = static::getContainer();

        self::assertSame(Locales::SUPPORTED, $conteneur->getParameter('kernel.enabled_locales'));
        self::assertSame(implode('|', Locales::SUPPORTED), $conteneur->getParameter('app.locale_requirement'));

        $routes = Yaml::parseFile(\dirname(__DIR__, 2).'/config/routes.yaml');
        self::assertSame(Locales::SUPPORTED, array_keys($routes['controllers_public']['prefix']));
        self::assertSame(array_values(array_diff(Locales::SUPPORTED, [Locales::DEFAULT])), Locales::TRANSLATED);
    }

    public function testChaqueRoutePubliqueExisteDansLesQuatreLangues(): void
    {
        self::bootKernel();
        $collection = static::getContainer()->get(RouterInterface::class)->getRouteCollection();

        $canoniques = [];
        foreach ($collection as $nom => $route) {
            $canonique = $route->getDefault('_canonical_route');
            if (\is_string($canonique) && str_starts_with($canonique, 'app_') && !str_starts_with($route->getPath(), '/admin')) {
                $canoniques[$canonique][] = (string) preg_replace('/^.*\./', '', $nom);
            }
        }

        self::assertNotEmpty($canoniques);
        foreach ($canoniques as $canonique => $langues) {
            sort($langues);
            $attendu = Locales::SUPPORTED;
            sort($attendu);
            self::assertSame($attendu, $langues, sprintf('La route %s doit exister dans les 4 langues.', $canonique));
        }
    }

    public function testSeulesLesRoutesTechniquesSontSansPrefixe(): void
    {
        self::bootKernel();
        $collection = static::getContainer()->get(RouterInterface::class)->getRouteCollection();

        foreach ($collection as $nom => $route) {
            if (str_starts_with($route->getPath(), '/app_')) {
                continue;
            }
            $segment = explode('/', ltrim($route->getPath(), '/'))[0];
            if (\in_array($segment, Locales::SUPPORTED, true)) {
                continue;
            }
            if ('' === $segment || \in_array($segment, ['admin', 'media', 'webhook', '_error', '_wdt', '_profiler', '{_locale}'], true)) {
                continue;
            }
            self::fail(sprintf('La route %s (%s) devrait porter un préfixe de langue.', $nom, $route->getPath()));
        }
        self::addToAssertionCount(1);
    }

    /** Un fichier de traduction par langue et par domaine public, ni plus ni moins (et aucune langue orpheline). */
    public function testLesFichiersDeTraductionCorrespondentAuxLangues(): void
    {
        $dossier = \dirname(__DIR__, 2).'/translations';
        foreach (['messages', 'validators'] as $domaine) {
            $trouvees = [];
            foreach (glob(sprintf('%s/%s+intl-icu.*.yaml', $dossier, $domaine)) ?: [] as $fichier) {
                $trouvees[] = explode('.', basename($fichier))[1];
            }
            sort($trouvees);
            $attendues = Locales::SUPPORTED;
            sort($attendues);
            self::assertSame($attendues, $trouvees, sprintf('Le domaine %s doit exister dans les 4 langues, sans langue en trop.', $domaine));
        }
    }

    /** `Order` et `OrderFactory` acceptent exactement les langues prises en charge. */
    public function testOrderEtOrderFactoryAcceptentExactementLesLanguesSupportees(): void
    {
        $adresse = \App\Factory\PostalAddressFactory::createOne();
        $client = new \App\Entity\User('a@b.test', 'Ada', 'Lovelace');
        foreach (Locales::SUPPORTED as $langue) {
            self::assertSame($langue, (new \App\Entity\Order($client, $adresse, $adresse, $langue))->getLocale());
        }
        foreach (['de', 'FR', '', 'fr_FR'] as $refusee) {
            try {
                new \App\Entity\Order($client, $adresse, $adresse, $refusee);
                self::fail(sprintf('La langue « %s » doit être refusée.', $refusee));
            } catch (\InvalidArgumentException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
