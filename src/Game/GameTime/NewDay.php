<?php
declare(strict_types=1);

namespace LotGD2\Game\GameTime;

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Paragraph;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Event\NewDayEvent;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\Stage\ActionService;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class NewDay
{
    public const int DEFAULT_SECONDS = 86400;
    // Alberta time is UTC-06:00 year-round. The common epoch is midnight ABT.
    private const int ALBERTA_MIDNIGHT_EPOCH = 21600;

    const string PendingStageProperty = "lots.newDayPending";
    const string LastNewDayProperty = "lotgd2.internal.lastNewDay";
    const string OnNewDayBefore = "lotgd2.NewDay.event.before";
    const string OnNewDayAfter = "lotgd2.NewDay.event.after";

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ActionService $actionService,
        private readonly EventDispatcherInterface $eventDispatcher,
        #[Autowire(env: 'int:LOTS_NEWS_CYCLE_SECONDS')]
        private readonly int $daySeconds = self::DEFAULT_SECONDS,
        private readonly ?PlayerPresence $presence = null,
    ) {
        if ($this->daySeconds < 1) {
            throw new \InvalidArgumentException('LOTS_NEWS_CYCLE_SECONDS must be positive.');
        }
    }

    public function isNewDay(Character $character): bool
    {
        $lastNewDay = $character->getProperty(self::LastNewDayProperty);

        if ($lastNewDay === null) {
            return true;
        }

        return (int) $lastNewDay < $this->cycleStart($this->now());
    }

    public function cycleStart(int $timestamp): int
    {
        $elapsed = $timestamp - self::ALBERTA_MIDNIGHT_EPOCH;
        return self::ALBERTA_MIDNIGHT_EPOCH + intdiv($elapsed, $this->daySeconds) * $this->daySeconds;
    }

    protected function now(): int
    {
        return time();
    }

    public function setLastNewDay(Character $character, ?int $thisNewDay = null): void
    {
        $thisNewDay ??= $this->now();
        $this->logger->debug("{$character->id}: Set last new day to {$thisNewDay}.");

        $character->setProperty(self::LastNewDayProperty, $thisNewDay);
    }

    public function resetNewDay(Character $character): void
    {
        $this->logger->debug("{$character->id}: Resets last new day.");
        $character->setProperty(self::LastNewDayProperty, null);
    }

    public function render(Stage $stage, Action $action, Scene $scene): void
    {
        $character = $stage->owner;
        $startedAt = $this->now();
        $cycleStart = $this->cycleStart($startedAt);
        $previousCycleStart = $cycleStart - $this->daySeconds;
        $lastNewDay = (int) $character->getProperty(self::LastNewDayProperty, 0);
        // An uninitialized character is not a returning player. Check actual presence
        // too: special scenes can postpone a daily rollover even while someone plays.
        $missedPreviousDay = $lastNewDay > 0 && $lastNewDay < $previousCycleStart
            && !($this->presence?->wasActiveBetween($character, $previousCycleStart, $cycleStart) ?? false);

        // Reset before PreNewDay to have a "fresh" stage for listeners
        $this->logger->debug("{$character->id}: It is a new day.");

        $stage->setProperty(self::PendingStageProperty, true);
        $stage->scene = null;
        $stage->title = "It is a new day!";
        $stage->paragraphs = [
            new Paragraph(
                id: "lotgd.paragraph.NewDay.newDay",
                text: "It is a new day!",
            ),
        ];
        $stage->clearAttachments();
        $this->actionService->resetActionGroups($stage);

        $event = new StageChangeEvent($stage, $action, $scene);
        $this->eventDispatcher->dispatch($event, self::OnNewDayBefore);

        if ($event->stopRender) {
            $this->logger->debug("NewDay: Render was stopped by OnNewDayBefore event.");
            return;
        }

        // We do not set the current last day or add navigation if the eventDispatcher was stopped.

        // Connect to the originally targeted Scene
        $this->addContinueAction($stage, $scene, $action);

        // Store the actual processing time (used by sleeper checks), not the cycle boundary.
        $this->setLastNewDay($character, $startedAt);

        $event = new NewDayEvent($stage, $action, $scene, $missedPreviousDay);
        $this->eventDispatcher->dispatch($event, self::OnNewDayAfter);
    }

    private function addContinueAction(Stage $stage, Scene $scene, Action $action): void
    {
        $stage->addAction(ActionGroup::EMPTY, new Action(
            scene: $scene,
            title: "Continue",
            parameters: $action->parameters,
            reference: $action->reference,
        ));
    }
}