<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220231000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds the LOTS public podcast episode cache without changing existing briefing history.';
    }

    public function up(Schema $schema): void
    {
        $table = $schema->createTable('lots_podcast_episode');
        $table->addColumn('id', 'string', ['length' => 64]);
        $table->addColumn('show_id', 'string', ['length' => 32]);
        $table->addColumn('title', 'string', ['length' => 140]);
        $table->addColumn('url', 'string', ['length' => 255]);
        $table->addColumn('published_at', 'integer');
        $table->setPrimaryKey(['id']);
        $table->addIndex(['published_at'], 'IDX_LOTS_EPISODE_PUBLISHED_AT');
        $table->addIndex(['show_id', 'published_at'], 'IDX_LOTS_EPISODE_SHOW_DATE');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('lots_podcast_episode');
    }
}
