<?php
declare(strict_types=1);
namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add character-private in-game mail and public Morning Briefing history.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE lots_mail (
            id INT AUTO_INCREMENT NOT NULL, recipient_id INT NOT NULL, sender_id INT DEFAULT NULL,
            sender_name VARCHAR(50) NOT NULL, subject VARCHAR(70) NOT NULL, body VARCHAR(1200) NOT NULL,
            posted_at INT NOT NULL, read_at INT DEFAULT NULL, system_message TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id), INDEX IDX_LOTS_MAIL_INBOX (recipient_id, id),
            INDEX IDX_LOTS_MAIL_UNREAD (recipient_id, read_at), INDEX IDX_LOTS_MAIL_SENT (sender_id, posted_at),
            CONSTRAINT FK_LOTS_MAIL_RECIPIENT FOREIGN KEY (recipient_id) REFERENCES `character` (id) ON DELETE CASCADE,
            CONSTRAINT FK_LOTS_MAIL_SENDER FOREIGN KEY (sender_id) REFERENCES `character` (id) ON DELETE SET NULL
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->addSql('CREATE TABLE lots_briefing (
            id INT AUTO_INCREMENT NOT NULL, kind VARCHAR(16) NOT NULL, story VARCHAR(240) NOT NULL,
            posted_at INT NOT NULL, PRIMARY KEY (id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool) $this->connection->fetchOne('SELECT EXISTS(SELECT 1 FROM lots_mail)') ||
            (bool) $this->connection->fetchOne('SELECT EXISTS(SELECT 1 FROM lots_briefing)'),
            'Export and preserve correspondence and briefing history before rolling back.');
        $this->addSql('DROP TABLE lots_briefing');
        $this->addSql('DROP TABLE lots_mail');
    }
}
