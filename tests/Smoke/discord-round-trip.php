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
