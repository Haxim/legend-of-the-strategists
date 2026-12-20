<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Repository\CharacterRepository;
use LotGD2\Repository\SceneRepository;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Game\Social\MorningBriefing;
use LotGD2\Game\Social\PodcastReleases;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;

#[Autoconfigure(public: true)]
final class PoliticalWorldTemplate implements SceneTemplateInterface
{
    use DefaultSceneTemplate;

    public const int COMEBACK_COST = 100;
    public const string FAVOUR = 'lots.comebackFavour';

    public function __construct(
        private readonly CampaignContent $content,
        private readonly CharacterRepository $characters,
        private readonly SceneRepository $scenes,
        private readonly HealthHandler $health,
        private readonly ActionService $actions,
        private readonly MorningBriefing $briefing,
        private readonly ?PodcastReleases $podcasts = null,
    ) {
    }

    public function onSceneChange(): void
    {
        $location = $this->scene->properties['lots.location'];
        if ($location === 'resurrection') {
            $favour = (int) $this->character->getProperty(self::FAVOUR, 0);
            if (!$this->health->isAlive($this->character) && $favour >= self::COMEBACK_COST) {
                $this->character->setProperty(self::FAVOUR, $favour - self::COMEBACK_COST);
                $this->health->addResurrection($this->character);
                $this->health->heal($this->character);
                $this->health->setTurns($this->character, max(0, $this->health->getMaxTurns($this->character) - 6));
                $this->briefing->comeback($this->character);
                $this->actions->resetActionGroups($this->stage);
                $this->stage->addAction(ActionGroup::EMPTY, new Action($this->scenes->getDefaultScene(), 'Return to the Public Square'));
            }
            return;
        }

        if ($location === 'news') {
            $entries = $this->briefing->recent();
            $total = count($entries);
            $older = $this->action->getParameter('briefingPage') === 2 && $total > MorningBriefing::PAGE_SIZE;
            $offset = $older ? MorningBriefing::PAGE_SIZE : 0;
            $visible = array_slice($entries, $offset, MorningBriefing::PAGE_SIZE);
            $releases = $older ? 0 : ($this->podcasts?->briefing($this->stage) ?? 0);
            if ($visible !== []) {
                $this->stage->addParagraph(new Paragraph(id: 'lots.news.page', text: sprintf(
                    'Showing %d–%d of %d recent events.', $offset + 1, $offset + count($visible), $total,
                )));
            }
            foreach ($visible as $entry) {
                $this->stage->addParagraph(new Paragraph(id: 'lots.news.' . $entry['id'],
                    text: MorningBriefing::formatTimestamp((int) $entry['posted_at']) . ' · ' . $entry['story'],
                    kwargs: ['plainText' => true]));
            }
            if ($entries === [] && $releases === 0) {
                $this->stage->addParagraph(new Paragraph(id: 'lots.news.empty', text: 'No dispatches yet.'));
            }
            if ($older || $total > MorningBriefing::PAGE_SIZE) {
                $this->stage->addAction(ActionGroup::EMPTY, new Action($this->scene,
                    $older ? 'Newer events' : 'Older events', ['briefingPage' => $older ? 1 : 2]));
            }
            $this->stage->addAction(ActionGroup::EMPTY, new Action($this->scene, 'Refresh briefing',
                ['briefingPage' => $older ? 2 : 1]));
            return;
        }
        if ($location !== 'halloffame') {
            return;
        }
        $characters = array_filter($this->characters->findAll(),
            fn (Character $character): bool => $this->content->victories($character) > 0);
        usort($characters, fn (Character $a, Character $b): int =>
            $this->content->victories($b) <=> $this->content->victories($a));
        foreach (array_slice($characters, 0, 20) as $character) {
            $this->stage->addParagraph(new Paragraph(id: 'lots.record.' . $character->id,
                text: $character->name . ' · ' . $this->content->careerTitle($character) . ' · '
                    . $this->content->victories($character) . ' campaign victories',
                kwargs: ['plainText' => true]));
        }
    }
}
