<?php
declare(strict_types=1);

namespace LotGD2\Game\Character;

use LotGD2\Entity\Mapped\Character;
use LotGD2\Entity\Paragraph;
use LotGD2\Event\CharacterChangeEvent;
use LotGD2\Game\Campaign\CampaignContent;
use LotGD2\Game\Scene\SceneTemplate\DragonTemplate;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

class CharacterTitleService
{
    const string DragonKillTitleChangeParagraph = "lotgd2.paragraph.TitleService.dragonKillTitleChange";

    public function __construct(
        private readonly CampaignContent $campaignContent,
    ) {

    }

    public function getCompleteName(Character $character): string
    {
        $name_fragments = [$this->getCareerTitle($character), $character->name, $character->suffix];
        $name_fragments = array_filter($name_fragments);

        return implode(" ", $name_fragments);
    }

    public function getCareerTitle(Character $character): string
    {
        return $this->campaignContent->careerTitle($character);
    }

    public function setNextTitle(Character $character): void
    {
        $character->title = $this->getCareerTitle($character);
    }

    #[AsEventListener(event: DragonTemplate::OnCharacterReset)]
    public function onDragonKill(CharacterChangeEvent $event): void
    {
        $this->setNextTitle($event->character);

        if ($event->character->title === $event->characterBefore->title) {
            return;
        }

        $event->stage?->addParagraph(
            new Paragraph(
                id: self::DragonKillTitleChangeParagraph,
                text: "You are now known as {{ fullName }}",
                context: [
                    "fullName" => $this->getCompleteName($event->character),
                ]
            )
        );
    }
}
