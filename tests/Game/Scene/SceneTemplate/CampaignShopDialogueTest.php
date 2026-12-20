<?php
declare(strict_types=1);

namespace LotGD2\Tests\Game\Scene\SceneTemplate;

use LotGD2\Entity\Action;
use LotGD2\Entity\Mapped\Attachment;
use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\GameStateService;
use LotGD2\Game\Handler\EquipmentHandler;
use LotGD2\Game\Handler\DragonCounterHandler;
use LotGD2\Game\Handler\HandlerRegistry;
use LotGD2\Game\Handler\WealthHandler;
use LotGD2\Game\Random\DiceBag;
use LotGD2\Game\Scene\SceneAttachment\SimpleShopAttachment;
use LotGD2\Game\Scene\SceneTemplate\SimpleShopTemplate;
use LotGD2\Game\Stage\ActionService;
use LotGD2\Repository\AttachmentRepository;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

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
        $handlers->addHandler(WealthHandler::class, $wealth);
        $handlers->addHandler(EquipmentHandler::class, $equipment);
        $handlers->addHandler(DragonCounterHandler::class, $this->createStub(DragonCounterHandler::class));
        $content = new CampaignContent($handlers, new DiceBag());
        $attachments = $this->createStub(AttachmentRepository::class);
        $attachments->method('__call')->willReturn(new Attachment('Shop', SimpleShopAttachment::class));
        $shop = new SimpleShopTemplate($attachments, $logger, $actions, $handlers, $content);
        $scene = new Scene(title: 'Campaign shop', templateConfig: ['type' => $type]);
        $scene->setProperty('lots.location', $location);
        $character = new Character(name: 'Buyer', properties: ['gold' => 1000]);
        $stage = new Stage(owner: $character, scene: $scene);
        $copy = $content->liveLocationCopy($location);
        $items = $content->stock($character, $stock);
        $index = array_key_first($items);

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
    }
}
