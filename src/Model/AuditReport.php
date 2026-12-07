<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Model;

final readonly class AuditReport
{
    /**
     * @param list<AuditIssue> $issues
     */
    public function __construct(
        public int $score,
        public array $issues,
    ) {
    }

    public function hasErrors(): bool
    {
        foreach ($this->issues as $issue) {
            if ($issue->severity === AuditIssue::SEVERITY_ERROR) {
                return true;
            }
        }

        return false;
    }

    public function countBySeverity(string $severity): int
    {
        $count = 0;
        foreach ($this->issues as $issue) {
            if ($issue->severity === $severity) {
                ++$count;
            }
        }

        return $count;
    }
}
