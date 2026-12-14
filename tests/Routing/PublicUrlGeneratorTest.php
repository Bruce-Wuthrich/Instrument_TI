<?php

declare(strict_types=1);

namespace App\Tests\Routing;

use App\Routing\PublicUrlGenerator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\RouterInterface;

/** URL absolues fondées sur `DEFAULT_URI`, jamais sur l'hôte de la requête (ADR 0008, §5). */
final class PublicUrlGeneratorTest extends KernelTestCase
{
    public function testUtiliseDefaultUriMemeSiLaRequeteAUnAutreHote(): void
    {
        self::bootKernel();
        $routeur = self::getContainer()->get(RouterInterface::class);
        $routeur->getContext()->setHost('pirate.example');
        $routeur->getContext()->setScheme('https');
        $routeur->getContext()->setHttpsPort(8443);

        $url = self::getContainer()->get(PublicUrlGenerator::class)->absolute('app_forgot_password_request', ['_locale' => 'en']);

        self::assertSame('http://localhost:8000/en/forgot-password', $url);
    }

    public function testLeContexteDuRouteurEstRestaureApresLAppel(): void
    {
        self::bootKernel();
        $routeur = self::getContainer()->get(RouterInterface::class);
        $routeur->getContext()->setHost('pirate.example');
        $routeur->getContext()->setScheme('https');
        $avant = $routeur->getContext();

        self::getContainer()->get(PublicUrlGenerator::class)->absolute('app_forgot_password_request', ['_locale' => 'fr']);

        self::assertSame($avant, $routeur->getContext(), 'Le même objet de contexte doit être remis en place.');
        self::assertSame('pirate.example', $routeur->getContext()->getHost());
        self::assertSame('https', $routeur->getContext()->getScheme());
    }

    public function testLeContexteEstRestaureMemeEnCasDException(): void
    {
        self::bootKernel();
        $routeur = self::getContainer()->get(RouterInterface::class);
        $routeur->getContext()->setHost('pirate.example');
        $generateur = self::getContainer()->get(PublicUrlGenerator::class);

        try {
            $generateur->absolute('route_inexistante');
            self::fail('Une route inconnue doit lever une exception.');
        } catch (RouteNotFoundException) {
        }

        self::assertSame('pirate.example', $routeur->getContext()->getHost(), 'Le contexte doit être restauré malgré l\'exception.');
    }

    public function testLeJetonEstInsereDansLeCheminLocalise(): void
    {
        self::bootKernel();

        $url = self::getContainer()->get(PublicUrlGenerator::class)->absolute('app_reset_password', ['token' => 'abc123', '_locale' => 'fr']);

        self::assertSame('http://localhost:8000/fr/reinitialiser-mot-de-passe/abc123', $url);
    }
}
