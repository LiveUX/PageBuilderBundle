<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\AuditIssue;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;

interface PageAuditRuleInterface
{
    /**
     * @param list<BlockInstance> $blocks
     *
     * @return list<AuditIssue>
     */
    public function audit(PageKey $pageKey, array $blocks): array;
}
