<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Security\PatronRoomAccess;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(public: true)]
final class PoliticalInnTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    public const int VERSION = 10;
    public const string TALK_SHOP = 'lots.innTalkShop';
    public const string CHESTER_MENU = 'lots.chesterMenu';

    public function __construct(
        private readonly CampaignContent $content,
        private readonly WealthHandler $wealth,
        private readonly InnPastimes $pastimes,
        private readonly ActionService $actions,
        private readonly LeahAdvice $leah,
        private readonly ?PatronRoomAccess $patronAccess = null,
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

    public static function isChesterMenu(?Stage $stage): bool
    {
        return $stage?->scene?->getProperty('lots.location') === 'inn'
            && $stage->getProperty(self::CHESTER_MENU) === true;
    }

    public function onSceneChange(): void
    {
        $this->stage->setProperty('lots.innVersion', self::VERSION);
        $world = $this->content->table('world.json');
        $inn = $this->content->location('inn');
        $operation = $this->action->getParameter('hospitality');
        // Rest actions use their own parameter but room challenges and failed
        // attempts should return to Chester's services, not the entrance.
        if ($operation === null && in_array($this->action->getParameter('lots.rest'), ['list-room', 'raid-room', 'sleep-room'], true)) {
            $operation = 'chester';
        }
        $chesterMenu = is_string($operation) && !in_array($operation, ['back-to-bar', 'leah', 'annalise', 'patron-room'], true);
        $this->stage->setProperty(self::CHESTER_MENU, $chesterMenu);
        $this->stage->setProperty(self::TALK_SHOP, false);
        if ($operation === null || $operation === 'back-to-bar') {
            if ($inn !== null) {
                $this->stage->addParagraph(new Paragraph(id: Stage::SceneText, text: $inn['description']));
            }
        } else {
            // The scene renderer adds the entrance paragraph on every action.
            // Only keep it when actually entering or returning to the bar.
            $this->stage->paragraphs = array_filter($this->stage->paragraphs,
                static fn (Paragraph $paragraph): bool => $paragraph->id !== Stage::SceneText);
        }
        $dialogue = $world['hospitality']['dialogue'];
        $labels = $inn['actions'] ?? $this->scene->templateConfig['lots.actions'];
        $this->stage->setProperty(PatronRoomAccess::INSIDE, false);
        if ($operation === 'patron-room') {
            if ($this->patronAccess?->allows($this->character)) {
                $this->stage->setProperty(PatronRoomAccess::INSIDE, true);
                $this->stage->title = 'Patreon Back Room';
                $this->stage->addParagraph(new Paragraph(id: Stage::SceneText,
                    text: 'Past the bar, there’s a quieter room with its own message board.'));
                $this->actions->resetActionGroups($this->stage);
                $this->offer('Back to the bar', 'back-to-bar');
                return;
            }
            $this->describe('patron', 'The back room requires a linked Discord account with an assigned role on The Strategists server.');
        }
        $day = $this->character->getProperty(NewDay::LastNewDayProperty, 0);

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
            $this->offer('Back to Chester', 'chester');
            return;
        }

        if ($chesterMenu) {
            $this->actions->resetActionGroups($this->stage);
            $this->offer('Back to the bar', 'back-to-bar');
        }

        if ($operation === 'chester') {
            $this->describe('chester', $dialogue['chester_greeting']);
        } elseif (in_array($operation, ['leah', 'annalise'], true)) {
            $this->leah->render($this->stage, $this->character);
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
                $this->describe('room', sprintf('Chester taps the ledger. “%d money for the room.”', $cost));
                $this->offer('Pay ' . $cost . ' money', 'pay-room');
            } else {
                $this->describe('room', str_replace('{{ cost }}', (string) $cost, $dialogue['chester_room_short']));
            }
        }

        if ($chesterMenu) {
            $this->offer($labels['socialize'], 'socialize');
            $this->offer($labels['room'], 'room');
            $this->pastimes->render($this->stage, $this->character, $operation);
        } else {
            $this->offer($labels['talk_chester'], 'chester');
            $this->offer($labels['talk_leah'] ?? 'Ask Leah about your next move', 'leah');
            $this->offer('Patreon Back Room', 'patron-room');
        }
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
