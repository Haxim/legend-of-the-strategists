<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Updates the old 30-turn Wilderness setting to 15, preserving other overrides and active cycles.';
    }

    public function up(Schema $schema): void
    {
        $this->replaceStoredDefault(30, 15);
    }

    public function down(Schema $schema): void
    {
        $this->replaceStoredDefault(15, 30);
    }

    private function replaceStoredDefault(int $from, int $to): void
    {
        $this->addSql(<<<'SQL'
            UPDATE game_state SET state = ?
            WHERE name = 'lotgd2_gameSetting_defaultTurns' AND type = 'setting'
                AND JSON_UNQUOTE(JSON_EXTRACT(state, '$."__"')) = ?
            SQL, [json_encode(['__' => $to], JSON_THROW_ON_ERROR), (string) $from]);
    }
}
