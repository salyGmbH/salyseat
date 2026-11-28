<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261128193231 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE guests ADD marketing_opt_out TINYINT DEFAULT 0 NOT NULL, ADD last_win_back_email_sent_at DATETIME DEFAULT NULL');
        $this->addSql('ALTER TABLE reservations ADD deposit_required TINYINT DEFAULT 0 NOT NULL, ADD deposit_risk_score SMALLINT DEFAULT NULL');
        $this->addSql('ALTER TABLE shift_settings ADD guests_per_staff_per_hour SMALLINT UNSIGNED DEFAULT 8 NOT NULL');
        $this->addSql('ALTER TABLE tenants ADD bank_details JSON DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE guests DROP marketing_opt_out, DROP last_win_back_email_sent_at');
        $this->addSql('ALTER TABLE reservations DROP deposit_required, DROP deposit_risk_score');
        $this->addSql('ALTER TABLE shift_settings DROP guests_per_staff_per_hour');
        $this->addSql('ALTER TABLE tenants DROP bank_details');
    }
}
