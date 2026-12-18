<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds Discord account identities and per-account character ownership.';
    }

    public function isTransactional(): bool
    {
        return false; // MariaDB commits ALTER TABLE implicitly.
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `user` ADD discord_id VARCHAR(20) DEFAULT NULL, ADD UNIQUE INDEX UNIQ_LOTS_DISCORD_ID (discord_id)');
        $this->addSql('ALTER TABLE `character` ADD account_id INT DEFAULT NULL, ADD INDEX IDX_LOTS_CHARACTER_ACCOUNT (account_id)');
        $this->addSql('ALTER TABLE `character` ADD CONSTRAINT FK_LOTS_CHARACTER_ACCOUNT FOREIGN KEY (account_id) REFERENCES `user` (id)');
        // On the seeded installation the existing pool belongs to the test administrator.
        $this->addSql("UPDATE `character` c JOIN `user` u ON u.email = 'admin@example.com' AND JSON_CONTAINS(u.roles, JSON_QUOTE('ROLE_ADMIN')) SET c.account_id = u.id WHERE c.account_id IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE `character` DROP FOREIGN KEY FK_LOTS_CHARACTER_ACCOUNT');
        $this->addSql('ALTER TABLE `character` DROP INDEX IDX_LOTS_CHARACTER_ACCOUNT, DROP account_id');
        $this->addSql('ALTER TABLE `user` DROP INDEX UNIQ_LOTS_DISCORD_ID, DROP discord_id');
    }
}
