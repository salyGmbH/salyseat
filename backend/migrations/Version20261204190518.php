<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261204190518 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kassen-Anbindung (pos_receipts, pos_sync_states, tenants.pos_config), Schichtplan-Veröffentlichung, Minijob-Kennzeichen, automatisches Beenden & Korrekturen in der Zeiterfassung';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE pos_receipts (id BINARY(16) NOT NULL, external_id VARCHAR(20) NOT NULL, receipt_number VARCHAR(50) DEFAULT NULL, status SMALLINT NOT NULL, receipt_at DATETIME NOT NULL, changed_at_utc DATETIME NOT NULL, amount_net NUMERIC(13, 4) NOT NULL, amount_gross NUMERIC(13, 4) NOT NULL, payment_method VARCHAR(50) DEFAULT NULL, pos_customer_id VARCHAR(20) DEFAULT NULL, cashbox_name VARCHAR(50) DEFAULT NULL, synced_at DATETIME NOT NULL, tenant_id BINARY(16) NOT NULL, INDEX idx_pos_receipt_tenant_time (tenant_id, receipt_at), UNIQUE INDEX uq_pos_receipt_external (tenant_id, external_id), INDEX IDX_54EFA9929033212A (tenant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE pos_sync_states (id BINARY(16) NOT NULL, cursors JSON DEFAULT NULL, next_sync_at DATETIME DEFAULT NULL, locked_until DATETIME DEFAULT NULL, consecutive_failures INT DEFAULT 0 NOT NULL, last_attempt_at DATETIME DEFAULT NULL, last_success_at DATETIME DEFAULT NULL, last_error VARCHAR(500) DEFAULT NULL, paused_reason VARCHAR(20) DEFAULT NULL, tenant_id BINARY(16) NOT NULL, UNIQUE INDEX uq_pos_sync_state_tenant (tenant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE shift_plan_publications (id BINARY(16) NOT NULL, week_start DATE NOT NULL, published_at DATETIME NOT NULL, published_by VARCHAR(255) DEFAULT NULL, snapshot JSON NOT NULL, tenant_id BINARY(16) NOT NULL, UNIQUE INDEX uq_shift_pub_week (tenant_id, week_start), INDEX IDX_595878159033212A (tenant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE pos_receipts ADD CONSTRAINT FK_54EFA9929033212A FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE pos_sync_states ADD CONSTRAINT FK_B0D31FDD9033212A FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE shift_plan_publications ADD CONSTRAINT FK_595878159033212A FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE shift_settings ADD auto_close_after_minutes SMALLINT UNSIGNED DEFAULT 720 NOT NULL');
        $this->addSql('ALTER TABLE shift_wages ADD minijob TINYINT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE tenants ADD pos_config JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE time_clock_entries ADD auto_closed_at DATETIME DEFAULT NULL, ADD auto_close_reason VARCHAR(20) DEFAULT NULL, ADD review_status VARCHAR(20) DEFAULT NULL, ADD self_reported_clock_out_at DATETIME DEFAULT NULL, ADD corrections JSON DEFAULT NULL, ADD deleted_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_time_clock_open ON time_clock_entries (clock_out_at, clock_in_at)');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE pos_receipts DROP FOREIGN KEY FK_54EFA9929033212A');
        $this->addSql('ALTER TABLE pos_sync_states DROP FOREIGN KEY FK_B0D31FDD9033212A');
        $this->addSql('ALTER TABLE shift_plan_publications DROP FOREIGN KEY FK_595878159033212A');
        $this->addSql('DROP TABLE pos_receipts');
        $this->addSql('DROP TABLE pos_sync_states');
        $this->addSql('DROP TABLE shift_plan_publications');
        $this->addSql('ALTER TABLE shift_settings DROP auto_close_after_minutes');
        $this->addSql('ALTER TABLE shift_wages DROP minijob');
        $this->addSql('ALTER TABLE tenants DROP pos_config');
        $this->addSql('DROP INDEX idx_time_clock_open ON time_clock_entries');
        $this->addSql('ALTER TABLE time_clock_entries DROP auto_closed_at, DROP auto_close_reason, DROP review_status, DROP self_reported_clock_out_at, DROP corrections, DROP deleted_at');
    }
}
