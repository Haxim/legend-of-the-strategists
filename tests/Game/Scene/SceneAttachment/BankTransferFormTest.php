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

final class BankTransferFormTest extends KernelTestCase
{
    private function buildForm(): array
    {
        $request = Request::create("https://lots.example.test/game");
        $request->setSession(new Session(new MockArraySessionStorage()));
        self::getContainer()->get("request_stack")->push($request);
        $component = new SimpleFormAttachment();
        $component->setContainer(self::getContainer());
        $component->config = [
            "bankTransfer" => true,
            "form" => [["amount", TextType::class, [
                "label" => "Amount", "required" => false, "trim" => false,
                "attr" => ["inputmode" => "numeric", "pattern" => "[0-9]*", "placeholder" => "All"],
                "help" => "Leave blank to transfer all.",
            ]]],
        ];
        $form = (new \ReflectionMethod(SimpleFormAttachment::class, "instantiateForm"))->invoke($component);
        return [$component, $form];
    }

    public function testRenderNumericInputAndSeparateButtons(): void
    {
        [$component, $form] = $this->buildForm();
        $html = self::getContainer()->get(Environment::class)->render(
            "component/Scene/SceneAttachment/SimpleFormAttachment.html.twig",
            ["config" => $component->config, "form" => $component->getFormView(), "attributes" => new ComponentAttributes([], self::getContainer()->get(Environment::class)->getRuntime(\Twig\Runtime\EscaperRuntime::class))]
        );
        $dom = new Crawler($html);
        self::assertCount(1, $dom->filter('input[type="text"][inputmode="numeric"][placeholder="All"]'));
        self::assertCount(1, $dom->filter('form[data-model="norender|*"]'));
        self::assertCount(0, $dom->filter('input[type="checkbox"]'));
        self::assertSame("Deposit", $dom->filter('button[data-live-direction-param="deposit"]')->text());
        self::assertSame("Withdraw", $dom->filter('button[data-live-direction-param="withdraw"]')->text());
        self::assertCount(2, $dom->filter('button[type="button"][data-live-action-param="save"]'));
        self::assertCount(0, $dom->filter('button[type="submit"]'));
    }

    #[TestWith(["", true])]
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
