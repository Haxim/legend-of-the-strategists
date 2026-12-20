<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220012000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds campaign sleep records and renames Party Headquarters to Party War Chest.';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE campaign_sleep (
            character_id INT NOT NULL, account_id INT NOT NULL, level INT NOT NULL,
            shelter VARCHAR(8) NOT NULL, started_at INT NOT NULL, raided SMALLINT NOT NULL,
            raid_loss INT NOT NULL, PRIMARY KEY (character_id),
            INDEX IDX_CAMPAIGN_SLEEP_TARGET (shelter, raided, level, started_at),
            CONSTRAINT FK_CAMPAIGN_SLEEP_CHARACTER FOREIGN KEY (character_id) REFERENCES ' . chr(96) . 'character' . chr(96) . ' (id) ON DELETE CASCADE
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
        $this->renameLocation('Party Headquarters', 'Party War Chest');
    }

    public function down(Schema $schema): void
    {
        // Sleep data is used by active stage screens. Do not strand resting players.
        $this->abortIf((int) $this->connection->fetchOne('SELECT COUNT(*) FROM campaign_sleep') > 0,
            'Wake sleeping players before rolling back this feature.');
        $this->renameLocation('Party War Chest', 'Party Headquarters');
        $this->addSql('DROP TABLE campaign_sleep');
    }

    private function renameLocation(string $from, string $to): void
    {
        $this->addSql('UPDATE scene SET title = ? WHERE title = ? AND JSON_UNQUOTE(JSON_EXTRACT(properties, ?)) = ?',
            [$to, $from, '$."lots.location"', 'bank']);
        $this->addSql('UPDATE scene_connection c JOIN scene s ON s.id = c.target_scene_id
            SET c.source_label = ? WHERE c.source_label = ? AND JSON_UNQUOTE(JSON_EXTRACT(s.properties, ?)) = ?',
            [$to, $from, '$."lots.location"', 'bank']);
        $this->addSql('UPDATE scene_connection c JOIN scene s ON s.id = c.source_scene_id
            SET c.target_label = ? WHERE c.target_label = ? AND JSON_UNQUOTE(JSON_EXTRACT(s.properties, ?)) = ?',
            [$to, $from, '$."lots.location"', 'bank']);
    }
}
