<?php
declare(strict_types=1);
namespace LotGD2\Tests\Game\Social;

use Doctrine\DBAL\Connection;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Social\CharacterMail;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class CharacterMailTest extends TestCase
{
    public function testReadingAndMarkingAlwaysScopeByRecipient(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::once())->method('fetchAssociative')
            ->with(self::stringContains('WHERE recipient_id = ? AND id = ?'), [13, 7])->willReturn(false);
        $db->expects(self::once())->method('executeStatement')
            ->with(self::stringContains('WHERE recipient_id = ? AND id = ?'), self::callback(
                static fn (array $args): bool => $args[1] === 13 && $args[2] === 7,
            ));
        $mail = new CharacterMail($db);
        self::assertNull($mail->message(self::character(), 7));
        $mail->markRead(self::character(), 7);
    }

    public function testSendLocksCharactersInIdOrderAndPreservesPlainText(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('transactional')->willReturnCallback(static fn (callable $transaction) => $transaction($db));
        $lookups = [];
        $db->expects(self::exactly(4))->method('fetchOne')->willReturnCallback(static function (string $query, array $args) use (&$lookups): int {
            $lookups[] = $args[0];
            return match (count($lookups)) {
                1 => 4,
                2 => 42,
                3 => 32,
                4 => 0,
            };
        });
        $db->expects(self::once())->method('insert')->with('lots_mail', self::callback(
            static fn (array $row): bool => $row['recipient_id'] === 4 && $row['sender_id'] === 13
                && $row['body'] === '{{ untouched }} <b>text</b>' && $row['subject'] === '<draft>',
        ));
        self::assertNull((new CharacterMail($db))->send(self::character(), ' Other ', '<draft>', '{{ untouched }} <b>text</b>'));
        self::assertSame(['Other', 4, 13, 13], $lookups);
    }

    public function testRejectsOversizeAndBlankNotesBeforeQuerying(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects(self::never())->method('fetchOne');
        $mail = new CharacterMail($db);
        self::assertNotNull($mail->send(self::character(), 'Other', '', 'Body'));
        self::assertNotNull($mail->send(self::character(), 'Other', 'Subject', str_repeat('x', 1201)));
    }

    public static function character(): Character
    {
        $user = new User();
        (new ReflectionProperty(User::class, 'id'))->setValue($user, 32);
        $character = new Character(name: 'Piper');
        (new ReflectionProperty(Character::class, 'id'))->setValue($character, 13);
        $character->account = $user;
        return $character;
    }
}
