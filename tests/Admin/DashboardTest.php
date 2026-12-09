<?php

declare(strict_types=1);

namespace App\Tests\Admin;

/** Tableau de bord du back-office : menu et point d'entrée. */
final class DashboardTest extends AbstractAdminTestCase
{
    public function testLeMenuProposeLesQuatreSectionsEtLeRetourAuSite(): void
    {
        $this->client->request('GET', '/admin/order');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Instruments — Administration');
        foreach (['Produits', 'Catégories', 'Commandes', 'Utilisateurs', 'Retour au site'] as $libelle) {
            self::assertSelectorTextContains('body', $libelle, 'Le menu doit proposer « '.$libelle.' ».');
        }
        // Le lien « Retour au site » pointe directement vers l'accueil, hors du back-office.
        $lien = $this->client->getCrawler()->selectLink('Retour au site')->first()->link();
        $chemin = (string) parse_url($lien->getUri(), PHP_URL_PATH);
        self::assertSame('/fr', $chemin, 'Le lien « Retour au site » doit mener à l\'accueil.');
        self::assertStringNotContainsString('/admin', $lien->getUri());
    }

    public function testLAccueilDuBackOfficeRedirigeVersLesCommandes(): void
    {
        $this->client->request('GET', '/admin');

        self::assertResponseRedirects('/admin/order');
    }
}
