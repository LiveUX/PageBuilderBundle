<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Auditor;

use LiveUX\PageBuilderBundle\Contract\AutoFixableAuditRuleInterface;
use LiveUX\PageBuilderBundle\Contract\PageAuditRuleInterface;
use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\AuditReport;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;

final class PageAuditor
{
    /**
     * @param iterable<PageAuditRuleInterface> $rules
     */
    public function __construct(
        private readonly iterable $rules,
    ) {
    }

    /**
     * @param list<BlockInstance> $blocks
     */
    public function audit(PageKey $pageKey, array $blocks): AuditReport
    {
        $issues = [];
        foreach ($this->rules as $rule) {
            foreach ($rule->audit($pageKey, $blocks) as $issue) {
                $issues[] = $issue;
            }
        }

        $penalty = 0;
        foreach ($issues as $issue) {
            $penalty += match ($issue->severity) {
                AuditIssue::SEVERITY_ERROR => 15,
                AuditIssue::SEVERITY_WARNING => 6,
                default => 2,
            };
        }

        return new AuditReport(
            score: max(0, 100 - $penalty),
            issues: $issues,
        );
    }

    /**
     * @param list<BlockInstance> $blocks
     *
     * @return list<BlockInstance>
     */
    public function autoFix(PageKey $pageKey, array $blocks, string $issueCode, ?string $blockId = null): array
    {
        foreach ($this->rules as $rule) {
            if ($rule instanceof AutoFixableAuditRuleInterface && $rule->supportsFix($issueCode)) {
                return $rule->fix($pageKey, $blocks, $issueCode, $blockId);
            }
        }

        return $blocks;
    }
}
