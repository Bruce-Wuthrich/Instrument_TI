<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * ADR 0010 : paiement Stripe (colonnes de paiement sur `orders`, table d'idempotence du webhook).
 */
final class Version20261213231559 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Paiement Stripe : orders.payment_provider, stripe_checkout_session_id, refund_reference et table stripe_processed_events.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE stripe_processed_events (id BINARY(16) NOT NULL, event_id VARCHAR(255) NOT NULL, event_type VARCHAR(100) NOT NULL, checkout_session_id VARCHAR(255) DEFAULT NULL, payment_intent_id VARCHAR(255) DEFAULT NULL, outcome VARCHAR(20) NOT NULL, refund_reason VARCHAR(30) DEFAULT NULL, refund_id VARCHAR(255) DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, order_id BINARY(16) DEFAULT NULL, INDEX idx_stripe_processed_events_order (order_id), UNIQUE INDEX uniq_stripe_processed_events_event_id (event_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE stripe_processed_events ADD CONSTRAINT FK_FE4A06538D9F6D38 FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE RESTRICT');
        $this->addSql('ALTER TABLE orders ADD payment_provider VARCHAR(20) DEFAULT NULL, ADD stripe_checkout_session_id VARCHAR(255) DEFAULT NULL, ADD refund_reference VARCHAR(255) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_orders_stripe_checkout_session_id ON orders (stripe_checkout_session_id)');
        // Reprise : toutes les commandes déjà payées l'ont été par la passerelle factice.
        $this->addSql("UPDATE orders SET payment_provider = 'fake' WHERE payment_reference IS NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE stripe_processed_events DROP FOREIGN KEY FK_FE4A06538D9F6D38');
        $this->addSql('DROP TABLE stripe_processed_events');
        $this->addSql('DROP INDEX uniq_orders_stripe_checkout_session_id ON orders');
        $this->addSql('ALTER TABLE orders DROP payment_provider, DROP stripe_checkout_session_id, DROP refund_reference');
    }
}
