<?php
declare(strict_types=1);

namespace LotGD2\Game\Commentary;

/** LoGD's classic colour alphabet. Caret is a second prefix; doubling either prefix quotes it. */
final class ClassicColour
{
    private const array COLOURS = [
        '0' => '', '1' => 'blue', '2' => 'green', '3' => 'cyan', '4' => 'red',
        '5' => 'purple', '6' => 'gold', '7' => 'neutral', '!' => 'bright-blue',
        '@' => 'bright-green', '#' => 'bright-cyan', '$' => 'bright-red', '%' => 'pink',
        '^' => 'bright-gold', '&' => 'bright-neutral', 'q' => 'orange', 'Q' => 'bright-orange',
        ')' => 'grey', 'R' => 'rose', 'V' => 'violet', 'v' => 'ice-violet',
        'g' => 'lime', 'G' => 'lime', 'T' => 'brown', 't' => 'light-brown', '~' => 'charcoal',
        'e' => 'rust', 'E' => 'light-rust', 'j' => 'grey', 'J' => 'medium-blue',
        'l' => 'blue', 'L' => 'bright-blue', 'x' => 'burlywood', 'X' => 'beige',
        'y' => 'khaki', 'Y' => 'dark-khaki', 'k' => 'aquamarine', 'K' => 'sea-green',
        'p' => 'light-salmon', 'P' => 'salmon', 'm' => 'wheat', 'M' => 'tan',
    ];

    /** @return list<array{text: string, colour: string}> */
    public static function segments(string $text): array
    {
        $parts = [];
        $colour = '';
        $buffer = '';
        $length = strlen($text);
        for ($i = 0; $i < $length; ++$i) {
            $char = $text[$i];
            $next = $text[$i + 1] ?? '';
            if ($char === '^' || $char === chr(96)) {
                if ($char === $next) {
                    $buffer .= $char;
                    ++$i;
                    continue;
                }
                if (array_key_exists($next, self::COLOURS)) {
                    if ($buffer !== '') {
                        $parts[] = ['text' => $buffer, 'colour' => $colour];
                        $buffer = '';
                    }
                    $colour = self::COLOURS[$next];
                    ++$i;
                    continue;
                }
            }
            $buffer .= $char;
        }
        if ($buffer !== '') {
            $parts[] = ['text' => $buffer, 'colour' => $colour];
        }

        return $parts;
    }

    public static function plain(string $text): string
    {
        return implode('', array_column(self::segments($text), 'text'));
    }
}
