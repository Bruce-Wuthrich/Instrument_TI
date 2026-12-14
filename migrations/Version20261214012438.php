<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ADR 0010, révision 2 : statut réel des remboursements Stripe (seul `succeeded` finalise) et session Checkout
 * faisant autorité (URL et échéance réutilisées par les démarrages concurrents).
 */
final class Version20261214012438 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Stripe : orders.stripe_checkout_url, stripe_checkout_expires_at, refund_status et stripe_processed_events.refund_status.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders ADD stripe_checkout_url VARCHAR(2048) DEFAULT NULL, ADD stripe_checkout_expires_at DATETIME DEFAULT NULL, ADD refund_status VARCHAR(20) DEFAULT NULL');
        $this->addSql('ALTER TABLE stripe_processed_events ADD refund_status VARCHAR(20) DEFAULT NULL');
        // Reprise : les remboursements déjà enregistrés l'ont été comme des succès.
        $this->addSql("UPDATE orders SET refund_status = 'succeeded' WHERE refund_reference IS NOT NULL");
        $this->addSql("UPDATE stripe_processed_events SET refund_status = 'succeeded' WHERE outcome = 'refunded'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE orders DROP stripe_checkout_url, DROP stripe_checkout_expires_at, DROP refund_status');
        $this->addSql('ALTER TABLE stripe_processed_events DROP refund_status');
    }
}
