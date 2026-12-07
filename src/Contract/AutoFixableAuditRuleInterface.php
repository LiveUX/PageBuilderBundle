<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Contract;

use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;

interface AutoFixableAuditRuleInterface extends PageAuditRuleInterface
{
    public function supportsFix(string $issueCode): bool;

    /**
     * @param list<BlockInstance> $blocks
     *
     * @return list<BlockInstance>
     */
    public function fix(PageKey $pageKey, array $blocks, string $issueCode, ?string $blockId = null): array;
}
