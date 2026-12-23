<?php
declare(strict_types=1);

namespace LotGD2\Event;

use LotGD2\Entity\Action;
use LotGD2\Entity\Mapped\Scene;
use LotGD2\Entity\Mapped\Stage;

/** A completed daily rollover, with eligibility determined before replacing the old day. */
final class NewDayEvent extends StageChangeEvent
{
    public function __construct(Stage $stage, Action $action, Scene $scene, public readonly bool $missedPreviousDay)
    {
        parent::__construct($stage, $action, $scene);
    }
}
