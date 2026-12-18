<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\CharmHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBagInterface;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(public: true)]
final class PoliticalInnTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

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
    ) {
    }

    public function onSceneChange(): void
    {
        $this->stage->setProperty('lots.innVersion', 1);
        $hospitality = $this->content->table('world.json')['hospitality'];
        $dialogue = $hospitality['dialogue'];
        $labels = $this->scene->templateConfig['lots.actions'];
        $operation = $this->action->getParameter('hospitality');
        $day = $this->character->getProperty(NewDay::LastNewDayProperty, 0);
        $used = $this->character->getProperty('lots.networkDay', -1) === $day;

        if ($operation === 'chester' || $operation === 'socialize') {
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
        } elseif (isset(self::RAPPORT[$operation])) {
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
            $cost = (int) round($this->character->level * (10 + log($this->character->level)));
            $paid = $this->character->getProperty('lots.roomDay', -1) === $day;
            $affordable = $this->wealth->getGold($this->character) >= $cost;
            if ($operation === 'pay-room' && !$paid && $affordable) {
                $this->wealth->removeGold($this->character, $cost);
                $this->character->setProperty('lots.roomDay', $day);
                $paid = true;
            }
            if ($paid) {
                $this->describe('room', 'Your room is available for the rest of this news cycle.');
            } elseif ($affordable) {
                $this->offer('Pay ' . $cost . ' money', 'pay-room');
            } else {
                $this->describe('room', 'You need ' . $cost . ' money to rent a room.');
            }
        }

        $this->offer($labels['talk_chester'], 'chester');
        $this->offer($labels['talk_annalise'], 'annalise');
        $this->offer($labels['socialize'], 'socialize');
        $this->offer($labels['room'], 'room');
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
