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
    private const array RESULT_LABELS = ['hp' => 'credibility', 'xp' => 'XP', 'money' => 'money', 'turns' => 'turn'];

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
        $copy = $this->content->event($event['id']);
        if ($copy !== null) {
            $this->stage->addParagraph(new Paragraph(id: Stage::SceneText, text: $copy['description']));
        }
        $selected = $this->action->getParameter('choice');
        $wealth = $this->handlers->get(WealthHandler::class);
        $stats = $this->handlers->get(StatsHandler::class);
        $health = $this->handlers->get(HealthHandler::class);
        $character = $this->character;
        $eligible = $this->content->victories($character) >= $event['minimum_victories'];

        $before = [
            'hp' => $health->getHealth($character), 'xp' => $stats->getExperience($character),
            'money' => $wealth->getGold($character), 'turns' => $health->getTurns($character),
        ];
        $maxHealth = $health->getMaxHealth($character);
        if (!$health->isAlive($character)) {
            $this->stage->paragraphs = [new Paragraph('lots.event.exile', 'You are in political exile.')];
            $this->actions->resetActionGroups($this->stage);
            $this->specials->addReturnAction($this->stage);
            return;
        }
        $battleXp = $this->content->typicalWildernessXp($character);
        $battleMoney = $this->content->typicalWildernessMoney($character);
        foreach ($eligible ? $event['choices'] : [] as $choice) {
            $delta = self::scaledEffects($choice['effects'], $battleXp, $battleMoney, $maxHealth);
            $money = $before['money'] + ($delta['money'] ?? 0);
            $turns = $before['turns'] + ($delta['turns'] ?? 0);
            $affordable = $money >= 0 && $turns >= 0;
            if ($selected === $choice['id'] && $affordable) {
                $after = [
                    'hp' => max(1, min($maxHealth, $before['hp'] + ($delta['hp'] ?? 0))),
                    'xp' => max(0, $before['xp'] + ($delta['xp'] ?? 0)),
                    'money' => $money,
                    'turns' => $turns,
                ];
                $wealth->setGold($character, $after['money']);
                $stats->setExperience($character, $after['xp']);
                $health->setHealth($character, $after['hp']);
                $health->setTurns($character, $after['turns']);
                $choiceCopy = array_find($copy['choices'] ?? [], static fn (array $row): bool => $row['id'] === $choice['id']);
                $this->stage->paragraphs = [
                    new Paragraph(id: $event['id'] . '.result', text: $choiceCopy['result'] ?? $choice['result']),
                    new Paragraph(
                        id: $event['id'] . '.changes',
                        text: self::describeChanges($before, $after, ($delta['hp'] ?? 0) > 0 && $before['hp'] === $maxHealth,
                            ($delta['hp'] ?? 0) < 0 && $before['hp'] + $delta['hp'] <= 0),
                        kwargs: ['plainText' => true],
                    ),
                ];
                $this->actions->resetActionGroups($this->stage);
                $this->specials->addReturnAction($this->stage);
                return;
            }
            if ($affordable) {
                $this->stage->addAction(ActionGroup::EMPTY, new Action(
                    $this->scene, $choice['label'], ['choice' => $choice['id']],
                ));
            } else {
                $shortfalls = [];
                if ($money < 0) {
                    $shortfalls[] = -$money . ' more money';
                }
                if ($turns < 0) {
                    $shortfalls[] = -$turns . ($turns === -1 ? ' more turn' : ' more turns');
                }
                $this->stage->addParagraph(new Paragraph(id: $event['id'] . '.unavailable.' . $choice['id'],
                    text: $choice['label'] . ' requires ' . implode(' and ', $shortfalls) . '.',
                    kwargs: ['plainText' => true]));
            }
        }

        $this->specials->addReturnAction($this->stage);
    }

    /**
     * The authored values are relative weights: a substantial 30-XP choice
     * earns 1.5 ordinary fights, with lesser choices worth less and exceptional
     * choices capped at two. Costs and rewards track current battle earnings;
     * each authored HP point is 5% of maximum credibility.
     */
    private static function scaledEffects(array $effects, int $battleXp, int $battleMoney, int $maxHealth): array
    {
        if (($xp = $effects['xp'] ?? 0) !== 0) {
            $effects['xp'] = ($xp < 0 ? -1 : 1) * max(1,
                (int) round($battleXp * min(2, .5 + abs($xp) / 30)));
        }
        if (($money = $effects['money'] ?? 0) !== 0) {
            $denominator = $money > 0 ? 50 : 100;
            $effects['money'] = ($money < 0 ? -1 : 1) * max(1,
                (int) round($battleMoney * 1.5 * abs($money) / $denominator));
        }
        if (($hp = $effects['hp'] ?? 0) !== 0) {
            $effects['hp'] = ($hp < 0 ? -1 : 1) * max(1,
                (int) round($maxHealth * min(1, abs($hp) * .05)));
        }
        return $effects;
    }

    private static function describeChanges(array $before, array $after, bool $fullHealth, bool $nearDefeat): string
    {
        $changes = [];
        foreach (self::RESULT_LABELS as $key => $label) {
            $difference = $after[$key] - $before[$key];
            if ($difference !== 0) {
                $changes[] = ($difference < 0 ? '−' : '+') . abs($difference) . ' ' . $label
                    . ($key === 'turns' && abs($difference) !== 1 ? 's' : '');
            }
        }

        $result = $changes === [] ? 'Result: No stat changes.' : 'Result: ' . implode(', ', $changes) . '.';
        if ($fullHealth) {
            $result .= ' Your credibility was already full.';
        } elseif ($nearDefeat) {
            $result .= ' You barely kept your credibility intact.';
        }
        return $result;
    }
}
