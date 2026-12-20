<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Game\Stage\ActionService;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(public: true)]
final class PoliticalEventTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    public const string TAG = 'lots.political-event';
    private const array LIVE_COPY = [
        'carter-call', 'shannon-brief', 'zain-chair', 'corey-model', 'haxim-export',
        'bop', 'live-show', 'chester-after-hours',
    ];

    public function __construct(
        private readonly CampaignContent $content,
        private readonly HandlerRegistry $handlers,
        private readonly SpecialService $specials,
        private readonly ActionService $actions,
    ) {
    }

    public function onSceneChange(): void
    {
        $event = $this->scene->templateConfig;
        // Read authored flavour on render so already-imported scenes get text fixes without
        // reimporting or changing their stored choices, requirements or effects.
        $copy = in_array($event['id'], self::LIVE_COPY, true)
            ? $this->content->event($event['id'])
            : null;
        if ($copy !== null) {
            $this->stage->addParagraph(new Paragraph(id: Stage::SceneText, text: $copy['description']));
        }
        $selected = $this->action->getParameter('choice');
        $wealth = $this->handlers->get(WealthHandler::class);
        $stats = $this->handlers->get(StatsHandler::class);
        $health = $this->handlers->get(HealthHandler::class);
        $character = $this->character;
        $eligible = $this->content->victories($character) >= $event['minimum_victories'];

        foreach ($eligible ? $event['choices'] : [] as $choice) {
            $delta = $choice['effects'];
            $money = $wealth->getGold($character) + ($delta['money'] ?? 0);
            $turns = $health->getTurns($character) + ($delta['turns'] ?? 0);
            $affordable = $money >= 0 && $turns >= 0;
            if ($selected === $choice['id'] && $affordable) {
                $wealth->setGold($character, $money);
                $stats->setExperience($character, max(0, $stats->getExperience($character) + ($delta['xp'] ?? 0)));
                $health->setHealth($character, max(0, min($health->getMaxHealth($character),
                    $health->getHealth($character) + ($delta['hp'] ?? 0))));
                $health->setTurns($character, $turns);
                $choiceCopy = array_find($copy['choices'] ?? [], static fn (array $row): bool => $row['id'] === $choice['id']);
                $this->stage->paragraphs = [new Paragraph(
                    id: $event['id'] . '.result', text: $choiceCopy['result'] ?? $choice['result'],
                )];
                $this->actions->resetActionGroups($this->stage);
                $this->specials->addReturnAction($this->stage);
                return;
            }
            if ($affordable) {
                $this->stage->addAction(ActionGroup::EMPTY, new Action(
                    $this->scene, $choice['label'], ['choice' => $choice['id']],
                ));
            } else {
                $this->stage->addParagraph(new Paragraph(id: $event['id'] . '.unavailable.' . $choice['id'],
                    text: '{{ label }} requires more money or turns.', context: ['label' => $choice['label']]));
            }
        }

        $this->specials->addReturnAction($this->stage);
    }
}
