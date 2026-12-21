<?php
declare(strict_types=1);

use LotGD2\DataFixtures\SpecialtyFixtures;
use LotGD2\Entity\Action;
use LotGD2\Entity\ActionGroup;
use LotGD2\Entity\Battle\BattleState;
use LotGD2\Entity\Battle\CurrentCharacterFighter;
use LotGD2\Entity\Battle\Fighter;
use LotGD2\Entity\Character\SpecialtySkill;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Specialty;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Event\BattleNavigationChangeEvent;
use LotGD2\Event\StageChangeEvent;
use LotGD2\Game\Battle\Battle;
use LotGD2\Game\GameTime\NewDay;
use LotGD2\Game\Handler\BuffHandler;
use LotGD2\Game\Handler\HealthHandler;
use LotGD2\Game\Handler\SpecialtyHandler;
use LotGD2\Game\Handler\StatsHandler;
use LotGD2\Game\Scene\SceneAttachment\BattleAttachment;
use LotGD2\Game\Scene\SceneTemplate\FightTemplate;
use LotGD2\Kernel;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\BrowserKit\HttpBrowser;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Process\Process;
use Symfony\Component\Stopwatch\Stopwatch;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
(new Dotenv())->bootEnv($root . '/.env');

$db = parse_url((string) ($_SERVER['DATABASE_URL'] ?? ''));
if (getenv('LOTS_ISOLATED_CI') !== '1' || ($db['scheme'] ?? null) !== 'mysql'
    || ($db['host'] ?? null) !== '127.0.0.1' || ($db['path'] ?? null) !== '/lots_ci') {
    throw new RuntimeException('Specialty smoke fixtures require the isolated CI database.');
}

$check = static function (bool $condition, string $label): void {
    if (!$condition) {
        throw new RuntimeException('Specialty smoke failed: ' . $label);
    }
    echo "Specialty smoke: $label\n";
};

$kernel = new Kernel('prod', false);
$kernel->boot();
$container = $kernel->getContainer();
$em = $container->get('doctrine')->getManager();
$events = $container->get('event_dispatcher');
(new SpecialtyFixtures())->load($em);
$pack = json_decode(file_get_contents($root . '/lots-content-pack/specialties.json'), true, flags: JSON_THROW_ON_ERROR);
$repository = $em->getRepository(Specialty::class);
$specialties = [];
foreach ($pack as $row) {
    $specialty = $repository->findOneBy(['name' => $row['upstream']]);
    $specialty->name = $row['name'];
    $specialty->description = $row['description'];
    $skills = $specialty->skills;
    foreach ($row['skills'] as $i => $themed) {
        $skills[$i] = new SpecialtySkill($themed['name'], $skills[$i]->costs, $skills[$i]->buff);
    }
    $specialty->skills = $skills;
    $specialties[$row['name']] = $specialty;
}

$password = bin2hex(random_bytes(16));
$user = (new User())->setEmail('specialty-smoke@example.test')->setName('Specialty Smoke')
    ->setDiscordId('990000000000000012')->setPassword(password_hash($password, PASSWORD_BCRYPT))
    ->setRoles(['ROLE_USER']);
$scene = new Scene(title: 'Specialty Test Encounter', description: 'Isolated encounter',
    templateClass: FightTemplate::class, properties: ['lots.location' => 'forest']);
$attachment = $em->getRepository(Attachment::class)->findOneBy(['attachmentClass' => BattleAttachment::class])
    ?? new Attachment('Battle', BattleAttachment::class);
foreach ([$user, $scene, $attachment] as $object) {
    $em->persist($object);
}
$em->flush();
$handler = new SpecialtyHandler(new NullLogger(), new Security($container), new Stopwatch(), $repository);

$discord = static function (Character $character, ?string $key = null) use ($root, $user): array {
    $args = [PHP_BINARY, 'bin/console', 'lots:discord', $user->getDiscordId(), (string) $character->id];
    if ($key !== null) {
        $args[] = $key;
    }
    $process = new Process($args, cwd: $root, env: ['PHPRC' => getenv('PHPRC') ?: false]);
    $process->setTimeout(20);
    $process->mustRun();
    return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
};

$makeCharacter = static function (string $name) use ($em, &$scene, &$user): Character {
    $character = new Character(name: $name, level: 6, properties: [
        NewDay::LastNewDayProperty => time(),
        StatsHandler::AttackPropertyName => 25,
        StatsHandler::DefensePropertyName => 0,
        HealthHandler::HealthPropertyName => 30,
    ]);
    $character->account = $user;
    $stage = new Stage(owner: $character, title: $scene->title, scene: $scene);
    $character->stage = $stage;
    $em->persist($character);
    $em->persist($stage);
    $em->flush();
    return $character;
};

$base = 'http://127.0.0.1:9040';
$browser = new HttpBrowser();
$login = $browser->request('GET', $base . '/login?legacy=1');
$browser->submit($login->filter('form')->reduce(static fn ($form) => $form->filter('input[name="_password"]')->count() > 0)
    ->form(['_username' => $user->getEmail(), '_password' => $password, '_remember_me' => false]));
$check($browser->getResponse()->getStatusCode() === 200, 'regular account signs in on the web');

$selection = $makeCharacter('Specialty Choice');
$handler->showSpecialtySelection(new StageChangeEvent($selection->stage, new Action(), $scene));
$em->flush();
$choose = $browser->request('GET', $base . '/game/' . $selection->id . '/stage');
$webGuide = $choose->filter('.lots-scene-body')->text();
$discordGuide = $discord($selection)['text'];
foreach ($pack as $row) {
    foreach ($row['skills'] as $skill) {
        $name = $skill['name'];
        $check(str_contains($webGuide, $name) && str_contains($discordGuide, $name), "$name is explained before selection on web and Discord");
    }
}

foreach ($specialties as $name => $specialty) {
    $character = $makeCharacter('Smoke ' . $name);
    $stage = $character->stage;
    $handler->setMainSpecialty($character, $specialty);
    $handler->getMainCharacterSpecialty($character)->uses = 2;
    $state = new BattleState(new CurrentCharacterFighter($character->name, 6, 'Notes', 30, 25, 0),
        new Fighter('Practice Opponent', 6, 'Notes', 300, 5, 0), false, false, false);
    $state->goodGuy->maxHealth = 60;
    $state->setCharacter($character);
    $stage->addAttachment($attachment, data: ['battleState' => $state]);
    $fight = new ActionGroup(Battle::ActionGroupBattle, 'Fight', -100);
    $fight->addAction(new Action($scene, 'Attack', ['op' => 'fight', 'how' => 'attack', 'battleState' => $state], reference: Battle::FightActionAttack));
    $nav = new BattleNavigationChangeEvent($character, $state, [$fight], $scene, ['op' => 'fight', 'surprise' => true]);
    $events->dispatch($nav, Battle::OnAddFightActions);
    foreach ($nav->actionGroups as $group) {
        $stage->addActionGroup($group);
    }
    $em->flush();

    $id = $character->id;
    $skill = $specialty->skills[0];
    $hint = SpecialtyHandler::skillHint($skill);
    $check($hint !== null, "$name has help for its first skill");
    $web = $browser->request('GET', $base . '/game/' . $id . '/stage');
    $button = $web->filter('button[title]')->reduce(static fn ($node) => $node->attr('title') === $hint)->first();
    $check($button->count() === 1 && $button->attr('aria-description') === $hint && str_contains($button->text(), $skill->name),
        "$name combat button has hover, accessibility and touch help");
    $rootNode = $web->filter('[data-live-props-value]')->first();
    $liveUrl = $rootNode->attr('data-live-url-value');
    $browser->request('POST', $base . $liveUrl . '/takeAction', ['data' => json_encode([
        'props' => json_decode($rootNode->attr('data-live-props-value'), true, flags: JSON_THROW_ON_ERROR),
        'args' => ['actionId' => $button->attr('data-live-action-id-param')],
    ], JSON_THROW_ON_ERROR)], server: ['HTTP_ACCEPT' => 'application/vnd.live-component+html', 'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
    $check($browser->getResponse()->getStatusCode() === 200, "$name ordinary player can submit the web combat action");
    $em->clear();
    $current = $em->find(Character::class, $id);
    $ability = $handler->getMainCharacterSpecialty($current);
    $buff = array_find($current->getProperty(BuffHandler::BuffPropertyName, []), static fn ($buff) => $buff->id === $skill->buff->id);
    $check($ability->uses === 1 && $buff !== null && $buff->rounds === 5 && $buff->roundsUsed === 1, "$name web action applies its five-round effect and spends one point");
    if ($name === 'Communications') {
        $check($current->getProperty(HealthHandler::HealthPropertyName) === 36, 'Message Reset restores six credibility at level six');
    } elseif ($name === 'Campaign Operations') {
        $check($buff->badGuyDamageModifier === 0.5, 'Sharp Rebuttal halves damage');
    } else {
        $check($buff->numberOfMinions > 0 && $buff->minionMaxBadGuyDamage > 0, 'Research Team resolves to extra attacks');
    }

    $view = $discord($character);
    $choice = array_find($view['actions'], static fn (array $row) => $row['kind'] === 'skill' && $row['hint'] === $hint);
    $check($choice !== null, "$name combat hint is visible through Discord");
    $played = $discord($character, $choice['key']);
    $check($played['stale'] === false && $played['battle']['round'] === 2 &&
        !array_any($played['actions'], static fn (array $row) => $row['kind'] === 'skill'),
        "$name Discord action plays the next round and spends the last point");
    $em->clear();
    $current = $em->find(Character::class, $id);
    $buffs = array_filter($current->getProperty(BuffHandler::BuffPropertyName, []), static fn ($buff) => $buff->id === $skill->buff->id);
    $check($handler->getMainCharacterSpecialty($current)->uses === 0 &&
        array_any($buffs, static fn ($buff) => $buff->rounds === 5 && $buff->roundsUsed === 1),
        "$name Discord action applies a fresh effect for the same character");
    $check($discord($character, $choice['key'])['stale'] === true, "$name old Discord action cannot spend another point");

    // Each round trip clears Doctrine's identity map; reacquire shared records.
    $user = $em->find(User::class, $user->getId());
    $scene = $em->find(Scene::class, $scene->id);
    $attachment = $em->find(Attachment::class, $attachment->id);
}
