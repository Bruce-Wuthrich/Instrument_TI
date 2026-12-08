<?php

declare(strict_types=1);

namespace App\Tests\Admin;

use App\Entity\User;
use App\Factory\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Zenstruck\Foundry\Test\Factories;
use Zenstruck\Foundry\Test\ResetDatabase;

/**
 * Socle des tests fonctionnels du back-office : client connecté en administrateur,
 * lecture de l'état réel en base (SQL direct) et envoi de formulaires EasyAdmin.
 */
abstract class AbstractAdminTestCase extends WebTestCase
{
    use Factories;
    use ResetDatabase;

    protected KernelBrowser $client;

    protected User $admin;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->admin = UserFactory::new()->admin()->create(['email' => 'admin@bo.test']);
        $this->client->loginUser($this->admin);
    }

    protected function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @return mixed valeur lue directement en base (hors identity map) */
    protected function sql(string $requete, array $parametres = []): mixed
    {
        return $this->em()->getConnection()->fetchOne($requete, $parametres);
    }

    protected function uuid(object $entite): string
    {
        return $entite->getId()->toRfc4122();
    }

    /** Copie une image de démo dans un fichier temporaire (le client de test déplace le fichier envoyé). */
    protected function fichierImage(string $source = 'violons-1.jpg', ?string $mime = null): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'bo_');
        copy(dirname(__DIR__, 2).'/fixtures/images/'.$source, $chemin);

        return new UploadedFile($chemin, $source, $mime ?? 'image/jpeg', null, true);
    }

    /** Fichier temporaire arbitraire (faux contenu, taille choisie). */
    protected function fichierFactice(string $nom, string $mime, string $contenu): UploadedFile
    {
        $chemin = tempnam(sys_get_temp_dir(), 'bo_');
        file_put_contents($chemin, $contenu);

        return new UploadedFile($chemin, $nom, $mime, null, true);
    }

    /**
     * Soumet le formulaire EasyAdmin d'une page (champs actuels + surcharges + fichiers).
     *
     * @param array<string, mixed>                                       $valeurs   tableau imbriqué fusionné sur les valeurs du formulaire (ex. ['name' => 'X'])
     * @param array<string, mixed>                                       $fichiers  tableau imbriqué de fichiers (ex. ['images' => [0 => ['imageFile' => ['file' => $f]]]])
     * @param list<string>                                               $retirer   champs de premier niveau à retirer (ex. ['expectedVersion'])
     * @param list<string>                                               $remplacer champs de premier niveau dont la valeur (tableau) remplace entièrement l'existante (ex. ['roles'])
     */
    protected function soumettre(Crawler $page, string $nomFormulaire, array $valeurs = [], array $fichiers = [], array $retirer = [], array $remplacer = []): Crawler
    {
        $form = $page->filter(sprintf('form[name="%s"]', $nomFormulaire))->form();
        $donnees = $form->getPhpValues();
        $champs = $donnees[$nomFormulaire];
        foreach ($retirer as $cle) {
            unset($champs[$cle]);
        }
        foreach ($remplacer as $cle) {
            unset($champs[$cle]);
        }
        $donnees[$nomFormulaire] = array_replace_recursive($champs, $valeurs);

        return $this->client->request($form->getMethod(), $form->getUri(), $donnees, $fichiers ? [$nomFormulaire => $fichiers] : []);
    }

    /** Jeton CSRF de suppression EasyAdmin lu sur une page d'index (doit contenir une action Supprimer). */
    protected function jetonSuppression(string $urlIndex): string
    {
        $crawler = $this->client->request('GET', $urlIndex);
        $jeton = $crawler->filter('input[name="token"]')->first();
        self::assertCount(1, $jeton, 'Le formulaire de suppression (jeton CSRF) doit figurer sur la page d\'index '.$urlIndex);

        return (string) $jeton->attr('value');
    }

    protected function supprimer(string $urlIndex, string $urlSuppression): void
    {
        $this->client->request('POST', $urlSuppression, ['token' => $this->jetonSuppression($urlIndex)]);
    }
}
