<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220044000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Renames the existing town hub to The Public Square without changing its ID or character state.';
    }

    public function up(Schema $schema): void
    {
        $this->rename('The Political District', 'The Public Square');
    }

    public function down(Schema $schema): void
    {
        $this->rename('The Public Square', 'The Political District');
    }

    private function rename(string $old, string $new): void
    {
        $hub = <<<'SQL'
            JSON_UNQUOTE(JSON_EXTRACT(properties, '$."lots.location"')) = 'village'
            SQL;
        $this->addSql("UPDATE scene SET title = ? WHERE title = ? AND {$hub}", [$new, $old]);
        $this->addSql("UPDATE stage SET title = ? WHERE title = ? AND scene_id IN (SELECT id FROM scene WHERE {$hub})", [$new, $old]);
        $oldReturn = 'Return to ' . lcfirst($old);
        $newReturn = 'Return to ' . lcfirst($new);

        foreach (['source_label' => 'target_scene_id', 'target_label' => 'source_scene_id'] as $label => $destination) {
            $this->addSql("UPDATE scene_connection SET {$label} = CASE WHEN {$label} = ? THEN ? ELSE ? END
                WHERE {$label} IN (?, ?) AND {$destination} IN (SELECT id FROM scene WHERE {$hub})",
                [$old, $new, $newReturn, $old, $oldReturn]);
        }
        // These are generated action titles, not arbitrary player-authored text. Keep stored action IDs intact.
        foreach ([$old => $new, $oldReturn => $newReturn] as $from => $to) {
            $needle = '"title":"' . $from . '"';
            $replacement = '"title":"' . $to . '"';
            $this->addSql('UPDATE stage SET action_groups = REPLACE(action_groups, ?, ?) WHERE action_groups LIKE ?',
                [$needle, $replacement, '%' . $needle . '%']);
        }
    }
}
