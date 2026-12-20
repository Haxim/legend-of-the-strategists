<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Handler;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Game\Handler\GenderHandler;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(GenderHandler::class)]
#[UsesClass(Character::class)]
class GenderHandlerTest extends TestCase
{
    #[TestWith([null])]
    #[TestWith(['male'])]
    #[TestWith(['female'])]
    #[TestWith(['other'])]
    public function testUsesExistingTheyThemOptionRegardlessOfSavedSettings(?string $stored): void
    {
        $character = new Character(properties: $stored === null ? [] : [
            GenderHandler::GenderProperty => [GenderHandler::PronounsGenderProperty => $stored],
        ]);

        self::assertSame('other', (new GenderHandler())->getPreferredPronouns($character));
    }

    public function testIfPreferredPartnerIsMaleIfPropertyIsNotSet(): void
    {
        $genderHandler = new GenderHandler();
        $character = $this->createMock(Character::class);
        $character->expects($this->once())
            ->method("getProperty")
            ->with(GenderHandler::GenderProperty)
            ->willReturn(null);

        $this->assertSame("male", $genderHandler->getPreferredPartner($character));
    }

    #[TestWith(["male", "male"])]
    #[TestWith(["female", "female"])]
    #[TestWith(["other", "male"])]
    #[TestWith(["hybrid", "male"])]
    #[TestWith(["Male", "male"])]
    #[TestWith([null, "male"])]
    public function testIfPreferredPartnerIsExpectedValueIfPropertyIsSetAndPartnerFieldIsSet(
        mixed $set,
        string $expected,
    ): void {
        $genderHandler = new GenderHandler();
        $character = $this->createMock(Character::class);
        $character->expects($this->once())
            ->method("getProperty")
            ->with(GenderHandler::GenderProperty)
            ->willReturn([
                GenderHandler::PartnerGenderProperty => $set,
            ]);

        $this->assertSame($expected, $genderHandler->getPreferredPartner($character));
    }

    public function testPrefersMale(): void
    {
        $genderHandler = new GenderHandler();
        $character = $this->createMock(Character::class);
        $character->expects($this->once())
            ->method("getProperty")
            ->with(GenderHandler::GenderProperty)
            ->willReturn([
                GenderHandler::PartnerGenderProperty => "male",
            ]);

        $this->assertTrue($genderHandler->prefersMale($character));
    }

    public function testPrefersFemale(): void
    {
        $genderHandler = new GenderHandler();
        $character = $this->createMock(Character::class);
        $character->expects($this->once())
            ->method("getProperty")
            ->with(GenderHandler::GenderProperty)
            ->willReturn([
                GenderHandler::PartnerGenderProperty => "female",
            ]);

        $this->assertTrue($genderHandler->prefersFemale($character));
    }
}
