<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Renderer;

use LiveUX\PageBuilderBundle\Contract\VisibilityRuleInterface;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;

final class ScheduleVisibilityRule implements VisibilityRuleInterface
{
    private readonly LocalDateTimeParser $dates;

    public function __construct(?LocalDateTimeParser $dates = null)
    {
        $this->dates = $dates ?? new LocalDateTimeParser();
    }

    public function isVisible(BlockContext $context): bool
    {
        if ($context->isEditor) {
            return true;
        }

        $schedule = $context->block->schedule;
        $startRaw = $schedule['startAt'] ?? null;
        $endRaw = $schedule['endAt'] ?? null;
        if (($startRaw === null || $startRaw === '') && ($endRaw === null || $endRaw === '')) {
            return true;
        }

        $now = $this->dates->now();

        // Malformed dates (false) are ignored so a typo never hides content unexpectedly
        $startAt = $this->dates->parse($startRaw);
        if ($startAt instanceof \DateTimeImmutable && $now < $startAt) {
            return false;
        }

        $endAt = $this->dates->parse($endRaw, true);
        if ($endAt instanceof \DateTimeImmutable && $now > $endAt) {
            return false;
        }

        return true;
    }
}
