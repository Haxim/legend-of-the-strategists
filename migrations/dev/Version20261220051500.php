<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220051500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds a bounded exclusive PvP challenge to each sleeping character.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE campaign_sleep ADD challenger_id INT DEFAULT NULL, ADD challenge_until INT DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE campaign_sleep DROP challenger_id, DROP challenge_until');
    }
}
