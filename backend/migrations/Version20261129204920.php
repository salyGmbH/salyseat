<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261129204920 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Gutscheine: Stripe-Zahlung (token, payment_intent_id), Optimistic Locking (version), Mail-Empfänger (notify_email_to)';
    }

    public function up(Schema $schema): void
    {
        // notify_email_to erst nullable anlegen, bestehende Gutscheine mit dem
        // Entity-Default ["recipient"] befüllen und danach auf NOT NULL setzen.
        // MySQL erlaubt für JSON-Spalten keinen DEFAULT — ein direktes
        // "ADD ... JSON NOT NULL" würde Altdatensätze ohne gültigen Wert lassen.
        $this->addSql('ALTER TABLE vouchers ADD token VARCHAR(64) DEFAULT NULL, ADD payment_intent_id VARCHAR(255) DEFAULT NULL, ADD version INT DEFAULT 1 NOT NULL, ADD notify_email_to JSON DEFAULT NULL');
        $this->addSql('UPDATE vouchers SET notify_email_to = JSON_ARRAY(\'recipient\') WHERE notify_email_to IS NULL');
        $this->addSql('ALTER TABLE vouchers MODIFY notify_email_to JSON NOT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_931507485F37A13B ON vouchers (token)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_931507485F37A13B ON vouchers');
        $this->addSql('ALTER TABLE vouchers DROP token, DROP payment_intent_id, DROP version, DROP notify_email_to');
    }
}
