<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds shared location commentary for the web and Discord game.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE scene_comment (
            id INT AUTO_INCREMENT NOT NULL, author_id INT NOT NULL,
            location VARCHAR(20) NOT NULL, body VARCHAR(400) NOT NULL,
            created_at DATETIME NOT NULL, PRIMARY KEY (id),
            INDEX IDX_LOTS_COMMENT_LOCATION (location, id),
            INDEX IDX_LOTS_COMMENT_AUTHOR (author_id, created_at),
            CONSTRAINT FK_LOTS_COMMENT_AUTHOR FOREIGN KEY (author_id) REFERENCES `character` (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE scene_comment');
    }
}
