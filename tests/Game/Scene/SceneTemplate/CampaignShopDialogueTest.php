<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use Doctrine\ORM\EntityManagerInterface;
use LotGD2\Entity\Action;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Entity\Mapped\User;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Scene\SceneAttachment\DiscordShopComparison;
use LotGD2\Game\Scene\SceneAttachment\SimpleShopAttachment;
use LotGD2\Game\Scene\SceneTemplate\SimpleShopTemplate;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\AttachmentRepository;
use LotGD2\Security\CharacterAccess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\TwigComponent\ComponentAttributes;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;
use Symfony\UX\LiveComponent\LiveResponder;

final class CampaignShopDialogueTest extends TestCase
{
    #[TestWith(['weapons', 'weapon', 'offensive', EquipmentHandler::WeaponSlot])]
    #[TestWith(['armors', 'armor', 'defensive', EquipmentHandler::ArmorSlot])]
    public function testBrowseAndPurchaseUseDifferentLines(string $location, string $type, string $stock, string $slot): void
    {
        $logger = new NullLogger();
        $actions = new ActionService();
        $handlers = new HandlerRegistry();
        $wealth = new WealthHandler($this->createStub(GameStateService::class), $logger);
        $equipment = new EquipmentHandler($logger);
        $comparison = new DiscordShopComparison($equipment);
        $handlers->addHandler(WealthHandler::class, $wealth);
        $handlers->addHandler(EquipmentHandler::class, $equipment);
        $handlers->addHandler(DragonCounterHandler::class, $this->createStub(DragonCounterHandler::class));
        $content = new CampaignContent($handlers, new DiceBag());
        $attachments = $this->createStub(AttachmentRepository::class);
        $attachments->method('getOneByAttachmentClass')->willReturn(new Attachment('Shop', SimpleShopAttachment::class));
        $shop = new SimpleShopTemplate($attachments, $logger, $actions, $handlers, $content);
        $scene = new Scene(title: 'Campaign shop', templateConfig: ['type' => $type]);
        $scene->setProperty('lots.location', $location);
        $character = new Character(name: 'Buyer', properties: ['gold' => 1000]);
        $account = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($account, 7);
        $character->account = $account;
        $stage = new Stage(owner: $character, scene: $scene);
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($account);
        $security->method('isGranted')->willReturn(true);
        $access = new CharacterAccess($security);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects(self::never())->method('flush');
        $webShop = new SimpleShopAttachment();
        $webShop->character = $character;
        $webShop->stage = $stage;
        $webShop->setLiveResponder($responder = new LiveResponder());
        $copy = $content->liveLocationCopy($location);
        $items = $content->stock($character, $stock);
        $index = array_key_first($items);
        $stat = $type === 'armor' ? 'Defence' : 'Attack';
        self::assertNull($comparison->forStage($stage));

        $actions->resetActionGroups($stage);
        $wealth->setGold($character, 0);
        $shop->setSceneChangeParameter($stage, new Action($scene, parameters: ['op' => 'peruse']), $scene);
        $shop->onSceneChange();
        self::assertSame([], $stage->actionGroups['lots.shop.discordStock']->getActions());
        self::assertSame([], array_values($stage->attachments)[0]['config']['stockActionIds']);
        self::assertStringContainsString('cheapest costs ' . $items[$index]['price'] . ' money',
            $stage->paragraphs['lots.shop.unaffordable']->text);
        $wealth->setGold($character, 1000);
        $stage->clearAttachments();
        $actions->resetActionGroups($stage);
        $shop->setSceneChangeParameter($stage, new Action($scene, parameters: ['op' => 'peruse']), $scene);
        $shop->onSceneChange();
        self::assertSame($copy['shop_text'], $stage->paragraphs[SimpleShopTemplate::Paragraph['peruse']]->text);
        $buy = array_values($stage->actionGroups['lots.shop.discordStock']->getActions())[0];
        self::assertSame($buy->id, array_values($stage->attachments)[0]['config']['stockActionIds'][$index]);
        self::assertSame($index, $buy->getParameter(SimpleShopAttachment::ActionParameterName));
        $offer = $comparison->forStage($stage);
        self::assertSame(['name' => 'None', 'stat' => $stat, 'bonus' => 0], $offer['equipped']);
        self::assertSame($items[$index]['strength'], $offer['offers'][$buy->id]['delta']);

        $webShop->config = array_values($stage->attachments)[0]['config'];
        self::assertSame(SimpleShopAttachment::class, array_values($stage->attachments)[0]['attachment']->attachmentClass);
        $webShop->buyItem($access, $logger, $entityManager, $actions, $index);
        self::assertSame('takeAction', $responder->getEventsToEmit()[0]['event']);
        self::assertSame($buy->id, $responder->getEventsToEmit()[0]['data']['actionId']);
        self::assertSame(1000, $wealth->getGold($character));
        $responder->reset();

        $stage->clearAttachments();
        $actions->resetActionGroups($stage);
        $shop->setSceneChangeParameter($stage, $buy, $scene);
        $shop->onSceneChange();

        self::assertSame([SimpleShopTemplate::Paragraph['buy']], array_keys($stage->paragraphs));
        self::assertSame($copy['purchase_text'], $stage->paragraphs[SimpleShopTemplate::Paragraph['buy']]->text);
        self::assertSame($items[$index]['name'], $equipment->getItemInSlot($character, $slot)->getName());
        self::assertSame(1000 - $items[$index]['price'], $wealth->getGold($character));
        self::assertSame(['Browse'], array_values(array_column(
            $stage->actionGroups[SimpleShopTemplate::ActionGroupShop]->getActions(), 'title'
        )));

        $tradeIn = (int) round($items[$index]['price'] * 0.75);
        $upgrade = $index + 1;
        $net = $items[$upgrade]['price'] - $tradeIn;
        $wealth->setGold($character, $net - 1);
        $stage->clearAttachments();
        $actions->resetActionGroups($stage);
        $shop->setSceneChangeParameter($stage, new Action($scene, parameters: ['op' => 'peruse']), $scene);
        $shop->onSceneChange();
        $webShop->config = array_values($stage->attachments)[0]['config'];
        self::assertTrue($webShop->config['equippedStock'][$index]);
        self::assertArrayNotHasKey($index, $webShop->config['stockActionIds']);
        self::assertArrayNotHasKey($upgrade, $webShop->config['stockActionIds']);
        $twig = new Environment(new FilesystemLoader(dirname(__DIR__, 4) . '/templates'));
        $twig->addFunction(new TwigFunction('live_action', static fn (): string => ''));
        $renderStock = static fn (): Crawler => new Crawler($twig->render(
            'component/Scene/SceneAttachment/SimpleShopAttachment.html.twig',
            ['attributes' => new ComponentAttributes([], $twig->getRuntime(\Twig\Runtime\EscaperRuntime::class)), 'config' => $webShop->config, 'this' => $webShop],
        ));
        $unaffordableRows = $renderStock()->filter('tbody tr');
        self::assertStringContainsString('Equipped', $unaffordableRows->eq($index)->text());
        self::assertStringContainsString('Not enough money', $unaffordableRows->eq($upgrade)->text());
        self::assertCount(0, $unaffordableRows->eq($upgrade)->filter('button, [data-loading]'));

        $webShop->buyItem($access, $logger, $entityManager, $actions, $upgrade);
        self::assertSame([], $responder->getEventsToEmit());
        self::assertStringContainsString('browse again', $webShop->purchaseNotice);
        self::assertSame($net - 1, $wealth->getGold($character));
        self::assertSame($items[$index]['name'], $equipment->getItemInSlot($character, $slot)->getName());

        $wealth->setGold($character, $net);
        $stage->clearAttachments();
        $actions->resetActionGroups($stage);
        $shop->setSceneChangeParameter($stage, new Action($scene, parameters: ['op' => 'peruse']), $scene);
        $shop->onSceneChange();
        $webShop->config = array_values($stage->attachments)[0]['config'];
        $upgradeId = $webShop->config['stockActionIds'][$upgrade];
        self::assertCount(1, $renderStock()->filter('tbody tr')->eq($upgrade)->filter('button'));
        $webShop->buyItem($access, $logger, $entityManager, $actions, $upgrade);
        self::assertSame($upgradeId, $responder->getEventsToEmit()[0]['data']['actionId']);
        $responder->reset();
        $upgradeAction = $actions->getActionById($stage, $upgradeId);
        $stage->clearAttachments();
        $actions->resetActionGroups($stage);
        $shop->setSceneChangeParameter($stage, $upgradeAction, $scene);
        $shop->onSceneChange();
        self::assertSame(0, $wealth->getGold($character));
        self::assertSame($items[$upgrade]['name'], $equipment->getItemInSlot($character, $slot)->getName());
        self::assertNull($comparison->forStage($stage));

        $wealth->setGold($character, 1000);
        $stage->clearAttachments();
        $actions->resetActionGroups($stage);
        $shop->setSceneChangeParameter($stage, new Action($scene, parameters: ['op' => 'peruse']), $scene);
        $shop->onSceneChange();
        $offer = $comparison->forStage($stage);
        $downgradeId = array_values($stage->attachments)[0]['config']['stockActionIds'][$index];
        self::assertSame(['name' => $items[$upgrade]['name'], 'stat' => $stat, 'bonus' => $items[$upgrade]['strength']],
            $offer['equipped']);
        self::assertSame($items[$index]['strength'] - $items[$upgrade]['strength'], $offer['offers'][$downgradeId]['delta']);
        self::assertLessThan(0, $offer['offers'][$downgradeId]['delta']);
        self::assertSame($items[$index]['price'] - (int) round($items[$upgrade]['price'] * 0.75),
            $offer['offers'][$downgradeId]['net']);
    }
}
