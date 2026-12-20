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
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(public: true)]
final class PoliticalInnTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    public const int VERSION = 6;
    public const string TALK_SHOP = 'lots.innTalkShop';

    public function __construct(
        private readonly CampaignContent $content,
        private readonly WealthHandler $wealth,
        private readonly InnPastimes $pastimes,
        private readonly ActionService $actions,
        private readonly AnnaliseAdvice $annalise,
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
        $labels = $inn['actions'] ?? $this->scene->templateConfig['lots.actions'];
        $operation = $this->action->getParameter('hospitality');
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
            $this->offer('Back to the bar', 'back-to-bar');
            return;
        }

        if ($operation === 'chester') {
            $this->describe('chester', $dialogue['chester_greeting']);
        } elseif ($operation === 'annalise') {
            $this->annalise->render($this->stage, $this->character);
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
