<?php
declare(strict_types=1);

namespace DoctrineMigrations\Dev;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use LotGD2\Game\Scene\SceneTemplate\ForestDiscoveryTemplate;

final class Version20261220024000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Adds two rare forest discoveries without adding map connections.';
    }

    public function up(Schema $schema): void
    {
        $scenes = [
            'flowers' => [
                'Field of Flowers',
                'The trees give way to wildflowers and a bench. Somebody left a note: “Nothing needs a statement right now.”',
            ],
            'stalkinghorse' => [
                'Stalkinghorse Tavern',
                'A horse on the sign has been crossed out and redrawn as a dark horse. Inside, Chance polishes a glass and says, “If anybody asks, this is not a leadership bid.”',
            ],
        ];

        foreach ($scenes as $key => [$title, $description]) {
            $this->addSql(<<<'SQL'
                INSERT INTO scene (title, description, template_class, template_config, default_scene, tags, properties)
                SELECT ?, ?, ?, NULL, 0, ?, ?
                WHERE NOT EXISTS (
                    SELECT 1 FROM scene WHERE JSON_UNQUOTE(JSON_EXTRACT(properties, '$."lots.location"')) = ?
                )
                SQL, [
                $title, $description, ForestDiscoveryTemplate::class,
                json_encode(['lots.' . $key, 'lots.rare-discovery'], JSON_THROW_ON_ERROR),
                json_encode(['lots.location' => $key, 'lots.event' => 'rare-' . $key], JSON_THROW_ON_ERROR),
                $key,
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        // A player might be in one of the new scenes. Do not clear their stage on rollback.
        $this->throwIrreversibleMigrationException();
    }
}
