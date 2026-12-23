<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Presence;

use Doctrine\DBAL\DriverManager;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Presence\CampaignStandings;
use LotGD2\Game\Random\DiceBagInterface;
use PHPUnit\Framework\TestCase;

final class CampaignStandingsTest extends TestCase
{
    public function testPublicRosterRankingFiltersPaginationAndPrivacy(): void
    {
        $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $db->executeStatement('CREATE TABLE `character` (id INTEGER PRIMARY KEY, account_id INTEGER, name TEXT, level INTEGER, properties TEXT)');
        $db->executeStatement('CREATE TABLE character_presence (character_id INTEGER PRIMARY KEY, last_active INTEGER)');
        $db->executeStatement('CREATE TABLE campaign_sleep (character_id INTEGER PRIMARY KEY, started_at INTEGER)');
        $now = strtotime('2026-12-23T18:00:00Z');
        $players = [
            [1, 10, 'Riley', 8, 0, 500, 'Green', 80, $now, null],
            [2, 20, 'Morgan', 3, 2, 20, 'Liberal', 30, $now - 100, null],
            [3, 20, 'Avery', 8, 0, 900, 'NDP', 80, $now - 10000, $now - 10000],
            [4, 40, 'Quinn', 9, 1, 200, 'Bloc Québécois', 0, $now - 2, null],
            [5, 50, 'Casey', 1, 0, 0, null, null, null, null],
            [6, null, 'NPC', 15, 9, 9999, 'Liberal', 10, $now, null],
        ];
        foreach ($players as [$id, $account, $name, $level, $wins, $xp, $party, $hp, $last, $sleep]) {
            $db->insert('character', ['id'=>$id,'account_id'=>$account,'name'=>$name,'level'=>$level,'properties'=>json_encode([
                'dragonCounter'=>$wins,'experience'=>$xp,'race'=>['name'=>$party],'health'=>$hp,
                'gold'=>999999,'weapon'=>'private tactic','lots.publicBio'=>'My campaign bio',
            ])]);
            if ($last !== null) $db->insert('character_presence', ['character_id'=>$id,'last_active'=>$last]);
            if ($sleep !== null) $db->insert('campaign_sleep', ['character_id'=>$id,'started_at'=>$sleep]);
        }
        $viewer = new Character();
        (new \ReflectionProperty(Character::class, 'id'))->setValue($viewer, 1);
        $content = new CampaignContent(new HandlerRegistry(), $this->createStub(DiceBagInterface::class));
        $directory = new CampaignStandings($db, $content);
        $all = $directory->page($viewer, now: $now);
        self::assertSame([2,4,3,1,5], array_column($all['players'], 'id'));
        self::assertSame(['active','exiled','asleep','active','offline'], array_column($all['players'], 'status'));
        self::assertSame([1,2,3,4,5], array_column($all['players'], 'rank'));
        self::assertSame(3, $all['activeCount']);
        self::assertSame(2, $all['legendCount']);
        self::assertSame('Not yet', $all['players'][4]['lastSeen']);
        self::assertSame('Unaligned', $all['players'][4]['party']);
        self::assertSame('Volunteer', $all['players'][0]['career']);
        self::assertSame('Liberal', $all['players'][0]['party']);
        self::assertTrue($all['players'][3]['self']);
        self::assertSame([2,4,1], array_column($directory->page($viewer, 'active', now:$now)['players'], 'id'));
        self::assertSame([2,4], array_column($directory->page($viewer, 'legends', now:$now)['players'], 'id'));
        $search = $directory->page($viewer, search:'avEr', now:$now);
        self::assertSame(3, $search['players'][0]['rank']);
        self::assertSame([3,1], array_column($directory->page($viewer, page:2, size:2, now:$now)['players'], 'id'));
        self::assertSame([5], array_column($directory->page($viewer, page:999, size:2, now:$now)['players'], 'id'));
        self::assertSame([], $directory->page($viewer, search:'no match', now:$now)['players']);
        self::assertStringNotContainsString('private tactic', json_encode($all));
        self::assertStringNotContainsString('999999', json_encode($all));
        self::assertArrayNotHasKey('_xp', $all['players'][0]);
        self::assertArrayNotHasKey('bio', $all['players'][0]);
        self::assertNull($directory->profile($viewer, 6, $now));
        $record = $directory->profile($viewer, 2, $now);
        self::assertSame('My campaign bio', $record['bio']);
        self::assertSame(['id','name','level','victories','career','party','partyKey','status','active','lastSeen','self','bio'], array_keys($record));
    }
}
