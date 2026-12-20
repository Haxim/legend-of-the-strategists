<?php
declare(strict_types=1);

namespace LotGD2\Tests\Form;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Form\CharacterType;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Form\FormFactoryInterface;

#[CoversClass(CharacterType::class)]
final class CharacterTypeTest extends KernelTestCase
{
    public function testPlayerCanCreateACharacterWithOnlyAName(): void
    {
        $factory = self::getContainer()->get(FormFactoryInterface::class);
        $form = $factory->create(CharacterType::class, options: ['csrf_protection' => false]);

        self::assertSame(['name'], array_keys($form->createView()->children));

        $form->submit(['name' => 'Casey Example']);
        self::assertTrue($form->isValid());
        self::assertInstanceOf(Character::class, $form->getData());
        self::assertSame('Casey Example', $form->getData()->name);
    }
}
