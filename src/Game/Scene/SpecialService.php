<?php
declare(strict_types=1);

namespace LotGD2\Game\Scene;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Paragraph;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Campaign\CampaignBus;
use LotGD2\Game\Campaign\EmergencyEndorsement;
use LotGD2\Game\Scene\SceneTemplate\ForestDiscoveryTemplate;
use LotGD2\Game\Scene\SceneTemplate\PoliticalEventTemplate;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Error\GameError;
use LotGD2\Game\Error\SpecialNotFoundError;
use LotGD2\Game\Random\DiceBagInterface;
use LotGD2\Game\Scene\SceneTemplate\SpecialTemplate;
use LotGD2\Repository\SceneRepository;
use Psr\Log\LoggerInterface;

class SpecialService
{
    public const string BusVisit = 'lots.busTavernVisit';
    public const string StageReferrerProperty = "lotgd2.specialService.referrer";

    public function __construct(
        private readonly SceneRepository $sceneRepository,
        private readonly DiceBagInterface $diceBag,
        private readonly SceneRenderer $renderer,
        private readonly LoggerInterface $logger,
        private readonly ?CampaignContent $content = null,
    ) {

    }

    /**
     * @return Scene
     * @throws SpecialNotFoundError
     */
    public function getRandomSpecial(): Scene
    {
        $specials = $this->sceneRepository->findByTag(SpecialTemplate::SceneTag);

        if (empty($specials)) {
            throw new SpecialNotFoundError("There are no specials available.");
        }

        return $this->diceBag->pick($specials)[0];
    }

    /**
     * @param Stage $stage
     * @return void
     * @throws SpecialNotFoundError
     */
    public function runSpecial(Stage $stage): void
    {
        $themed = $this->content !== null && isset($stage->scene->properties["lots.location"]);
        if ($themed) {
            $wins = $this->content->victories($stage->owner);
            $eligible = array_filter($this->sceneRepository->findByTag(PoliticalEventTemplate::TAG),
                static fn (Scene $scene): bool => $scene->templateConfig["minimum_victories"] <= $wins);
            if (!$eligible) {
                throw new SpecialNotFoundError("There are no eligible events.");
            }
            $special = $this->diceBag->pick($eligible)[0];
        } else {
            $special = $this->getRandomSpecial();
        }

        // Set referrer scene
        $stage->setProperty(self::StageReferrerProperty, $stage->scene->id);

        // Render scene defaults
        $this->renderer->render($stage, $special);

        // Overwrite title
        if (!$themed) {
            $stage->title = "Something happened!";
        }

        // Render scene template if one given
        if ($special->templateClass) {
            $this->renderer->renderOnSceneChange($stage, $special, new Action());
        } else {
            // If not, we must add the actions
            $this->addReturnAction($stage);
        }
    }

    public function tryForestDiscovery(Stage $stage): bool
    {
        if ($stage->scene?->getProperty('lots.location') !== 'forest') {
            return false;
        }

        // One percent each, before checking the normal political event pool.
        $roll = $this->diceBag->throw(100);
        if ($roll === 3 && EmergencyEndorsement::find($stage->owner)) {
            CampaignBus::discover($stage->owner, 'dq');
            $this->showDairyQueen($stage, true);
            return true;
        }

        $destination = match ($roll) {
            1 => 'flowers',
            2 => 'stalkinghorse',
            default => null,
        };
        if ($destination === null) {
            return false;
        }

        return $this->visitDiscovery($stage, $destination);
    }

    public function showDairyQueen(Stage $stage, bool $blizzard, bool $byBus = false): void
    {
        $stage->title = 'The Centre Street Dairy Queen';
        $arrival = $byBus ? 'You pull up in the Campaign Bus.' : 'The trees give way to Centre Street.';
        $reward = $blizzard
            ? 'They turn your Blizzard upside down. It holds. You tuck it away. This Emergency Blizzard will save you from one defeat in the Wilderness.'
            : 'No Emergency Blizzard this stop. You can carry only one and pick up only one per news cycle.';
        $stage->addParagraph(new Paragraph(
            id: Stage::SceneText,
            text: $arrival . ' There it is: the Dairy Queen, its red sign lit and its drive-through window open.'
                . ' You pull one of the spoon-shaped handles and step inside.'
                . ' Today’s sign says burgers are 79 cents. ' . $reward,
        ));
        if ($byBus) {
            $stage->addParagraph(new Paragraph(id: CampaignBus::DQ_VISIT, text: 'The bus is waiting outside.'));
        }
        $stage->addAction(ActionGroup::EMPTY, new Action($stage->scene, $byBus ? 'Return to the Political District' : 'Continue'));
    }

    public function visitDiscovery(Stage $stage, string $destination, bool $byBus = false): bool
    {
        foreach ($this->sceneRepository->findByTag('lots.' . $destination) as $scene) {
            if ($scene->getProperty('lots.location') !== $destination || $scene->templateClass !== ForestDiscoveryTemplate::class) {
                continue;
            }

            $stage->setProperty(self::StageReferrerProperty, $stage->scene->id);
            $stage->setProperty(self::BusVisit, $byBus);
            if (!$byBus) {
                CampaignBus::discover($stage->owner, $destination);
            }
            $this->renderer->render($stage, $scene);
            $this->renderer->renderOnSceneChange($stage, $scene, new Action());
            return true;
        }

        return false;
    }

    public function addReturnAction(Stage $stage, string $title = "Continue"): void
    {
        $sceneId = $stage->getProperty(self::StageReferrerProperty);
        $scene = null;

        // Find the original scene
        if ($sceneId !== null) {
            $scene = $this->sceneRepository->find($sceneId);
        }

        // If not found, get default scene
        if ($scene === null) {
            $scene =  $this->sceneRepository->getDefaultScene();
        }

        // If not found, we have a problem.
        if ($scene === null) {
            $this->logger->critical("Restoration of scene {$sceneId} was not possible and default scene was not found.");
            throw new GameError("Restoration of scene {$sceneId} was not possible, and default scene was not found.");
        }

        $stage->addAction(ActionGroup::EMPTY, new Action(
            scene: $scene,
            title: $title,
        ));
    }
}
