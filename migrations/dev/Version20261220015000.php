<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220015000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tracks shared web and Discord character presence.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE character_presence (
            character_id INT NOT NULL, last_active INT NOT NULL, PRIMARY KEY (character_id),
            INDEX IDX_CHARACTER_PRESENCE_TIME (last_active),
            CONSTRAINT FK_CHARACTER_PRESENCE_CHARACTER FOREIGN KEY (character_id) REFERENCES ' . chr(96) . 'character' . chr(96) . ' (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE character_presence');
    }
}
