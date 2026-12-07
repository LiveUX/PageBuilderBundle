<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class AuditIssue
{
    public const string SEVERITY_ERROR = 'error';
    public const string SEVERITY_WARNING = 'warning';
    public const string SEVERITY_INFO = 'info';

    /**
     * @param array<string, mixed> $meta
     */
    public function __construct(
        public string $severity,
        public string $code,
        public string $message,
        public ?string $blockId = null,
        public bool $autoFixable = false,
        public ?string $fixLabel = null,
        public array $meta = [],
    ) {
    }
}
