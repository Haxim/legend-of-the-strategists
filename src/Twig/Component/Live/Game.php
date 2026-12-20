<?php
declare(strict_types=1);

namespace LotGD2\Twig\Component\Live;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Security\CharacterAccess;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\RaceHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\GameLoop;
use LotGD2\Game\Error\InvalidActionError;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Commentary\CommentBoard;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Game\Social\PodcastSigns;
use LotGD2\Repository\RaceRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\ExposeInTemplate;

#[AsLiveComponent]
class Game extends AbstractController
{
    use DefaultActionTrait;

    #[LiveProp]
    public ?Character $character;

    public ?string $actionNotice = null;

    public function __construct(
        private readonly GameLoop $game,
        private readonly CharacterAccess $access,
        private readonly HandlerRegistry $handlerRegistry,
        private readonly CampaignContent $campaignContent,
        private readonly CommentBoard $commentBoard,
        private readonly CharacterMail $mail,
    ) {
    }

    #[ExposeInTemplate]
    public function getStage(): Stage
    {
        $this->access->requireOwnership($this->character);
        return $this->game->getStage($this->character);
    }

    public function presenceAvailable(Stage $stage): bool
    {
        return PlayerPresence::availableAt($stage);
    }

    public function boardLabel(string $location): string
    {
        return CommentBoard::LABELS[$location];
    }

    public function unreadMail(): int
    {
        $this->access->requireOwnership($this->character);
        return $this->mail->unread($this->character);
    }

    /** @return list<array{label: string, shows: list<array{title: string, url: string}>}> */
    public function podcastSigns(Stage $stage): array
    {
        return PodcastSigns::forStage($stage);
    }

    public function boardLocation(Stage $stage): ?string
    {
        return $this->commentBoard->location($stage);
    }

    /**
     * @return array<array{string}|array{string, mixed}|array{string, numeric, numeric}>
     */
    #[ExposeInTemplate]
    public function getCharStats(): array
    {
        $this->access->requireOwnership($this->character);
        $health = $this->handlerRegistry->get(HealthHandler::class);
        $exile = $this->character->stage === null ? null : $health->getExileMeters($this->character->stage);
        $stats = $this->handlerRegistry->get(StatsHandler::class);
        [$attack, $defense] = $exile === null
            ? [$stats->getTotalAttack($this->character), $stats->getTotalDefense($this->character)]
            : $this->campaignContent->exileCombatStats($this->character);
        return [
            ["Character"],
            "name" => ["Name", $this->character->name],
            "career" => ["Career Title", $this->campaignContent->careerTitle($this->character)],
            "wins" => ["Campaign Victories", $this->campaignContent->victories($this->character)],
            "capital" => ["Political Capital", $this->handlerRegistry->get(WealthHandler::class)->getGems($this->character)],
            "race" => ["Party Alignment", $this->handlerRegistry->get(RaceHandler::class)->getRaceName($this->character)],
            "level" => ["Level", $this->character->level],
            "experience" => ["Experience", $this->handlerRegistry->get(StatsHandler::class)->getExperience($this->character), $this->handlerRegistry->get(StatsHandler::class)->getRequiredExperience($this->character)],
            "turns" => $exile === null ? ["Turns", $health->getTurns($this->character), $health->getMaxTurns($this->character)]
                : ["Comeback Efforts", $exile['turns'], $exile['turnMax']],
            "health" => $exile === null ? ["Credibility", $health->getHealth($this->character), $health->getMaxHealth($this->character)]
                : ["Relevance", $exile['hp'], $exile['max']],
            ["Stats"],
            "attack" => ["Attack", $attack],
            "defense" => ["Defence", $defense],
            ["Inventory"],
            "gold" => ["Money", $this->handlerRegistry->get(WealthHandler::class)->getGold($this->character)],
            "weapon" => ["Offensive Tactic", $this->handlerRegistry->get(EquipmentHandler::class)->getItemInSlot($this->character, EquipmentHandler::WeaponSlot)?->getName() ?? "None equipped"],
            "armor" => ["Defensive Tactic", $this->handlerRegistry->get(EquipmentHandler::class)->getItemInSlot($this->character, EquipmentHandler::ArmorSlot)?->getName() ?? "None equipped"],
        ];
    }

    #[LiveAction]
    #[LiveListener("takeAction")]
    public function takeAction(
        #[LiveArg]
        string $actionId,
    ): ?Response {
        if ($this->character === null) {
            throw $this->createNotFoundException("Character disappeared");
        }

        $this->access->requireOwnership($this->character);
        $this->game->setCharacter($this->character);
        try {
            $this->game->takeAction($this->character, $actionId);
        } catch (InvalidActionError) {
            $this->actionNotice = 'That choice is no longer available. The scene has been refreshed.';
            return null;
        }
        if ($this->game->wentToSleep()) {
            $this->addFlash('success', 'Your character is asleep.');
            return $this->redirectToRoute('lotgd_main', status: Response::HTTP_SEE_OTHER);
        }
        return null;
    }
}
