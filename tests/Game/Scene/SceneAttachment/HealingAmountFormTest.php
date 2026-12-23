<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneAttachment;

use LotGD2\Game\Scene\SceneAttachment\SimpleFormAttachment;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Twig\Environment;

final class HealingAmountFormTest extends KernelTestCase
{
    private function buildForm(): array
    {
        $request = Request::create("https://lots.example.test/game");
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get("request_stack")->push($request);
        $component = new SimpleFormAttachment();
        $component->setContainer(self::getContainer());
        $component->config = [
            "healingAmount" => true,
            "form" => [["amount", TextType::class, [
                "label" => "Credibility to restore", "required" => true, "trim" => false,
                "attr" => ["inputmode" => "numeric", "pattern" => "[0-9]*"],
                "help" => "Enter a positive whole amount.",
            ]]],
        ];
        $form = (new \ReflectionMethod(SimpleFormAttachment::class, "instantiateForm"))->invoke($component);
        return [$component, $form];
    }

    public function testRenderNumericInputAndRestoreButton(): void
    {
        [$component, $form] = $this->buildForm();
        $html = self::getContainer()->get(Environment::class)->render(
            "component/Scene/SceneAttachment/SimpleFormAttachment.html.twig",
            ["config" => $component->config, "form" => $component->getFormView(), "attributes" => new ComponentAttributes([], self::getContainer()->get(Environment::class)->getRuntime(\Twig\Runtime\EscaperRuntime::class))]
        );
        $dom = new Crawler($html);
        self::assertCount(1, $dom->filter('input[type="text"][inputmode="numeric"]'));
        self::assertCount(1, $dom->filter('form[data-model="norender|*"]'));
        self::assertSame('Restore credibility', $dom->filter('button')->text());
    }

    #[TestWith(["", false])]
    #[TestWith(["1", true])]
    #[TestWith(["0001", true])]
    #[TestWith(["0", false])]
    #[TestWith(["-1", false])]
    #[TestWith(["1.5", false])]
    #[TestWith(["1e4", false])]
    #[TestWith([" ", false])]
    #[TestWith(["9999999999999999999", false])]
    public function testAmountValidation(string $amount, bool $valid): void
    {
        [, $form] = $this->buildForm();
        $token = $form->createView()->children["_token"]->vars["value"];
        $form->submit(["amount" => $amount, "_token" => $token]);
        self::assertSame($valid, $form->isValid(), (string) $form->getErrors(true));
    }
}
