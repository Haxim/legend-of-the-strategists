<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223190500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Preserve the last activity from an earlier news cycle for returning-player bonuses.';
    }

    public function up(Schema $schema): void
    {
        $schema->getTable('character_presence')->addColumn('previous_active', 'integer', ['notnull' => false]);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('character_presence')->dropColumn('previous_active');
    }
}
