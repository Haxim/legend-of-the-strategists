<?php
declare(strict_types=1);

namespace LotGD2\Game\Handler;

use LotGD2\Attribute\PropertyHandler;
use LotGD2\Entity\Mapped\Character;

#[PropertyHandler]
class GenderHandler
{
    const string GenderProperty = "gender";
    const string PronounsGenderProperty = "pronouns";
    const string PartnerGenderProperty = "partner";

    const array PartnerValues = ["male", "female"];

    public function getPreferredPronouns(Character $character): string
    {
        // Use the existing they/them option, including for characters with older settings.
        return "other";
    }

    public function getPreferredPartner(Character $character): string
    {
        $gender = $character->getProperty(self::GenderProperty) ?? [];
        if (isset($gender[self::PartnerGenderProperty])) {
            $value = $gender[self::PartnerGenderProperty];
            if (in_array($value, self::PartnerValues)) {
                return $value;
            }
        }

        return "male";
    }

    public function prefersMale(Character $character): bool
    {
        return $this->getPreferredPartner($character) === "male";
    }

    public function prefersFemale(Character $character): bool
    {
        return $this->getPreferredPartner($character) === "female";
    }
}
