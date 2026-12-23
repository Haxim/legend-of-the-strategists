<?php

declare(strict_types=1);

use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Game\GameLoop;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Kernel;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
(new Dotenv())->bootEnv($root . '/.env');

// This script creates accounts and scenes. Refuse every connection except the disposable Actions service.
$db = parse_url((string) ($_SERVER['DATABASE_URL'] ?? ''));
if (getenv('LOTS_ISOLATED_CI') !== '1' || ($db['scheme'] ?? null) !== 'mysql'
    || ($db['host'] ?? null) !== '127.0.0.1' || ($db['path'] ?? null) !== '/lots_ci') {
    throw new RuntimeException('Discord smoke fixtures require the isolated CI database.');
}

$kernel = new Kernel('prod', false);
$kernel->boot();
$em = $kernel->getContainer()->get('doctrine')->getManager();
$u = (new User())->setEmail('discord-smoke-one@example.test')->setName('Smoke One')
    ->setDiscordId('990000000000000001')->setPassword('!disabled-test-credential')->setRoles(['ROLE_USER']);
$v = (new User())->setEmail('discord-smoke-two@example.test')->setName('Smoke Two')
    ->setDiscordId('990000000000000002')->setPassword('!disabled-test-credential')->setRoles(['ROLE_USER']);
$square = new Scene(title: 'The Public Square', description: 'Welcome to the fixture square.');
$square->setProperty('lots.location', 'village');
$trail = new Scene(title: 'Test Trail', description: 'An isolated Discord smoke-test destination.');
$square->connectTo($trail);
$player = new Character(name: 'Discord Smoke', properties: [NewDay::LastNewDayProperty => time()]);
$player->account = $u;
$stage = new Stage(owner: $player, title: $square->title, scene: $square);
$player->stage = $stage;
foreach ([$u, $v, $square, $trail, $player, $stage] as $it) {
    $em->persist($it);
}
$em->flush();

(new ActionService())->resetActionGroups($stage);
$stage->addAction(ActionGroup::EMPTY, new Action($trail, 'Test Trail'));
$em->persist($stage);
$em->flush();

$run = static function (array $arguments) use ($root): array {
    $child = new Process([PHP_BINARY, 'bin/console', 'lots:discord', ...$arguments], cwd: $root);
    $child->setTimeout(15);
    $child->mustRun();
    return json_decode($child->getOutput(), true, flags: JSON_THROW_ON_ERROR);
};
$check = static function (bool $expected, string $label): void {
    if (!$expected) {
        throw new RuntimeException('Discord smoke failed: ' . $label);
    }
    echo 'Discord smoke: ' . $label . "\n";
};

$roster = $run([$u->getDiscordId()]);
$check($roster['status'] === 'characters' && array_column($roster['characters'], 'id') === [(string) $player->id], 'own roster');
$check($run([$v->getDiscordId(), (string) $player->id])['status'] === 'unavailable', 'other account denied');
$view = $run([$u->getDiscordId(), (string) $player->id]);
$check($view['status'] === 'stage' && $view['scene'] === 'village' && $view['turns'] === 15, 'square opens with 15 base turns');
$check($view['podcastReleases'] === [], 'no podcast pitch in the Public Square');
echo 'Initial fixture stage: ' . json_encode($view) . "\n";
$rival = new Character(name: 'Roster Rival', level: 4, properties: [
    'dragonCounter' => 1, 'race' => ['name' => 'Liberal'], 'lots.publicBio' => 'A public campaign bio.',
    'gold' => 999999,
]);
$rival->account = $v;
$em->persist($rival);
$em->flush();
$standings = $run([$u->getDiscordId(), (string) $player->id, '--standings=all-1']);
$check($standings['status'] === 'presence' && array_column($standings['players'], 'name') === ['Roster Rival', 'Discord Smoke'],
    'campaign standings lists every player, sorted by victories');
$active = $run([$u->getDiscordId(), (string) $player->id, '--standings=active-1']);
$check(array_column($active['players'], 'name') === ['Discord Smoke'], 'active filter excludes inactive characters');
$record = $run([$u->getDiscordId(), (string) $player->id, '--standings=profile-' . $rival->id]);
$check($record['status'] === 'player-profile' && $record['profile']['party'] === 'Liberal'
    && $record['profile']['bio'] === 'A public campaign bio.' && !isset($record['profile']['gold']),
    'public profile decodes MariaDB JSON without exposing private resources');
$legends = $run([$u->getDiscordId(), (string) $player->id, '--standings=legends-1']);
$check(array_column($legends['players'], 'name') === ['Roster Rival'], 'legends filter only includes campaign victors');

// Choosing an asleep character opens the game immediately; the roster itself does not wake them.
// Reopen the roster's character after the standings screens to obtain current action keys.
$view = $run([$u->getDiscordId(), (string) $player->id]);
$sleep = array_find($view['actions'], static fn (array $row): bool => $row['label'] === 'Sleep in the fields');
$check(is_array($sleep), 'sleep control emitted: ' . json_encode($view) . ' persisted stage: ' . json_encode($em->getConnection()->fetchAssociative('SELECT properties, action_groups FROM stage WHERE owner_id = ?', [$player->id])));
$asleep = $run([$u->getDiscordId(), (string) $player->id, $sleep['key']]);
$check($asleep['status'] === 'characters' && ($asleep['slept'] ?? false)
    && str_contains($asleep['sleepNotice'] ?? '', 'protected from player fights'),
    'sleep returns to roster with the appropriate risk notice: ' . json_encode($asleep));
$run([$u->getDiscordId()]);
$check((int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM campaign_sleep WHERE character_id = ?', [$player->id]) === 1,
    'opening the roster leaves the character asleep');
$view = $run([$u->getDiscordId(), (string) $player->id]);
$check($view['scene'] === 'village' && $view['turns'] === 15 && str_contains($view['text'], 'You wake up undisturbed.')
    && !in_array('Wake up', array_column($view['actions'], 'label'), true), 'character selection wakes immediately without refilling turns: ' . json_encode($view));
$check((int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM campaign_sleep WHERE character_id = ?', [$player->id]) === 0,
    'wake removes the sleeping character from the challenge list');

$action = array_find($view['actions'], static fn (array $row): bool => $row['label'] === 'Test Trail');
$check(is_array($action), 'travel button emitted');
$moved = $run([$u->getDiscordId(), (string) $player->id, $action['key']]);
$check($moved['title'] === 'Test Trail' && $moved['stale'] === false, 'travel action persists');
$check($moved['podcastReleases'] === [], 'no podcast pitch on an ordinary trail');
$again = $run([$u->getDiscordId(), (string) $player->id, $action['key']]);
$check($again['title'] === 'Test Trail' && $again['stale'] === true, 'old button does not repeat the action');

// Use the same engine path as a web move, with a same-scene action that keeps its
// ID after playing, like advancing a combat round.
$playerId = $player->id;
$discordId = $u->getDiscordId();
$em->clear();
$player = $em->find(Character::class, $playerId);
$stage = $player->stage;
$practice = new Action($stage->scene, 'Practise');
$stage->addAction(ActionGroup::EMPTY, $practice);
$em->flush();
$active = $run([$discordId, (string) $playerId]);
$before = array_find($active['actions'], static fn (array $row): bool => $row['label'] === 'Practise');
$check(is_array($before), 'same-scene action emitted');
$kernel->getContainer()->get('event_dispatcher')->addListener(
    GameLoop::OnBeforeSameSceneChange,
    static fn (StageChangeEvent $event) => $event->stopPropagation(),
);
$kernel->getContainer()->get('lotgd2.game_loop')->takeAction($player, $practice->id);
$after = $run([$discordId, (string) $playerId, $before['key']]);
$fresh = array_find($after['actions'], static fn (array $row): bool => $row['label'] === 'Practise');
$check($after['stale'] === true && is_array($fresh) && $fresh['key'] !== $before['key'],
    'a web move invalidates Discord buttons even when the same action stays available');

// A custom Discord healing submission goes through a current, owned action key,
// just like normal moves; the supplied amount is priced and validated by PHP.
$em->clear();
$player = $em->find(Character::class, $playerId);
$healer = new Scene(title: 'Crisis Management', description: 'Test crisis management',
    templateClass: \LotGD2\Game\Scene\SceneTemplate\HealerTemplate::class,
    properties: ['lots.location' => 'healer']);
$em->persist($healer);
$player->level = 3;
$player->setProperty('health', 21);
$player->setProperty('maxHealth', 30);
$player->setProperty('gold', 10);
$stage = $player->stage;
$stage->scene = $healer;
$stage->title = $healer->title;
(new ActionService())->resetActionGroups($stage);
$em->flush();
$healing = $run([$discordId, (string) $playerId]);
$custom = array_find($healing['actions'], static fn (array $row): bool => $row['kind'] === 'heal-custom');
$check($healing['hp'] === 21 && $healing['gold'] === 10 && is_array($custom), 'healer offers custom recovery');
$healed = $run([$discordId, (string) $playerId, $custom['key'], '--heal-amount=3']);
$check($healed['hp'] === 24 && $healed['gold'] === 3 && !$healed['stale'], 'custom recovery costs the exact quoted amount');
$repeat = $run([$discordId, (string) $playerId, $custom['key'], '--heal-amount=3']);
$check($repeat['stale'] && $repeat['hp'] === 24 && $repeat['gold'] === 3, 'stale custom modal cannot heal or charge again');


// Exercise the actual MariaDB presence upsert and shared game entry point. A
// delayed new-day screen alone must not qualify someone who played yesterday.
$cycleStart = 21600 + intdiv(time() - 21600, NewDay::DEFAULT_SECONDS) * NewDay::DEFAULT_SECONDS;
$seedReturn = static function (int $lastActive) use ($em, $playerId, $square, $cycleStart): void {
    $em->clear();
    $returning = $em->find(Character::class, $playerId);
    $returning->setProperty(NewDay::LastNewDayProperty, $cycleStart - NewDay::DEFAULT_SECONDS - 1);
    $returning->setProperty('turns', 4);
    $returning->stage->scene = $em->find(Scene::class, $square->id);
    $em->flush();
    $em->getConnection()->update('character_presence', ['last_active' => $lastActive, 'previous_active' => null],
        ['character_id' => $playerId]);
};
$seedReturn($cycleStart - NewDay::DEFAULT_SECONDS - 1);
$returned = $run([$discordId, (string) $playerId]);
$check($returned['turns'] === 20 && str_contains($returned['text'], '5 extra Wilderness fights'),
    'missing yesterday gives five extra Wilderness fights and the briefing notice');
$reopened = $run([$discordId, (string) $playerId]);
$check($reopened['turns'] === 20, 'reopening the briefing cannot grant the bonus twice');
$check((int) $em->getConnection()->fetchOne('SELECT previous_active FROM character_presence WHERE character_id = ?', [$playerId])
    === $cycleStart - NewDay::DEFAULT_SECONDS - 1, 'same-day activity preserves the previous cycle timestamp');
$seedReturn($cycleStart - 1);
$visited = $run([$discordId, (string) $playerId]);
$check($visited['turns'] === 15 && !str_contains($visited['text'], 'extra Wilderness fights'),
    'a player who visited yesterday gets normal turns even if rollover was deferred');
