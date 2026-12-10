<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Internationalisation (ADR 0006) : traductions de produits et de catégories, langue des commandes.
 */
final class Version20261210115610 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute les tables product_translation et category_translation (FK ON DELETE CASCADE) et la colonne orders.locale (défaut fr). Aucune reprise de données.';
    }

    public function up(Schema $schema): void
    {
        // Les commandes existantes prennent la langue « fr » (valeur par défaut).
        $this->addSql('CREATE TABLE category_translation (id BINARY(16) NOT NULL, locale VARCHAR(5) NOT NULL, name VARCHAR(100) NOT NULL, slug VARCHAR(120) NOT NULL, description LONGTEXT DEFAULT NULL, category_id BINARY(16) NOT NULL, UNIQUE INDEX uniq_category_translation_locale (category_id, locale), UNIQUE INDEX uniq_category_translation_slug (locale, slug), INDEX IDX_3F2070412469DE2 (category_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE product_translation (id BINARY(16) NOT NULL, locale VARCHAR(5) NOT NULL, name VARCHAR(255) NOT NULL, description LONGTEXT NOT NULL, provenance VARCHAR(255) DEFAULT NULL, product_id BINARY(16) NOT NULL, UNIQUE INDEX uniq_product_translation_locale (product_id, locale), INDEX IDX_1846DB704584665A (product_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE category_translation ADD CONSTRAINT FK_3F2070412469DE2 FOREIGN KEY (category_id) REFERENCES category (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE product_translation ADD CONSTRAINT FK_1846DB704584665A FOREIGN KEY (product_id) REFERENCES product (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE orders ADD locale VARCHAR(5) DEFAULT \'fr\' NOT NULL');
    }

    public function down(Schema $schema): void
    {
        // Retour arrière symétrique : tables de traduction puis colonne de langue.
        $this->addSql('ALTER TABLE category_translation DROP FOREIGN KEY FK_3F2070412469DE2');
        $this->addSql('ALTER TABLE product_translation DROP FOREIGN KEY FK_1846DB704584665A');
        $this->addSql('DROP TABLE category_translation');
        $this->addSql('DROP TABLE product_translation');
        $this->addSql('ALTER TABLE orders DROP locale');
    }
}
