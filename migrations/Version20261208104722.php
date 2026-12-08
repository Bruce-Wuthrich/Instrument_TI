<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Verrou optimiste sur Product (audit étape 10, M4).
 */
final class Version20261208104722 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute la colonne version (verrou optimiste, défaut 1) à la table product.';
    }

    public function up(Schema $schema): void
    {
        // Les lignes existantes prennent la valeur 1.
        $this->addSql('ALTER TABLE product ADD version INT DEFAULT 1 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // Suppression de la colonne de verrou optimiste.
        $this->addSql('ALTER TABLE product DROP version');
    }
}
