<?php
declare(strict_types=1);
namespace LotGD2\Tests\Game\Social;

use LotGD2\Entity\Paragraph;
use PHPUnit\Framework\TestCase;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class InertParagraphTest extends TestCase
{
    public function testBriefingEntriesNeverEnterTheGameTemplateParser(): void
    {
        $twig = new Environment(new ArrayLoader([
            'paragraph' => file_get_contents(dirname(__DIR__, 3) . '/templates/component/Paragraph.html.twig'),
        ]), ['autoescape' => 'html']);
        $twig->addFunction(new TwigFunction('is_granted', static fn (): bool => false));
        $twig->addFilter(new TwigFilter('stringify', static fn (): string => ''));
        $twig->addFilter(new TwigFilter('parse', static fn () => throw new \LogicException('Game parser must not run')));
        $result = $twig->render('paragraph', [
            'attributes' => new ComponentAttributes([], new \Twig\Runtime\EscaperRuntime()),
            'colorClasses' => '',
            'paragraph' => new Paragraph(id: 'lots.news.1', text: '{{ keep_literal }} <b>no markup</b>',
                kwargs: ['plainText' => true]),
        ]);
        self::assertStringContainsString('{{ keep_literal }} &lt;b&gt;no markup&lt;/b&gt;', $result);
    }
}
