<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Commentary;

use LotGD2\Game\Commentary\ClassicColour;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ClassicColour::class)]
final class ClassicColourTest extends TestCase
{
    public function testOriginalLoGDColoursAndReset(): void
    {
        $this->assertSame([
            ['text' => 'before ', 'colour' => ''],
            ['text' => 'red ', 'colour' => 'red'],
            ['text' => 'cyan ', 'colour' => 'bright-cyan'],
            ['text' => 'plain', 'colour' => ''],
        ], ClassicColour::segments('before `4red `#cyan `0plain'));
    }

    public function testCaretRemainsAClassicGoldCodeAfterABacktick(): void
    {
        $this->assertSame([['text' => 'gold', 'colour' => 'bright-gold']], ClassicColour::segments('`^gold'));
    }

    public function testLiteralsAndUnicodeSurvive(): void
    {
        $this->assertSame('🌲 ^4 ^^ ^z `z `q', ClassicColour::plain('🌲 ^4 ^^ ^z `z ``q'));
        $this->assertSame('', ClassicColour::plain('`4`0'));
    }
}
