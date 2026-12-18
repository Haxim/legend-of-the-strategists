<?php
declare(strict_types=1);

namespace LotGD2\Command;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Battle\ProtoBuff;
use LotGD2\Entity\Character\SpecialtySkill;
use LotGD2\Entity\Mapped\Race;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Specialty;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Scene\SceneTemplate\FightTemplate;
use LotGD2\Game\Scene\SceneTemplate\PoliticalEventTemplate;
use LotGD2\Game\Scene\SceneTemplate\PoliticalInnTemplate;
use LotGD2\Game\Scene\SceneTemplate\PoliticalWorldTemplate;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'lots:content:import', description: 'Apply the Strategists content to the existing game')]
final class ContentImportCommand extends Command
{
    private const array ORIGINAL_SCENES = [
        'village' => 'Village square', 'forest' => 'The forest', 'healer' => "Healer's Hut",
        'weapons' => "MightyE's weapon shop", 'armors' => 'Pegasus armor', 'bank' => 'Ye Olde Bank',
        'training' => "Bluspring's Warrior Training", 'dragon' => 'Seek out the Green Dragon', 'inn' => "The Boar's Head Inn",
    ];

    public function __construct(private readonly EntityManagerInterface $entityManager, private readonly CampaignContent $content)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->entityManager->wrapInTransaction(function (): void {
            $world = $this->content->table('world.json');
            $repository = $this->entityManager->getRepository(Scene::class);
            $existing = $repository->findAll();
            $stableKeys = [];
            foreach ($existing as $scene) {
                $key = $scene->properties['lots.location'] ?? $scene->properties['lots.event'] ?? null;
                if ($key !== null) {
                    $stableKeys[$key] = $scene;
                }
            }
            $locations = [];
            foreach ($world['locations'] as $location) {
                $key = $location['upstream_key'];
                $scene = $stableKeys[$key] ?? null;
                if ($scene === null && isset(self::ORIGINAL_SCENES[$key])) {
                    $scene = $repository->findOneBy(['title' => self::ORIGINAL_SCENES[$key]])
                        ?? throw new \RuntimeException('Cannot identify existing scene ' . self::ORIGINAL_SCENES[$key]);
                }
                $scene ??= new Scene(templateClass: PoliticalWorldTemplate::class);
                $scene->properties = [...($scene->properties ?? []), 'lots.location' => $key];
                $scene->title = $location['name'];
                $scene->tags = array_values(array_unique([...($scene->tags ?? []), 'lots.' . $key]));
                $scene->description = $location['description'];
                if ($key === 'village') {
                    $scene->properties = [...$scene->properties, 'lots.opening' => $world['opening']];
                }
                foreach ($scene->actionGroups as $group) {
                    $group->title = $location['groups'][$group->sorting] ?? $group->title;
                }
                $this->configureScene($scene, $key, $location);
                $this->entityManager->persist($scene);
                $locations[$key] = $scene;
            }

            foreach (['news', 'halloffame', 'graveyard'] as $key) {
                $this->connect($locations['village'], $locations[$key]);
            }
            $this->connect($locations['graveyard'], $locations['resurrection']);
            foreach ($locations as $scene) {
                foreach ($scene->sourcedConnections as $connection) {
                    if (isset($connection->targetScene->properties['lots.location'])) {
                        $targetKey = $connection->targetScene->properties['lots.location'];
                        $connection->sourceLabel = $targetKey === 'dragon'
                            ? $world['locations'][1]['actions']['boss'] : $connection->targetScene->title;
                        $connection->targetLabel = $scene->title;
                    }
                }
            }

            foreach ($this->content->table('events.json') as $event) {
                $scene = $stableKeys[$event['id']] ?? new Scene();
                $scene->properties = ['lots.event' => $event['id']];
                $scene->title = $event['title'];
                $scene->description = $event['description'];
                $scene->templateClass = PoliticalEventTemplate::class;
                $scene->templateConfig = $event;
                $scene->tags = [PoliticalEventTemplate::TAG];
                $this->entityManager->persist($scene);
            }
            $this->importParties();
            $this->importSpecialties();
        });
        $output->writeln('<info>Strategists content applied.</info>');
        return self::SUCCESS;
    }

    private function connect(Scene $source, Scene $target): void
    {
        foreach ($source->sourcedConnections as $connection) {
            if ($connection->targetScene === $target) {
                return;
            }
        }
        $this->entityManager->persist($source->connectTo($target));
    }

    private function configureScene(Scene $scene, string $key, array $location): void
    {
        $config = $scene->templateConfig ?? [];
        switch ($key) {
            case 'forest':
                $config['searchFightAction'] = $location['actions']['normal'];
                $config['searchSlummingAction'] = $location['actions']['easy'];
                $config['searchThrillseekingAction'] = $location['actions']['hard'];
                break;
            case 'weapons':
            case 'armors':
                $config['text']['peruse'] = $location['shop_text'];
                $config['text']['buy'] = $location['purchase_text'];
                $config['text']['itemNotFound'] = 'That tactic is unavailable. Browse the current campaign stock.';
                $config['text']['notEnoughGold'] = 'You need more money for that tactic.';
                break;
            case 'bank':
                $config['text']['deposit'] = 'You deposit {{ amount }}. Your account balance is {{ goldInBank }}.';
                $config['text']['withdraw'] = 'You withdraw {{ amount }}. Your account balance is {{ goldInBank }}.';
                break;
            case 'healer':
                $config['actionGroupPotionTitle'] = 'Credibility';
                $config['actionCompleteHealingTitle'] = 'Restore credibility';
                $config['text'] = [
                    'onEntryAndDamaged' => 'Restore your credibility for {{ price }} money.',
                    'onEntryAndOverhealed' => 'Your credibility has returned to its usual maximum.',
                    'onEntryAndHealthy' => 'Your credibility is already at full strength.',
                    'onHealEnoughGold' => $location['heal_text'],
                    'onHealAlert' => 'Credibility recovered: {{ amount }}.',
                    'onHealNotEnoughGold' => 'You need {{ price }} money for that option.',
                ];
                break;
            case 'training':
                $config['campLeader'] = $location['proprietor'];
                $config['text'] = [
                    'maxLevelReached' => 'You are ready for the final challenge.',
                    'askExperience' => '{{ master.name }} requires {{ requiredExperience }} experience. You have {{ experience }}.',
                    'seenMaster' => 'Your mentor has already reviewed your work today.',
                    'absoluteDefeat' => 'You need more experience before you can challenge {{ master.name }}.',
                ];
                break;
            case 'inn':
                $scene->templateClass = PoliticalInnTemplate::class;
                $config['lots.actions'] = $location['actions'];
                break;
            case 'graveyard':
                $scene->templateClass = FightTemplate::class;
                $config['searchFightAction'] = $location['actions']['normal'];
                $config['searchThrillseekingAction'] = $location['actions']['hard'];
                $config['specialChance'] = 0;
                break;
        }
        $scene->templateConfig = $config;
    }

    private function importParties(): void
    {
        $originalNames = ['liberal' => 'Dwarf', 'conservative' => 'Troll', 'ndp' => 'Human', 'bloc' => 'Elf', 'green' => 'Lizard'];
        $repository = $this->entityManager->getRepository(Race::class);
        foreach ($this->content->table('parties.json') as $party) {
            $race = $repository->findOneBy(['name' => $party['name']])
                ?? $repository->findOneBy(['name' => $originalNames[$party['id']]])
                ?? throw new \RuntimeException('Cannot identify existing party slot ' . $party['id']);
            $race->name = $party['name'];
            $race->description = $party['description'];
            $race->selectionText = $party['description'];
            $race->configuration = $party['configuration'];
        }
    }

    private function importSpecialties(): void
    {
        $repository = $this->entityManager->getRepository(Specialty::class);
        $messageFields = [
            'start' => 'startMessage', 'end' => 'endMessage', 'round' => 'roundMessage',
            'success' => 'effectSuccessMessage', 'miss' => 'noEffectMessage', 'failure' => 'effectFailsMessage',
        ];
        foreach ($this->content->table('specialties.json') as $row) {
            $specialty = $repository->findOneBy(['name' => $row['name']])
                ?? $repository->findOneBy(['name' => $row['upstream']])
                ?? throw new \RuntimeException('Cannot identify existing specialty ' . $row['upstream']);
            $specialty->name = $row['name'];
            $specialty->description = $row['description'];
            $specialty->selectionText = $row['description'];
            $skills = $specialty->skills;
            foreach ($row['skills'] as $index => $skill) {
                $previous = $skills[$index];
                if (!in_array($previous->name, [$skill['upstream'], $skill['name']], true)) {
                    throw new \RuntimeException('Unexpected specialty skill at index ' . $index . ': ' . $previous->name);
                }
                $buff = get_object_vars($previous->buff);
                $buff['name'] = $skill['name'];
                foreach ($messageFields as $key => $field) {
                    $buff[$field] = $skill[$key] ?? null;
                }
                if ($previous->buff->goodGuyRegeneration !== 0) {
                    $buff['effectSuccessMessage'] = str_replace('{{ damage }}', '{{ amount }}', $skill['success'] ?? '');
                    $buff['effectFailsMessage'] = $skill['miss'] ?? null;
                }
                $buff['newDayMessage'] = null;
                $skills[$index] = new SpecialtySkill($skill['name'], $previous->costs, new ProtoBuff(...$buff));
            }
            $specialty->skills = $skills;
        }
    }
}
