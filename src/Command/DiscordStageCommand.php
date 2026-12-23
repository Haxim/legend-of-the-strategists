<?php
declare(strict_types=1);

namespace LotGD2\Command;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\GameLoop;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Commentary\CommentBoard;
use LotGD2\Game\Presence\PlayerPresence;
use LotGD2\Game\Presence\CampaignStandings;
use LotGD2\Game\Social\CharacterMail;
use LotGD2\Game\Scene\SceneAttachment\DiscordShopComparison;
use LotGD2\Game\Scene\SceneAttachment\SimpleShopAttachment;
use LotGD2\Game\Scene\SceneAttachment\SimpleFormAttachment;
use LotGD2\Game\Scene\SceneTemplate\HealerTemplate;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Twig\ParseRuntime;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'lots:discord', description: 'Read a stage or submit a visible choice for the local Discord adapter')]
final class DiscordStageCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly GameLoop $game,
        private readonly ParseRuntime $parser,
        private readonly HealthHandler $health,
        private readonly WealthHandler $wealth,
        private readonly CampaignContent $campaignContent,
        private readonly CommentBoard $commentBoard,
        private readonly CampaignStandings $standings,
        private readonly CharacterMail $mail,
        private readonly DiscordShopComparison $shopComparison,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('discord-user', InputArgument::REQUIRED)
            ->addArgument('character', InputArgument::OPTIONAL)
            ->addArgument('choice', InputArgument::OPTIONAL)
            ->addOption('board', null, InputOption::VALUE_REQUIRED)
            ->addOption('post', null, InputOption::VALUE_NONE)
            ->addOption('presence', null, InputOption::VALUE_NONE)
            ->addOption('standings', null, InputOption::VALUE_REQUIRED)
            ->addOption('mail', null, InputOption::VALUE_REQUIRED)
            ->addOption('heal-amount', null, InputOption::VALUE_REQUIRED);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $discordId = (string) $input->getArgument('discord-user');
        $id = $input->getArgument('character');
        if (!preg_match('/^[0-9]{17,20}$/D', $discordId)
            || ($id !== null && !preg_match('/^[1-9][0-9]{0,9}$/D', $id))
        ) {
            return Command::INVALID;
        }

        $user = $this->em->getRepository(User::class)->findOneBy(['discordId' => $discordId]);
        if (!$user || !in_array('ROLE_USER', $user->getRoles(), true)) {
            return $this->write($output, ['status' => 'unlinked']);
        }

        $mail = $input->getOption('mail');
        if ($mail !== null) {
            if ($id === null || !preg_match('/^(inbox|send|read-[1-9][0-9]{0,9}|older-[1-9][0-9]{0,9})$/D', $mail)) {
                return Command::INVALID;
            }
            $owned = $this->em->getRepository(Character::class)->findOneBy(['id' => (int) $id, 'account' => $user]);
            return $owned instanceof Character ? $this->mailbox($owned, $mail, $output)
                : $this->write($output, ['status' => 'unavailable']);
        }

        if ($id === null) {
            return $this->write($output, $this->roster($user));
        }

        $choice = $input->getArgument('choice');
        $board = $input->getOption('board');
        $post = $input->getOption('post');
        $standingRequest = $input->getOption('standings');
        if ($standingRequest !== null && !preg_match('/^(?:(?:all|active|legends)-[1-9]\d{0,4}|profile-[1-9]\d{0,9})$/D', $standingRequest)) {
            return Command::INVALID;
        }
        $presence = $input->getOption('presence') || $standingRequest !== null;
        $healAmount = $input->getOption('heal-amount');
        if ($healAmount !== null && ($choice === null || !preg_match('/^[0-9]{1,9}$/D', $healAmount))) {
            return Command::INVALID;
        }
        if (($board !== null && ($choice !== null || !isset(CommentBoard::LOCATIONS[$board]))) || ($post && $board === null)
            || ($presence && ($board !== null || $choice !== null))) {
            return Command::INVALID;
        }
        $body = $post ? (string) stream_get_contents(STDIN, 1601) : null;
        $db = $this->em->getConnection();
        $json = $db->transactional(function () use ($db, $id, $choice, $user, $board, $body, $presence, $healAmount, $standingRequest): string {
            // Serialize Discord requests before Doctrine loads the character or stage.
            if (!$db->fetchOne('SELECT id FROM `character` WHERE id = ? AND account_id = ? FOR UPDATE', [$id, $user->getId()])) {
                return '{"status":"unavailable"}';
            }
            $character = $this->em->find(Character::class, $id);
            $this->game->setCharacter($character);
            $stage = $this->game->getStage($character);
            $boardLocation = $this->commentBoard->location($stage);
            if ($presence && PlayerPresence::availableAt($stage)) {
                [$view, $number] = explode('-', $standingRequest ?? 'all-1', 2);
                if ($view === 'profile') {
                    $profile = $this->standings->profile($character, (int) $number);
                    if ($profile !== null) {
                        return json_encode(['status' => 'player-profile', 'profile' => $profile], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                    }
                    $error = 'That public record is no longer available.';
                    $view = 'all';
                    $number = 1;
                }
                return json_encode(['status' => 'presence', ...$this->standings->page($character, $view, '',
                    (int) $number, CampaignStandings::DiscordPageSize), 'error' => $error ?? null],
                    JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            if ($board !== null && $board === $boardLocation) {
                $error = $body === null ? null : $this->commentBoard->post($character, $board, $body);
                return json_encode([
                    'status' => 'board',
                    'location' => $board,
                    'title' => CommentBoard::LOCATIONS[$board],
                    'label' => CommentBoard::LABELS[$board],
                    'error' => $error,
                    'posts' => array_map(static fn (array $row): array => [
                        'author' => $row['name'], 'body' => $row['plain'],
                    ], $this->commentBoard->recent($board, 8, $character)),
                ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $choices = $this->choices($stage);
            $stale = $board !== null || ($choice !== null && !isset($choices[$choice]));
            if ($healAmount !== null && !$stale && ($choices[$choice]['action']->reference !== HealerTemplate::CUSTOM
                || $stage->scene?->getProperty('lots.location') !== 'healer')) {
                $stale = true;
            }
            if ($choice !== null && !$stale) {
                $selected = $choices[$choice]['action'];
                if ($healAmount !== null) {
                    $selected->setParameter(SimpleFormAttachment::ActionParameterName, ['amount' => $healAmount]);
                }
                $stage = $this->game->takeAction($character, $selected->id);
                if ($this->game->wentToSleep()) {
                    return json_encode($this->roster($user) + ['slept' => true, 'sleepNotice' => $stage->paragraphs['lots.rest.message']->text ?? null], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                }
                $choices = $this->choices($stage);
            }
            $lines = [];
            $podcastReleases = [];
            foreach ($stage->paragraphs ?? [] as $paragraph) {
                if (isset($paragraph->kwargs['podcastEpisode'])) {
                    $podcastReleases[] = ['intro' => $paragraph->text, ...$paragraph->kwargs['podcastEpisode']];
                    continue;
                }
                $lines[] = ($paragraph->kwargs['plainText'] ?? false)
                    ? $paragraph->text
                    : $this->plain($paragraph->text, ['character' => $character, ...$paragraph->context]);
            }
            $battle = null;
            $web = false;
            foreach ($stage->attachments ?? [] as $attachment) {
                $state = $attachment['data']['battleState'] ?? null;
                if (!$state) {
                    if (($attachment['attachment']->attachmentClass ?? null) !== SimpleShopAttachment::class
                        && !($attachment['config']['healingAmount'] ?? false)) {
                        $web = true;
                    }
                    continue;
                }
                $enemy = $state->badGuy;
                $round = array_slice($state->messageRounds, -1)[0] ?? null;
                $messages = [];
                foreach ($round?->messages ?? [] as $message) {
                    $messages[] = $this->plain($message->message, $message->context);
                }
                $battle = [
                    'name' => $enemy->name, 'level' => $enemy->level,
                    'hp' => $enemy->health, 'max' => $enemy->maxHealth,
                    'round' => $round?->round, 'messages' => $messages,
                ];
            }
            $duel = $stage->getProperty('lots.restDuel');
            if ($battle === null && is_array($duel)) {
                $battle = [
                    'name' => $duel['name'], 'level' => $duel['level'],
                    'hp' => $duel['hp'], 'max' => $duel['max'], 'round' => null, 'messages' => [],
                ];
            }
            $shop = $this->shopComparison->forStage($stage);
            $buttons = [];
            foreach ($choices as $key => ['action' => $action, 'group' => $group]) {
                $kind = match ($action->reference) {
                    Battle::FightActionAttack => 'attack',
                    Battle::FightActionFlee => 'flee',
                    HealerTemplate::CUSTOM => 'heal-custom',
                    default => match ($action->getParameter('lots.rest')) {
                        'duel-attack' => 'attack',
                        'duel-flee' => 'flee',
                        'duel-skill' => 'skill',
                        default => match (true) {
                            $action->getParameter(Battle::FightActionParam) === Battle::SkillFightActionParamValue => 'skill',
                            $action->getParameter('op') === 'search' => 'search',
                            default => 'other',
                        },
                    },
                };
                $buttons[] = [
                    'key' => (string) $key,
                    'label' => trim(strip_tags((string) $action->title)),
                    'group' => trim(strip_tags((string) $group)),
                    'kind' => $kind,
                    'reference' => $action->reference,
                    'hint' => $action->getParameter(SpecialtyHandler::SkillHint),
                    'shopOffer' => $shop['offers'][$action->id] ?? null,
                ];
            }
            $exile = $this->health->getExileMeters($stage);
            $location = $this->commentBoard->location($stage);
            return json_encode([
                'status' => 'stage', 'name' => $character->name, 'level' => $character->level,
                'hp' => $exile['hp'] ?? $this->health->getHealth($character), 'max' => $exile['max'] ?? $this->health->getMaxHealth($character),
                'exile' => $exile !== null,
                'comebackSupport' => $exile === null ? null : ['current' => $exile['support'], 'required' => $exile['supportMax']],
                'career' => $this->campaignContent->careerTitle($character),
                'wins' => $this->campaignContent->victories($character),
                'turns' => $exile['turns'] ?? $this->health->getTurns($character), 'gold' => $this->wealth->getGold($character),
                'scene' => $stage->scene?->properties['lots.location'] ?? null,
                'podcastReleases' => $podcastReleases,
                'board' => $location,
                'boardLabel' => CommentBoard::LABELS[$location ?? ''] ?? null,
                'who' => PlayerPresence::availableAt($stage),
                'endorsement' => $character->getProperty('lots.emergencyEndorsement', false) === true,
                'mailUnread' => $this->mail->unread($character),
                'title' => $stage->title, 'text' => implode("\n", $lines), 'battle' => $battle,
                'shopGear' => $shop['equipped'] ?? null,
                'briefingLines' => $stage->scene?->getProperty('lots.location') === 'news' ? $lines : null,
                'web' => $web, 'stale' => $stale, 'actions' => $buttons,
            ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        });
        $output->writeln($json, OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }

    private function roster(User $user): array
    {
        $characters = $this->em->getRepository(Character::class)->findBy(['account' => $user], ['id' => 'ASC']);
        return [
            'status' => 'characters',
            'characters' => array_map(static fn (Character $character) => [
                'id' => (string) $character->id, 'name' => $character->name, 'level' => $character->level,
            ], $characters),
        ];
    }

    private function mailbox(Character $character, string $operation, OutputInterface $output): int
    {
        if (str_starts_with($operation, 'read-')) {
            $id = (int) substr($operation, 5);
            $message = $this->mail->message($character, $id);
            if ($message !== null) {
                $this->mail->markRead($character, $id);
                return $this->write($output, ['status' => 'mail-message', 'message' => $message]);
            }
            return $this->write($output, ['status' => 'mailbox', 'messages' => $this->mail->inbox($character, 8),
                'error' => 'That note is not available.']);
        }

        $error = null;
        $sent = false;
        if ($operation === 'send') {
            $fields = json_decode((string) stream_get_contents(STDIN, 8193), true);
            if (!is_array($fields) || !is_string($fields['recipient'] ?? null)
                || !is_string($fields['subject'] ?? null) || !is_string($fields['body'] ?? null)) {
                return Command::INVALID;
            }
            $error = $this->mail->send($character, $fields['recipient'], $fields['subject'], $fields['body']);
            $sent = $error === null;
        }
        $before = str_starts_with($operation, 'older-') ? (int) substr($operation, 6) : null;
        $rows = $this->mail->inbox($character, 9, $before);
        return $this->write($output, [
            'status' => 'mailbox', 'messages' => array_slice($rows, 0, 8), 'older' => isset($rows[8]) ? (int) $rows[7]['id'] : null,
            'unread' => $this->mail->unread($character), 'error' => $error, 'sent' => $sent,
        ]);
    }

    private function write(OutputInterface $output, array $result): int
    {
        $output->writeln(json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), OutputInterface::OUTPUT_RAW);
        return Command::SUCCESS;
    }

    private function plain(string $text, array $context): string
    {
        $html = $this->parser->parse($text, $context);
        return trim(html_entity_decode(strip_tags(str_replace(['</p>', '<br>', '<br/>'], "\n", $html)), ENT_QUOTES | ENT_HTML5));
    }

    private function choices(Stage $stage): array
    {
        $choices = [];
        $ids = [];
        foreach ($stage->actionGroups as $group) {
            if ($group->getId() === ActionGroup::HIDDEN || str_contains(strtolower($group->getId()), 'cheat')) {
                continue;
            }
            foreach ($group->getActions() as $action) {
                if (($action->parameters['op'] ?? '') === 'cheat' || !trim((string) $action->title)) {
                    continue;
                }
                $ids[$action->id] = ['action' => $action, 'group' => $group->getTitle()];
            }
        }
        $revision = json_encode([$stage->owner->id, $stage->scene?->id, $stage->getProperty(GameLoop::StageActionRevision, ''), array_keys($ids)], JSON_THROW_ON_ERROR);
        foreach ($ids as $id => $entry) {
            $choices[substr(hash('sha256', $revision . ':' . $id), 0, 32)] = $entry;
        }
        return $choices;
    }
}
