<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\CharmHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Stage\ActionService;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(public: true)]
final class PoliticalInnTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    public const int VERSION = 5;
    public const string TALK_SHOP = 'lots.innTalkShop';

    private const array RAPPORT = [
        'introduce' => [2, 4],
        'talk_strategy' => [4, 7],
        'offer_coffee' => [7, 11],
        'ask_introduction' => [11, 14],
    ];

    public function __construct(
        private readonly CampaignContent $content,
        private readonly CharmHandler $charm,
        private readonly WealthHandler $wealth,
        private readonly DiceBagInterface $dice,
        private readonly InnPastimes $pastimes,
        private readonly ActionService $actions,
    ) {
    }

    public static function roomPrice(int $level): int
    {
        return (int) round($level * (10 + log($level)));
    }

    public static function isTalkingShop(?Stage $stage): bool
    {
        return $stage?->scene?->getProperty('lots.location') === 'inn'
            && $stage->getProperty(self::TALK_SHOP) === true;
    }

    public function onSceneChange(): void
    {
        $this->stage->setProperty('lots.innVersion', self::VERSION);
        $world = $this->content->table('world.json');
        $inn = $this->content->location('inn');
        if ($inn !== null) {
            $this->stage->addParagraph(new Paragraph(id: Stage::SceneText, text: $inn['description']));
        }
        $dialogue = $world['hospitality']['dialogue'];
        $labels = $this->scene->templateConfig['lots.actions'];
        $operation = $this->action->getParameter('hospitality');
        $day = $this->character->getProperty(NewDay::LastNewDayProperty, 0);
        $used = $this->character->getProperty('lots.networkDay', -1) === $day;

        $talkingShop = $operation === 'socialize' || (is_string($operation) && isset($dialogue['shop_talk_topics'][$operation]));
        $this->stage->setProperty(self::TALK_SHOP, $talkingShop);
        if ($talkingShop) {
            $this->actions->resetActionGroups($this->stage);
            $this->describe('chester', $dialogue['shop_talk_topics'][$operation]['answer'] ?? $dialogue['chester_talk_shop']);
            foreach ($dialogue['shop_talk_topics'] as $topic => $copy) {
                if ($topic !== $operation) {
                    $this->offer($copy['label'], $topic);
                }
            }
            $this->offer('Back to the bar', 'back-to-bar');
            return;
        }

        if ($operation === 'chester') {
            $this->describe('chester', $dialogue['chester_greeting']);
        } elseif ($operation === 'annalise') {
            $this->describe('annalise', $dialogue['greeting']);
            if (!$used) {
                foreach ($dialogue['actions'] as $choice) {
                    $this->offer($choice['label'], $choice['id']);
                }
            } else {
                $this->describe('used', $dialogue['actions'][0]['failure']);
            }
        } elseif (is_string($operation) && isset(self::RAPPORT[$operation])) {
            foreach ($dialogue['actions'] as $choice) {
                if ($choice['id'] !== $operation) {
                    continue;
                }
                [$chanceThreshold, $rewardCap] = self::RAPPORT[$operation];
                $rapport = max(0, $this->charm->getCharm($this->character));
                $success = !$used && $this->dice->pseudoBell($rapport, $chanceThreshold) >= $chanceThreshold;
                if (!$used) {
                    $this->character->setProperty('lots.networkDay', $day);
                    if ($success && $rapport < $rewardCap) {
                        $this->charm->addCharm($this->character, 1);
                    }
                }
                $this->describe($operation, $choice[$success ? 'success' : 'failure']);
                break;
            }
        } elseif ($operation === 'room' || $operation === 'pay-room') {
            $cost = self::roomPrice($this->character->level);
            $paid = $this->character->getProperty('lots.roomDay', -1) === $day;
            $affordable = $this->wealth->getGold($this->character) >= $cost;
            if ($operation === 'pay-room' && !$paid && $affordable) {
                $this->wealth->removeGold($this->character, $cost);
                $this->character->setProperty('lots.roomDay', $day);
                $paid = true;
            }
            if ($paid) {
                $this->describe('room', $dialogue['chester_room_ready']);
            } elseif ($affordable) {
                $this->offer('Pay ' . $cost . ' money', 'pay-room');
            } else {
                $this->describe('room', str_replace('{{ cost }}', (string) $cost, $dialogue['chester_room_short']));
            }
        }

        $this->offer($labels['talk_chester'], 'chester');
        $this->offer($labels['talk_annalise'], 'annalise');
        $this->offer($labels['socialize'], 'socialize');
        $this->offer($labels['room'], 'room');
        $this->pastimes->render($this->stage, $this->character, is_string($operation) ? $operation : null);
    }

    private function describe(string $id, string $text): void
    {
        $this->stage->addParagraph(new Paragraph(id: 'lots.inn.' . $id, text: $text));
    }

    private function offer(string $label, string $operation): void
    {
        $this->stage->addAction(ActionGroup::EMPTY, new Action($this->scene, $label, ['hospitality' => $operation]));
    }
}
