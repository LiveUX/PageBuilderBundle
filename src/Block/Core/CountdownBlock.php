<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use DateTimeImmutable;
use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Security\LinkValidator;

#[AsPageBlock(
    type: 'core.countdown',
    label: 'Countdown Timer',
    group: 'Conversion',
    description: 'Live ticking campaign countdown that automatically hides (or shows a message) when the deadline passes.',
    icon: 'timer',
    priority: 82,
)]
final class CountdownBlock extends AbstractPageBlock
{
    private readonly LocalDateTimeParser $dates;

    public function __construct(
        private readonly LinkValidator $linkValidator = new LinkValidator(),
        ?LocalDateTimeParser $dates = null,
    ) {
        $this->dates = $dates ?? new LocalDateTimeParser();
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('badge', 'Badge', 'Limited Time')
            ->addText('title', 'Heading', 'Sale ends soon', true)
            ->addText('subtitle', 'Subtitle', '')
            ->addDateTime('endsAt', 'Ends At', '', true)
            ->addToggle('hideWhenExpired', 'Hide Block When Expired', true, 'style')
            ->addText('expiredMessage', 'Message After Expiry', 'This offer has ended.')
            ->addText('buttonLabel', 'Button Label', '')
            ->addLink('buttonUrl', 'Button Link');
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $data['buttonUrl'] = $this->linkValidator->sanitize(is_string($data['buttonUrl'] ?? null) ? $data['buttonUrl'] : null);

        // Interpreted in the configured editor timezone; the ISO output carries the offset for the browser
        $parsed = $this->dates->parse($data['endsAt'] ?? null);
        $endsAt = $parsed instanceof DateTimeImmutable ? $parsed : null;
        $now = $this->dates->now();
        $remaining = $endsAt !== null ? max(0, $endsAt->getTimestamp() - $now->getTimestamp()) : 0;

        $data['endsAtIso'] = $endsAt?->format(DATE_ATOM);
        $data['isExpired'] = $endsAt !== null && $remaining === 0;
        $data['parts'] = [
            'd' => intdiv($remaining, 86400),
            'h' => intdiv($remaining % 86400, 3600),
            'm' => intdiv($remaining % 3600, 60),
            's' => $remaining % 60,
        ];

        return $data;
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        if (($resolvedData['endsAtIso'] ?? null) === null) {
            return false;
        }

        return !(($resolvedData['isExpired'] ?? false) === true && ($resolvedData['hideWhenExpired'] ?? true) !== false);
    }
}
