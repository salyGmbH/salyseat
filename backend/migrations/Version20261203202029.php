<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Auto-generated Migration: Please modify to your needs!
 */
final class Version20261203202029 extends AbstractMigration
{
    public function getDescription(): string
    {
        return '360°-Rundgang (tour_scenes) und "Was ist neu"-Ankündigungen (announcements, announcement_dismissals)';
    }

    public function up(Schema $schema): void
    {
        // this up() migration is auto-generated, please modify it to your needs
        $this->addSql('CREATE TABLE announcement_dismissals (id BINARY(16) NOT NULL, dismissed_at DATETIME NOT NULL, announcement_id BINARY(16) NOT NULL, user_id BINARY(16) NOT NULL, UNIQUE INDEX uq_announcement_dismissal (announcement_id, user_id), INDEX IDX_90568D1D913AEA17 (announcement_id), INDEX IDX_90568D1DA76ED395 (user_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE announcements (id BINARY(16) NOT NULL, title VARCHAR(140) NOT NULL, body LONGTEXT NOT NULL, category VARCHAR(20) NOT NULL, images JSON DEFAULT NULL, published_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, INDEX idx_announcements_published (published_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('CREATE TABLE tour_scenes (id BINARY(16) NOT NULL, name VARCHAR(80) NOT NULL, image_url VARCHAR(255) NOT NULL, preview_url VARCHAR(255) NOT NULL, position INT NOT NULL, is_start TINYINT NOT NULL, initial_yaw DOUBLE PRECISION NOT NULL, initial_pitch DOUBLE PRECISION NOT NULL, links JSON NOT NULL, table_markers JSON DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, tenant_id BINARY(16) NOT NULL, venue_id BINARY(16) NOT NULL, INDEX idx_tour_scenes_tenant (tenant_id), INDEX idx_tour_scenes_venue_pos (venue_id, position), INDEX IDX_485F6AC440A73EBA (venue_id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4');
        $this->addSql('ALTER TABLE announcement_dismissals ADD CONSTRAINT FK_90568D1D913AEA17 FOREIGN KEY (announcement_id) REFERENCES announcements (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE announcement_dismissals ADD CONSTRAINT FK_90568D1DA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tour_scenes ADD CONSTRAINT FK_485F6AC49033212A FOREIGN KEY (tenant_id) REFERENCES tenants (id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE tour_scenes ADD CONSTRAINT FK_485F6AC440A73EBA FOREIGN KEY (venue_id) REFERENCES venues (id) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        // this down() migration is auto-generated, please modify it to your needs
        $this->addSql('ALTER TABLE announcement_dismissals DROP FOREIGN KEY FK_90568D1D913AEA17');
        $this->addSql('ALTER TABLE announcement_dismissals DROP FOREIGN KEY FK_90568D1DA76ED395');
        $this->addSql('ALTER TABLE tour_scenes DROP FOREIGN KEY FK_485F6AC49033212A');
        $this->addSql('ALTER TABLE tour_scenes DROP FOREIGN KEY FK_485F6AC440A73EBA');
        $this->addSql('DROP TABLE announcement_dismissals');
        $this->addSql('DROP TABLE announcements');
        $this->addSql('DROP TABLE tour_scenes');
    }
}
