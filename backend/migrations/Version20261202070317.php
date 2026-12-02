<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261202070317 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Passwort-Reset-Tokens, Audit-Log, Essenswünsche je Reservierung, DATEV-Einstellungen, Pausen in der Zeiterfassung, Indizes';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE audit_log (id BINARY(16) NOT NULL, entity_type VARCHAR(40) NOT NULL, entity_id BINARY(16) NOT NULL, action VARCHAR(40) NOT NULL, employee_number SMALLINT UNSIGNED DEFAULT NULL, staff_name VARCHAR(255) DEFAULT NULL, user_id BINARY(16) DEFAULT NULL, user_label VARCHAR(255) DEFAULT NULL, changes JSON DEFAULT NULL, subject_from DATE DEFAULT NULL, subject_to DATE DEFAULT NULL, created_at DATETIME NOT NULL, tenant_id BINARY(16) NOT NULL, INDEX idx_audit_entity (tenant_id, entity_type, entity_id, created_at), INDEX idx_audit_tenant_created (tenant_id, created_at), INDEX idx_audit_subject (tenant_id, entity_type, subject_from), INDEX IDX_F6E1C0F59033212A (tenant_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE password_reset_tokens (id BINARY(16) NOT NULL, token_hash VARCHAR(64) NOT NULL, expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX UNIQ_3967A216B3BC57DA (token_hash), INDEX idx_password_reset_user (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE reservation_preorder_items (id BINARY(16) NOT NULL, dish_id VARCHAR(64) NOT NULL, dish_name VARCHAR(255) NOT NULL, section_title VARCHAR(255) DEFAULT NULL, price VARCHAR(32) DEFAULT NULL, quantity INT NOT NULL, reservation_id BINARY(16) NOT NULL, INDEX IDX_4DBE7530B83297E7 (reservation_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE audit_log ADD CONSTRAINT FK_F6E1C0F59033212A FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE password_reset_tokens ADD CONSTRAINT FK_3967A216A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE reservation_preorder_items ADD CONSTRAINT FK_4DBE7530B83297E7 FOREIGN KEY (reservation_id) REFERENCES reservations (id) ON DELETE CASCADE');
        $this->addSql('CREATE INDEX IDX_notizen_tenant_date ON notizen (tenant_id, date)');
        $this->addSql('ALTER TABLE reservations ADD checked_out_at DATETIME DEFAULT NULL');
        $this->addSql('CREATE INDEX idx_reservations_venue_starts ON reservations (venue_id, starts_at)');
        $this->addSql('CREATE INDEX idx_reservations_venue_ends ON reservations (venue_id, ends_at)');
        $this->addSql('CREATE INDEX idx_reservations_payment_intent ON reservations (payment_intent_id)');
        $this->addSql('ALTER TABLE shift_settings ADD break_gap_threshold_minutes SMALLINT UNSIGNED DEFAULT 240 NOT NULL, ADD datev_export JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE time_clock_entries ADD pauses JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE users ADD password_changed_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE audit_log DROP FOREIGN KEY FK_F6E1C0F59033212A');
        $this->addSql('ALTER TABLE password_reset_tokens DROP FOREIGN KEY FK_3967A216A76ED395');
        $this->addSql('ALTER TABLE reservation_preorder_items DROP FOREIGN KEY FK_4DBE7530B83297E7');
        $this->addSql('DROP TABLE audit_log');
        $this->addSql('DROP TABLE password_reset_tokens');
        $this->addSql('DROP TABLE reservation_preorder_items');
        $this->addSql('DROP INDEX IDX_notizen_tenant_date ON notizen');
        $this->addSql('DROP INDEX idx_reservations_venue_starts ON reservations');
        $this->addSql('DROP INDEX idx_reservations_venue_ends ON reservations');
        $this->addSql('DROP INDEX idx_reservations_payment_intent ON reservations');
        $this->addSql('ALTER TABLE reservations DROP checked_out_at');
        $this->addSql('ALTER TABLE shift_settings DROP break_gap_threshold_minutes, DROP datev_export');
        $this->addSql('ALTER TABLE time_clock_entries DROP pauses');
        $this->addSql('ALTER TABLE users DROP password_changed_at');
    }
}
