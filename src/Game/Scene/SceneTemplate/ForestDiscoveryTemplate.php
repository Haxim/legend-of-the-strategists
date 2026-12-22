<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Specialty;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Scene\SpecialService;
use LotGD2\Repository\SpecialtyRepository;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(public: true)]
final class ForestDiscoveryTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    private const string FlowerRewardCycle = 'lots.flowersRewardCycle';
    private const string DiscoveryAction = 'lots.discovery';

    public function __construct(
        private readonly HealthHandler $health,
        private readonly SpecialtyHandler $specialties,
        private readonly SpecialtyRepository $specialtyRepository,
        private readonly SpecialService $specials,
        private readonly RivalDossiers $dossiers,
    ) {
    }

    public function onSceneChange(): void
    {
        if ($this->health->isAlive($this->character)) {
            match ($this->scene->getProperty('lots.location')) {
                'flowers' => $this->restAmongFlowers(),
                'stalkinghorse' => $this->offerTavernActions(),
                default => null,
            };
        }

        $this->specials->addReturnAction($this->stage, $this->stage->getProperty(SpecialService::BusVisit)
            ? 'Return to the Public Square' : 'Return to the Political Wilderness');
    }

    private function restAmongFlowers(): void
    {
        $newsCycle = (int) $this->character->getProperty(NewDay::LastNewDayProperty, 0);
        if ($this->character->getProperty(self::FlowerRewardCycle) === $newsCycle) {
            $this->describe('flowers', 'The flowers are still here. You already took your breather this news cycle.');
            return;
        }

        $this->character->setProperty(self::FlowerRewardCycle, $newsCycle);
        $before = $this->health->getHealth($this->character);
        if ($before < $this->health->getMaxHealth($this->character)) {
            $this->health->heal($this->character);
        }
        $recovered = $this->health->getHealth($this->character) - $before;
        $this->health->addTurns($this->character, 1);
        $this->describe('flowers', 'For once, nobody asks you to respond by deadline. Result: '
            . ($recovered > 0 ? '+' . $recovered . ' credibility, +1 turn.' : '+1 turn. Your credibility was already full.'));
    }

    private function offerTavernActions(): void
    {
        $this->stage->addParagraph(new Paragraph(
            id: Stage::SceneText,
            text: 'You find Corey Hogan at a corner table in the Stalkinghorse, looking at electoral results. He looks up.'
                . "\n\n“Okay, so what are we trying to accomplish here?”",
        ));
        $operation = $this->action->getParameter(self::DiscoveryAction);
        if ($operation === 'colours') {
            $this->describe('colours', '“Well, the first thing I would say is that colour is useful for communicating information. It’s not a substitute for information.”'
                . "\n\nCorey shows you how to format your messages. "
                . 'Use ``4 for `4red`0, ``2 for `2green`0 and ``0 to reset. Example: ``4red``0 prints `4red`0. Two backticks (````) print one literal backtick.');
        } elseif ($operation === 'choose-specialty') {
            $id = $this->action->getParameter('lots.discoverySpecialty');
            $specialty = is_int($id) && $id > 0 ? $this->specialtyRepository->find($id) : null;
            if ($specialty instanceof Specialty && !$this->specialties->hasMainSpecialty($this->character, $specialty)) {
                $this->specialties->setMainSpecialty($this->character, $specialty);
                $this->stage->addParagraph(new Paragraph(id: 'lots.discovery.specialty',
                    text: '“Okay. That doesn’t mean you suddenly don’t know how to do the other stuff.”'
                        . "\n\nYour main specialty is now {{ specialty }}. Your existing training and uses are retained. Your daily specialty bonus changes next news cycle.",
                    context: ['specialty' => $specialty->name]));
            }
        } elseif ($operation === 'specialties') {
            $this->describe('specialties', '“Look, the skills that got you here aren’t necessarily the skills that are going to get you to where you want to go. So what’s the problem you’re trying to solve?”');
            foreach ($this->specialtyRepository->findBy([], ['name' => 'ASC']) as $specialty) {
                if ($specialty->id !== null && !$this->specialties->hasMainSpecialty($this->character, $specialty)) {
                    $this->offer('Switch to ' . $specialty->name, 'choose-specialty', $specialty->id);
                }
            }
        }

        $this->offer('Ask Corey about colour codes', 'colours');
        $this->offer('Rethink your specialty', 'specialties');
        $this->dossiers->render($this->stage, $this->action);
    }

    private function offer(string $title, string $operation, ?int $id = null): void
    {
        $parameters = [self::DiscoveryAction => $operation];
        if ($id !== null) {
            $parameters['lots.discoverySpecialty'] = $id;
        }

        $this->stage->addAction(ActionGroup::EMPTY, new Action($this->scene, $title, $parameters));
    }

    private function describe(string $id, string $text): void
    {
        $this->stage->addParagraph(new Paragraph(id: 'lots.discovery.' . $id, text: $text));
    }
}
