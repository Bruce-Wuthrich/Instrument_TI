<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Table des demandes de réinitialisation de mot de passe (ADR 0008).
 */
final class Version20261213131917 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Réinitialisation du mot de passe (ADR 0008) : table reset_password_request.';
    }

    public function up(Schema $schema): void
    {
        // Demandes de réinitialisation : FK en cascade vers user, index sur le sélecteur.
        $this->addSql('CREATE TABLE reset_password_request (id BINARY(16) NOT NULL, selector VARCHAR(20) NOT NULL, hashed_token VARCHAR(100) NOT NULL, requested_at DATETIME NOT NULL, expires_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, INDEX idx_reset_password_request_selector (selector), INDEX IDX_7CE748AA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE reset_password_request ADD CONSTRAINT FK_7CE748AA76ED395 FOREIGN KEY (user_id) REFERENCES `user` (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // Retour arrière : suppression de la clé étrangère puis de la table.
        $this->addSql('ALTER TABLE reset_password_request DROP FOREIGN KEY FK_7CE748AA76ED395');
        $this->addSql('DROP TABLE reset_password_request');
    }
}
