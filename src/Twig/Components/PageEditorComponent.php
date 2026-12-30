<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Twig\Components;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Block\BlockMetadata;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBlock;
use LiveUX\PageBuilderBundle\Bridge\MenuBuilder\MenuBuilderStudioBridge;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\MediaPickerInterface;
use LiveUX\PageBuilderBundle\Contract\PreviewUrlResolverInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Diff\BlockTreeDiffer;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\AuditReport;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\Revision;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\EntityPickerRegistry;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;

#[AsLiveComponent(
    name: 'LiveUX:PageBuilder:Editor',
    template: '@LiveUXPageBuilder/components/page_editor.html.twig',
)]
final class PageEditorComponent
{
    use DefaultActionTrait;
    use PageEditorUtilitiesTrait;

    private const int MAX_TOTAL_BLOCKS = 500;
    private const int MAX_SLOTS_PER_BLOCK = 10;
    private const int MAX_CHILDREN_PER_SLOT = 20;
    private const int MAX_BLOCKS_JSON_BYTES = 1_048_576;
    private const int MAX_UNDO_BYTES = 262_144;
    private const int MAX_STYLE_KEYS = 32;

    #[LiveProp]
    public string $page = 'home';

    #[LiveProp]
    public string $locale = 'default';

    #[LiveProp]
    public string $theme = 'default';

    #[LiveProp]
    public string $channel = 'default';

    #[LiveProp]
    public string $blocksJson = '[]';

    #[LiveProp]
    public string $undoStackJson = '[]';

    #[LiveProp]
    public string $savedBlocksHash = '';

    #[LiveProp]
    public int $version = 0;

    #[LiveProp]
    public bool $hasUnsavedChanges = false;

    #[LiveProp(writable: true)]
    public ?string $selectedBlockId = null;

    #[LiveProp(writable: true)]
    public string $viewport = 'desktop';

    #[LiveProp(writable: true)]
    public bool $showOutline = true;

    #[LiveProp(writable: true)]
    public bool $showHistory = false;

    #[LiveProp(writable: true)]
    public bool $showJson = false;

    #[LiveProp]
    public ?string $editingMenuCode = null;

    #[LiveProp]
    public int $stateRevision = 0;

    /** @var array<string, int> */
    #[LiveProp]
    public array $controlRevs = [];

    public ?string $flashMessage = null;

    public ?string $errorMessage = null;

    /** @var ?array<string, array<string, mixed>> */
    private ?array $editorPreloadedByType = null;

    private ?string $editorPreloadedKey = null;

    private ?string $editorPreloadedBlocksJson = null;

    /** @var ?list<array<string, mixed>> */
    private ?array $cachedRawBlocks = null;

    /** @var ?list<BlockInstance> */
    private ?array $cachedInstances = null;

    private ?string $cachedBlocksSource = null;

    private ?AuditReport $cachedAuditReport = null;

    private ?string $cachedAuditPageKey = null;

    private ?string $cachedAuditBlocksJson = null;

    /** @var ?array<string, mixed> */
    private ?array $cachedSelectedSchema = null;

    private ?string $cachedSelectedId = null;

    private ?string $cachedSelectedBlocksJson = null;

    private bool $lastWriteFailed = false;

    public function __construct(
        private readonly PageManager $pageManager,
        private readonly BlockRegistry $blockRegistry,
        private readonly PageRenderer $pageRenderer,
        private readonly PageAuditor $pageAuditor,
        private readonly ?AuthorizationCheckerInterface $authChecker = null,
        private readonly ?TokenStorageInterface $tokenStorage = null,
        private readonly ?MediaPickerInterface $mediaPicker = null,
        private readonly bool $allowRawHtml = false,
        private readonly int $maxSlotDepth = 2,
        private readonly ?EntityPickerRegistry $entityPickers = null,
        private readonly ?UiTranslator $ui = null,
        private readonly ?PreviewTokenService $previewTokens = null,
        private readonly ?PreviewUrlResolverInterface $previewUrlResolver = null,
        private readonly ?BlockTreeDiffer $differ = null,
        private readonly ?LocalDateTimeParser $dateTimeParser = null,
        private readonly int $previewTtlSeconds = 3600,
        private readonly ?MenuBuilderStudioBridge $menuBridge = null,
        private readonly ?string $menuEditorRole = null,
    ) {
    }

    public function isMenuBuilderAvailable(): bool
    {
        return $this->menuBridge !== null;
    }

    public function canImportExport(): bool
    {
        return $this->authChecker === null || $this->authChecker->isGranted(PageBuilderPermissions::IMPORT_EXPORT);
    }

    public function canEditMenus(): bool
    {
        if ($this->menuBridge === null) {
            return false;
        }

        if ($this->authChecker !== null && !$this->authChecker->isGranted(PageBuilderPermissions::EDIT_DRAFT)) {
            return false;
        }

        if ($this->menuEditorRole !== null && $this->menuEditorRole !== '' && $this->authChecker !== null) {
            return $this->authChecker->isGranted($this->menuEditorRole);
        }

        return true;
    }

    public function canCreateMenus(): bool
    {
        return $this->canEditMenus() && $this->menuBridge !== null && $this->menuBridge->canCreateMenus();
    }

    public function getMenuEditorLocale(): ?string
    {
        return MenuBuilderStudioBridge::normalizeMenuLocale($this->locale);
    }

    public function getMenuEditorUrl(?string $code): ?string
    {
        if ($this->menuBridge === null || $code === null || trim($code) === '') {
            return null;
        }

        return $this->menuBridge->getEditorUrl($code);
    }

    #[LiveAction]
    public function createMenu(#[LiveArg] string $blockId, #[LiveArg] string $name): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        if ($this->menuEditorRole !== null && $this->menuEditorRole !== '') {
            $this->denyUnless($this->menuEditorRole);
        }
        if ($this->menuBridge === null || !$this->menuBridge->canCreateMenus()) {
            return;
        }

        $targetBlock = $this->findRawBlockById($this->readBlocks(), $blockId);
        if ($targetBlock === null || ($targetBlock['type'] ?? '') !== MenuBlock::BLOCK_TYPE) {
            return;
        }

        try {
            $menu = $this->menuBridge->createMenu($name, $this->locale);
        } catch (\InvalidArgumentException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        } catch (\Throwable) {
            $this->errorMessage = $this->t('page_builder.nav.create_error', 'Could not create menu. Please try again.');

            return;
        }

        if ($this->blockRegistry->has(MenuBlock::BLOCK_TYPE)) {
            $menuBlockHandler = $this->blockRegistry->get(MenuBlock::BLOCK_TYPE);
            if ($menuBlockHandler instanceof ResetInterface) {
                $menuBlockHandler->reset();
            }
        }
        $this->cachedSelectedKey = null;
        $this->cachedAuditKey = null;

        $this->updateField($blockId, 'menuCode', $menu->code, 'select');
        if ($this->lastWriteFailed) {
            return;
        }
        $this->bumpControlRev('new-menu:' . $blockId);
        $this->bumpControlRev('field:' . $blockId . ':menuCode');
        $this->editingMenuCode = $menu->code;
        $this->flashMessage = $this->t('page_builder.nav.flash_created', 'Menu "%name%" created. Add your links below.', [
            '%name%' => $menu->name,
        ]);
    }

    #[LiveAction]
    public function openMenuEditor(#[LiveArg] string $code): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        if ($this->menuEditorRole !== null && $this->menuEditorRole !== '') {
            $this->denyUnless($this->menuEditorRole);
        }
        if ($this->menuBridge === null || !$this->menuBridge->isAllowed($code)) {
            return;
        }

        $this->editingMenuCode = trim($code);
    }

    #[LiveAction]
    public function closeMenuEditor(): void
    {
        $this->denyUnlessViewable();
        $this->editingMenuCode = null;
    }

    #[LiveAction]
    public function onMenuSaved(#[LiveArg] string $code = ''): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        if ($this->menuEditorRole !== null && $this->menuEditorRole !== '') {
            $this->denyUnless($this->menuEditorRole);
        }
        if ($this->editingMenuCode === null || $this->menuBridge === null) {
            return;
        }

        $trimmed = trim($code);
        $savedCode = $trimmed !== '' && $this->menuBridge->isAllowed($trimmed) ? $trimmed : $this->editingMenuCode;
        $this->editingMenuCode = null;
        $this->editorPreloadedByType = null;
        $this->cachedSelectedId = null;
        $this->cachedSelectedBlocksJson = null;
        $this->cachedAuditPageKey = null;
        $this->cachedAuditBlocksJson = null;
        $this->flashMessage = $this->t('page_builder.nav.flash_saved', 'Menu "%code%" saved and canvas updated.', [
            '%code%' => $savedCode,
        ]);
    }

    public function isPickerAvailable(string $refType): bool
    {
        return $this->entityPickers !== null && $this->entityPickers->has($refType);
    }

    public function pickerValue(mixed $raw): string
    {
        return implode(',', EntityPickerRegistry::sanitizeIds($raw));
    }

    #[LiveListener(EntityPickerComponent::EVENT_CHANGE)]
    public function onPickerChange(#[LiveArg] string $blockId, #[LiveArg] string $field, #[LiveArg] string $value): void
    {
        $this->updateField($blockId, $field, $this->pickerValue($value), 'entity_picker');
    }

    #[PreReRender]
    public function guardReRender(): void
    {
        $this->denyUnlessViewable();
        $this->page = PageKey::sanitizeSegment($this->page, 'home', 64);
        $this->locale = PageKey::sanitizeSegment($this->locale, 'default', 24);
        $this->theme = PageKey::sanitizeSegment($this->theme, 'default', 48);
        $this->channel = PageKey::sanitizeSegment($this->channel, 'default', 48);
        if (!in_array($this->viewport, ['desktop', 'tablet', 'mobile'], true)) {
            $this->viewport = 'desktop';
        }
        $this->selectedBlockId = $this->normalizeBoundedId($this->selectedBlockId, 64);
        $this->comparingRevisionId = $this->normalizeBoundedId($this->comparingRevisionId, 64);
        if (!$this->canImportExport()) {
            $this->showJson = false;
        }
        if ($this->editingMenuCode !== null) {
            $canEdit = ($this->authChecker === null || $this->authChecker->isGranted(PageBuilderPermissions::EDIT_DRAFT))
                && $this->canEditMenus();
            if (!$canEdit || $this->menuBridge === null || !$this->menuBridge->isAllowed($this->editingMenuCode)) {
                $this->editingMenuCode = null;
            }
        }
    }

    private function normalizeBoundedId(?string $raw, int $max = 64): ?string
    {
        if ($raw === null) {
            return null;
        }

        $clean = mb_substr(trim($raw), 0, $max);

        return $clean !== '' ? $clean : null;
    }

    public function mount(string $page = 'home', string $locale = 'default', string $theme = 'default', string $channel = 'default'): void
    {
        $this->denyUnlessViewable();
        $this->page = PageKey::sanitizeSegment($page, 'home', 64);
        $this->locale = PageKey::sanitizeSegment($locale, 'default', 24);
        $this->theme = PageKey::sanitizeSegment($theme, 'default', 48);
        $this->channel = PageKey::sanitizeSegment($channel, 'default', 48);

        $doc = $this->pageManager->load($this->pageKey());
        if ($doc !== null) {
            $upgraded = array_map(fn (BlockInstance $b): array => $this->upgradeBlockTree($b)->toArray(), $doc->draftBlocks);
            $this->writeBlocks($upgraded, false, false, false);
            $this->loadPageMeta($doc->draftMeta);
            $this->scheduledAt = $this->formatScheduleInput($doc->schedule);
            $this->version = $doc->version;
        } else {
            $this->writeBlocks([], false, false, false);
            $this->loadPageMeta([]);
            $this->scheduledAt = null;
            $this->version = 0;
        }
        $this->savedBlocksHash = $this->computeStateHash();
        $this->hasUnsavedChanges = false;
    }

    public function getCanUndo(): bool
    {
        return $this->readUndoStack() !== [];
    }

    public function getUndoCount(): int
    {
        return count($this->readUndoStack());
    }

    #[LiveAction]
    public function undo(): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $stack = $this->readUndoStack();
        if ($stack === []) {
            return;
        }

        $previousJson = array_pop($stack);
        $decoded = json_decode($previousJson, true);
        if (!is_array($decoded)) {
            $this->writeUndoStack($stack);

            return;
        }

        $restoredMeta = null;
        if (($decoded['__pb_undo'] ?? null) === 1 && is_string($decoded['blocks'] ?? null)) {
            $blocksDecoded = json_decode($decoded['blocks'], true);
            if (!is_array($blocksDecoded)) {
                $this->writeUndoStack($stack);

                return;
            }
            $list = array_values(array_filter($blocksDecoded, static fn (mixed $v): bool => is_array($v)));
            if (is_string($decoded['meta'] ?? null)) {
                $metaDecoded = json_decode($decoded['meta'], true);
                $restoredMeta = is_array($metaDecoded) ? $metaDecoded : [];
            }
        } else {
            $list = array_values(array_filter($decoded, static fn (mixed $v): bool => is_array($v)));
        }

        $this->writeBlocks($list, false, false, false);
        if ($this->lastWriteFailed) {
            return;
        }
        if ($restoredMeta !== null) {
            $this->loadPageMeta($restoredMeta);
        }
        $this->refreshDirtyState();
        $this->writeUndoStack($stack);
        $this->bumpStateRevision();
        if ($this->selectedBlockId !== null && $this->getSelectedBlockSchema() === null) {
            $this->selectedBlockId = null;
        }
        $this->flashMessage = $this->t('page_builder.flash.undone', 'Undid last change.');
    }

    public function isMediaPickerAvailable(): bool
    {
        return $this->mediaPicker !== null && $this->mediaPicker->isAvailable();
    }

    public function getMediaPickerProfile(): string
    {
        if ($this->mediaPicker === null || !$this->mediaPicker->isAvailable()) {
            return '';
        }

        $config = $this->mediaPicker->getPickerConfig();

        return is_string($config['profile'] ?? null) ? trim($config['profile']) : '';
    }

    /**
     * @return list<BlockInstance>
     */
    public function getBlockInstances(): array
    {
        if ($this->cachedInstances !== null && $this->cachedBlocksSource === $this->blocksJson) {
            return $this->cachedInstances;
        }

        return $this->cachedInstances = array_values(array_map(
            static fn (array $raw): BlockInstance => BlockInstance::fromArray($raw),
            $this->readBlocks(),
        ));
    }

    public function renderBlockHtml(BlockInstance $block, int $position): string
    {
        $pageKey = $this->pageKey();
        $pageKeyStr = $pageKey->toString();
        if (
            $this->editorPreloadedByType === null
            || $this->editorPreloadedKey !== $pageKeyStr
            || $this->editorPreloadedBlocksJson !== $this->blocksJson
        ) {
            $this->editorPreloadedByType = $this->pageRenderer->preloadForBlocks($pageKey, $this->getBlockInstances());
            $this->editorPreloadedKey = $pageKeyStr;
            $this->editorPreloadedBlocksJson = $this->blocksJson;
        }

        return $this->pageRenderer->renderSingleBlock(
            pageKey: $pageKey,
            block: $block,
            position: $position,
            isEditor: true,
            preloadedData: $this->editorPreloadedByType[$block->type] ?? [],
            requestContext: [
                '_editor_selected_id' => $this->selectedBlockId,
            ],
            preloadedByType: $this->editorPreloadedByType,
        );
    }

    public function getAuditReport(): AuditReport
    {
        $pageKey = $this->pageKey();
        $pageKeyStr = $pageKey->toString();
        if (
            $this->cachedAuditReport !== null
            && $this->cachedAuditPageKey === $pageKeyStr
            && $this->cachedAuditBlocksJson === $this->blocksJson
        ) {
            return $this->cachedAuditReport;
        }

        $this->cachedAuditPageKey = $pageKeyStr;
        $this->cachedAuditBlocksJson = $this->blocksJson;

        return $this->cachedAuditReport = $this->pageAuditor->audit($pageKey, $this->getBlockInstances());
    }

    /**
     * @return array<string, list<BlockMetadata>>
     */
    public function getGroupedLibrary(): array
    {
        return $this->blockRegistry->groupedMetadata();
    }

    /**
     * @return list<BlockMetadata>
     */
    public function getSlotAllowedLibrary(): array
    {
        return array_values(array_filter(
            $this->blockRegistry->allMetadata(),
            static fn (BlockMetadata $meta): bool => $meta->allowInSlots,
        ));
    }

    public function getBlockLabel(string $type): string
    {
        $default = $this->blockRegistry->getMetadata($type)?->label ?? $type;

        return $this->ui !== null ? $this->ui->blockLabel($type, $default) : $default;
    }

    public function getBlockDescription(string $type, string $default = ''): string
    {
        $fallback = $default !== '' ? $default : ($this->blockRegistry->getMetadata($type)?->description ?? '');

        return $this->ui !== null ? $this->ui->blockDescription($type, $fallback) : $fallback;
    }

    public function getGroupLabel(string $group): string
    {
        return $this->ui !== null ? $this->ui->groupLabel($group) : $group;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function t(string $key, string $default, array $params = []): string
    {
        if ($this->ui !== null) {
            return $this->ui->trans($key, $default, $params);
        }

        $replacements = [];
        foreach ($params as $name => $value) {
            $replacements[$name] = is_scalar($value) ? (string) $value : '';
        }

        return strtr($default, $replacements);
    }

    /**
     * Returns ordered slot metadata & child blocks for container blocks.
     *
     * @return array<string, array{label: string, blocks: list<BlockInstance>}>
     */
    public function getBlockSlots(BlockInstance $block): array
    {
        $definitions = $this->resolveSlotDefinitions($block);
        if ($definitions === []) {
            return [];
        }

        $result = [];
        foreach ($definitions as $slotName => $slotLabel) {
            $result[$slotName] = [
                'label' => $slotLabel,
                'blocks' => $block->slots[$slotName] ?? [],
            ];
        }

        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSelectedBlockSchema(): ?array
    {
        if ($this->selectedBlockId === null) {
            return null;
        }

        if (
            $this->cachedSelectedId === $this->selectedBlockId
            && $this->cachedSelectedBlocksJson === $this->blocksJson
        ) {
            return $this->cachedSelectedSchema;
        }
        $this->cachedSelectedId = $this->selectedBlockId;
        $this->cachedSelectedBlocksJson = $this->blocksJson;

        foreach ($this->getBlockInstances() as $block) {
            if ($block->id === $this->selectedBlockId) {
                return $this->cachedSelectedSchema = $this->buildSelectedSchemaPayload($block, null, null, null);
            }

            $nested = $this->findSelectedInSlots($block, $this->selectedBlockId);
            if ($nested !== null) {
                return $this->cachedSelectedSchema = $nested;
            }
        }

        return $this->cachedSelectedSchema = null;
    }

    /**
     * @return list<Revision>
     */
    public function getRevisions(): array
    {
        $this->denyUnlessViewable();

        return $this->pageManager->listRevisions($this->pageKey(), 10, false);
    }

    #[LiveAction]
    public function addBlock(#[LiveArg] string $type, #[LiveArg] int $index = -1): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $instance = $this->createNewInstance($type);
        if ($instance === null) {
            return;
        }

        $blocks = $this->readBlocks();
        if (count($blocks) >= 200) {
            $this->errorMessage = 'Maximum of 200 top-level blocks per page reached.';

            return;
        }
        if ($this->countTotalBlocks($blocks) >= self::MAX_TOTAL_BLOCKS) {
            $this->errorMessage = sprintf('Maximum of %d total blocks per page reached.', self::MAX_TOTAL_BLOCKS);

            return;
        }

        if ($index < 0 || $index >= count($blocks)) {
            $blocks[] = $instance->toArray();
        } else {
            $blocks = $this->insertPreservingLockedIndices($blocks, $index, $instance->toArray());
        }
        if (!$this->writeBlocks($blocks)) {
            return;
        }

        $this->selectedBlockId = $instance->id;
        $this->flashMessage = $this->t('page_builder.flash.block_added', 'Added "%label%" block.', ['%label%' => $this->getBlockLabel($type)]);
    }

    #[LiveAction]
    public function addBlockToSlot(#[LiveArg] string $parentBlockId, #[LiveArg] string $slotName, #[LiveArg] string $type): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $meta = $this->blockRegistry->getMetadata($type);
        if ($meta === null || !$meta->allowInSlots) {
            $this->errorMessage = sprintf('Block type "%s" cannot be placed inside a column slot.', $type);

            return;
        }

        $instance = $this->createNewInstance($type);
        if ($instance === null) {
            return;
        }

        $blocks = $this->readBlocks();
        if ($this->countTotalBlocks($blocks) >= self::MAX_TOTAL_BLOCKS) {
            $this->errorMessage = sprintf('Maximum of %d total blocks per page reached.', self::MAX_TOTAL_BLOCKS);

            return;
        }

        $addedSlotLabel = null;
        $found = $this->applyToBlockList($blocks, $parentBlockId, function (array &$list, int $idx, int $depth) use ($slotName, $instance, &$addedSlotLabel): bool {
            if ($depth >= $this->maxSlotDepth) {
                $this->errorMessage = 'Maximum slot nesting depth reached.';

                return false;
            }
            $parentInstance = BlockInstance::fromArray($list[$idx]);
            $validSlots = $this->resolveSlotDefinitions($parentInstance);
            if ($validSlots === [] || !array_key_exists($slotName, $validSlots)) {
                $this->errorMessage = sprintf('Invalid slot "%s" for this container block.', $slotName);

                return false;
            }

            $list[$idx]['slots'] ??= [];
            $list[$idx]['slots'][$slotName] ??= [];
            if (count($list[$idx]['slots'][$slotName]) >= self::MAX_CHILDREN_PER_SLOT) {
                $this->errorMessage = sprintf('Maximum of %d blocks per column slot reached.', self::MAX_CHILDREN_PER_SLOT);

                return false;
            }
            $list[$idx]['slots'][$slotName][] = $instance->toArray();
            $addedSlotLabel = $validSlots[$slotName];

            return true;
        });

        if (!$found) {
            if ($this->errorMessage === null) {
                $this->errorMessage = 'Parent container block not found.';
            }

            return;
        }

        if (!$this->writeBlocks($blocks)) {
            return;
        }
        $this->selectedBlockId = $instance->id;
        $this->flashMessage = $this->t('page_builder.flash.slot_block_added', 'Added "%label%" to %slot%.', [
            '%label%' => $this->getBlockLabel($type),
            '%slot%' => (string) $addedSlotLabel,
        ]);
    }

    #[LiveAction]
    public function selectBlock(#[LiveArg] ?string $blockId = null): void
    {
        $this->denyUnlessViewable();
        $this->selectedBlockId = $this->normalizeBoundedId($blockId, 64);
    }

    #[LiveAction]
    public function toggleOutline(): void
    {
        $this->denyUnlessViewable();
        $this->showOutline = !$this->showOutline;
    }

    #[LiveAction]
    public function toggleHistory(): void
    {
        $this->denyUnlessViewable();
        $this->showHistory = !$this->showHistory;
    }

    #[LiveAction]
    public function toggleJson(): void
    {
        $this->denyUnless(PageBuilderPermissions::IMPORT_EXPORT);
        $this->showJson = !$this->showJson;
    }

    #[LiveAction]
    public function moveBlock(#[LiveArg] string $blockId, #[LiveArg] int $direction): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $step = $direction < 0 ? -1 : ($direction > 0 ? 1 : 0);
        if ($step === 0) {
            return;
        }
        $blocks = $this->readBlocks();

        if ($this->applyToBlockList($blocks, $blockId, static function (array &$list, int $idx) use ($step): bool {
            if (($list[$idx]['locked'] ?? false) === true) {
                return false;
            }

            $target = $idx + $step;
            if ($target < 0 || $target >= count($list) || ($list[$target]['locked'] ?? false) === true) {
                return false;
            }

            $moved = array_splice($list, $idx, 1);
            array_splice($list, $target, 0, $moved);

            return true;
        })) {
            $this->writeBlocks($blocks);
        }
    }

    /**
     * @param list<string> $orderedIds
     */
    #[LiveAction]
    public function reorderBlocks(#[LiveArg] array $orderedIds): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();
        $byId = [];
        $lockedPositions = [];
        foreach ($blocks as $idx => $raw) {
            $id = (string) ($raw['id'] ?? '');
            if (($raw['locked'] ?? false) === true) {
                $lockedPositions[$idx] = $raw;
            } else {
                $byId[$id] = $raw;
            }
        }

        $unlockedOrdered = [];
        foreach (array_slice($orderedIds, 0, 200) as $id) {
            if (!is_string($id) && !is_int($id)) {
                continue;
            }
            $sid = (string) $id;
            if (isset($byId[$sid])) {
                $unlockedOrdered[] = $byId[$sid];
                unset($byId[$sid]);
            }
        }
        foreach ($byId as $remaining) {
            $unlockedOrdered[] = $remaining;
        }

        $reordered = [];
        $total = count($blocks);
        $cursor = 0;
        for ($i = 0; $i < $total; ++$i) {
            if (isset($lockedPositions[$i])) {
                $reordered[] = $lockedPositions[$i];
            } elseif (isset($unlockedOrdered[$cursor])) {
                $reordered[] = $unlockedOrdered[$cursor];
                ++$cursor;
            }
        }

        $this->writeBlocks($reordered);
    }

    #[LiveAction]
    public function duplicateBlock(#[LiveArg] string $blockId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();
        $canUseRawHtml = $this->canUseRawHtml();

        $totalBefore = $this->countTotalBlocks($blocks);
        if ($this->applyToBlockList($blocks, $blockId, function (array &$list, int $idx, int $depth) use ($canUseRawHtml, $totalBefore): bool {
            $limit = $depth > 0 ? 20 : 200;
            if (count($list) >= $limit) {
                $this->errorMessage = 'Maximum block limit reached.';

                return false;
            }
            $addedCount = $this->countTotalBlocks([$list[$idx]]);
            if (($totalBefore + $addedCount) > self::MAX_TOTAL_BLOCKS) {
                $this->errorMessage = sprintf('Maximum of %d total blocks per page reached.', self::MAX_TOTAL_BLOCKS);

                return false;
            }
            $copy = $this->sanitizeSingleBlockTree($this->cloneRawBlock($list[$idx]), $canUseRawHtml, $depth);
            $list = $this->insertPreservingLockedIndices($list, $idx + 1, $copy);

            return true;
        })) {
            if ($this->writeBlocks($blocks)) {
                $this->flashMessage = $this->t('page_builder.flash.block_duplicated', 'Block duplicated.');
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function countTotalBlocks(array $blocks, int $depth = 0): int
    {
        $count = 0;
        foreach ($blocks as $block) {
            ++$count;
            if ($depth < 6 && is_array($block['slots'] ?? null)) {
                foreach ($block['slots'] as $children) {
                    if (is_array($children)) {
                        $count += $this->countTotalBlocks(array_values(array_filter($children, 'is_array')), $depth + 1);
                    }
                }
            }
        }

        return $count;
    }

    #[LiveAction]
    public function toggleBlockActive(#[LiveArg] string $blockId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();

        if ($this->applyToBlockList($blocks, $blockId, static function (array &$list, int $idx): bool {
            $list[$idx]['active'] = !((bool) ($list[$idx]['active'] ?? true));

            return true;
        })) {
            $this->writeBlocks($blocks);
        }
    }

    #[LiveAction]
    public function toggleBlockLock(#[LiveArg] string $blockId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();

        if ($this->applyToBlockList($blocks, $blockId, static function (array &$list, int $idx): bool {
            $list[$idx]['locked'] = !((bool) ($list[$idx]['locked'] ?? false));

            return true;
        })) {
            $this->writeBlocks($blocks);
        }
    }

    #[LiveAction]
    public function removeBlock(#[LiveArg] string $blockId): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();

        if ($this->applyToBlockList($blocks, $blockId, function (array &$list, int $idx): bool {
            if ($this->hasLockedBlock($list[$idx])) {
                return false;
            }

            array_splice($list, $idx, 1);

            return true;
        })) {
            $this->writeBlocks($blocks);
            if ($this->selectedBlockId !== null && $this->getSelectedBlockSchema() === null) {
                $this->selectedBlockId = null;
            }
        }
    }

    /**
     * @param array<string, mixed> $rawBlock
     */
    private function hasLockedBlock(array $rawBlock, int $depth = 0): bool
    {
        if (($rawBlock['locked'] ?? false) === true) {
            return true;
        }
        if ($depth >= 6 || !is_array($rawBlock['slots'] ?? null)) {
            return false;
        }
        foreach ($rawBlock['slots'] as $children) {
            if (!is_array($children)) {
                continue;
            }
            foreach ($children as $child) {
                if (is_array($child) && $this->hasLockedBlock($child, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $list
     * @param array<string, mixed>       $item
     *
     * @return list<array<string, mixed>>
     */
    private function insertPreservingLockedIndices(array $list, int $targetIndex, array $item): array
    {
        if ($targetIndex < 0 || $targetIndex >= count($list)) {
            $list[] = $item;

            return $list;
        }

        $lockedPositions = [];
        $unlocked = [];
        $unlockedInsertAt = null;
        foreach ($list as $i => $existing) {
            if ($i >= $targetIndex && $unlockedInsertAt === null) {
                $unlockedInsertAt = count($unlocked);
            }
            if (($existing['locked'] ?? false) === true) {
                $lockedPositions[$i] = $existing;
            } else {
                $unlocked[] = $existing;
            }
        }
        if ($unlockedInsertAt === null) {
            $unlocked[] = $item;
        } else {
            array_splice($unlocked, $unlockedInsertAt, 0, [$item]);
        }

        $result = [];
        $total = count($list) + 1;
        $cursor = 0;
        for ($pos = 0; $pos < $total; ++$pos) {
            if (isset($lockedPositions[$pos])) {
                $result[] = $lockedPositions[$pos];
            } elseif (isset($unlocked[$cursor])) {
                $result[] = $unlocked[$cursor];
                ++$cursor;
            }
        }

        return $result;
    }

    #[LiveAction]
    public function updateField(
        #[LiveArg] string $blockId,
        #[LiveArg] string $field,
        #[LiveArg] string $value,
        #[LiveArg] string $type = 'text',
    ): void {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $controlKey = 'field:' . $blockId . ':' . $field;
        if (strlen($value) > 102400) {
            $this->errorMessage = 'Field value exceeds the 100 KB safety limit.';
            $this->bumpControlRev($controlKey);

            return;
        }

        $blocks = $this->readBlocks();
        $needsControlBump = false;

        if ($this->applyToBlockList($blocks, $blockId, function (array &$list, int $idx) use ($field, $value, &$needsControlBump): bool {
            $blockType = (string) ($list[$idx]['type'] ?? '');
            $resolvedType = $this->resolveSchemaFieldType($blockType, $field);
            if ($resolvedType === null || $resolvedType === FieldType::REPEATER->value) {
                return false;
            }

            $typedValue = $this->castFieldValue($value, $resolvedType, $blockType, $field);
            if (
                in_array($resolvedType, [FieldType::NUMBER->value, FieldType::SELECT->value, FieldType::COLOR_TOKEN->value], true)
                && (string) $typedValue !== $value
            ) {
                $needsControlBump = true;
            } elseif ($resolvedType === FieldType::ENTITY_PICKER->value && (string) $typedValue !== str_replace(', ', ',', trim($value))) {
                $needsControlBump = true;
            }
            $isRawHtmlBlock = $blockType === 'core.raw_html';
            $currentlyRaw = ($list[$idx]['data']['mode'] ?? 'sanitized') === 'raw';
            if ($isRawHtmlBlock && ($currentlyRaw || ($field === 'mode' && $typedValue === 'raw'))) {
                if (!$this->allowRawHtml) {
                    $this->errorMessage = 'Trusted raw HTML mode is disabled in configuration.';
                    $needsControlBump = true;

                    return false;
                }
                $this->denyUnless(PageBuilderPermissions::RAW_HTML);
            }

            $list[$idx]['data'] ??= [];
            $list[$idx]['data'][$field] = $typedValue;

            return true;
        })) {
            $this->writeBlocks($blocks);
            if ($needsControlBump || $this->lastWriteFailed) {
                $this->bumpControlRev($controlKey);
            }
        } elseif ($needsControlBump) {
            $this->bumpControlRev($controlKey);
        }
    }

    #[LiveAction]
    public function addRepeaterItem(#[LiveArg] string $blockId, #[LiveArg] string $field): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();

        if ($this->applyToBlockList($blocks, $blockId, function (array &$list, int $idx) use ($field): bool {
            $blockType = (string) ($list[$idx]['type'] ?? '');
            $current = $this->resolveEditableRepeaterItems($list[$idx], $blockType, $field);
            if ($current === null) {
                return false;
            }
            if (count($current) >= 50) {
                $this->errorMessage = 'Maximum of 50 repeater items reached.';

                return false;
            }
            $current[] = $this->buildRepeaterItemDefaults($blockType, $field);
            $list[$idx]['data'] ??= [];
            $list[$idx]['data'][$field] = array_values($current);

            return true;
        })) {
            if ($this->writeBlocks($blocks)) {
                $this->flashMessage = $this->t('page_builder.flash.item_added', 'Added item.');
            }
        }
    }

    #[LiveAction]
    public function updateRepeaterItemField(
        #[LiveArg] string $blockId,
        #[LiveArg] string $field,
        #[LiveArg] int $index,
        #[LiveArg] string $subField,
        #[LiveArg] string $value,
        #[LiveArg] string $type = 'text',
    ): void {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $controlKey = sprintf('rep:%s:%s:%d:%s', $blockId, $field, $index, $subField);
        if (strlen($value) > 102400) {
            $this->errorMessage = 'Field value exceeds the 100 KB safety limit.';
            $this->bumpControlRev($controlKey);

            return;
        }

        $blocks = $this->readBlocks();
        $needsControlBump = false;

        if ($this->applyToBlockList($blocks, $blockId, function (array &$list, int $idx) use ($field, $index, $subField, $value, &$needsControlBump): bool {
            $blockType = (string) ($list[$idx]['type'] ?? '');
            $items = $this->resolveEditableRepeaterItems($list[$idx], $blockType, $field);
            if ($items === null || !isset($items[$index])) {
                return false;
            }
            $resolvedType = $this->resolveRepeaterSubFieldType($blockType, $field, $subField);
            if ($resolvedType === null) {
                return false;
            }

            $typedValue = $this->castFieldValue($value, $resolvedType, $blockType, $field, $subField);
            if (
                in_array($resolvedType, [FieldType::NUMBER->value, FieldType::SELECT->value, FieldType::COLOR_TOKEN->value], true)
                && (string) $typedValue !== $value
            ) {
                $needsControlBump = true;
            } elseif ($resolvedType === FieldType::ENTITY_PICKER->value && (string) $typedValue !== str_replace(', ', ',', trim($value))) {
                $needsControlBump = true;
            }

            $items[$index][$subField] = $typedValue;
            $list[$idx]['data'] ??= [];
            $list[$idx]['data'][$field] = $items;

            return true;
        })) {
            $this->writeBlocks($blocks);
            if ($needsControlBump || $this->lastWriteFailed) {
                $this->bumpControlRev($controlKey);
            }
        } elseif ($needsControlBump) {
            $this->bumpControlRev($controlKey);
        }
    }

    #[LiveAction]
    public function removeRepeaterItem(#[LiveArg] string $blockId, #[LiveArg] string $field, #[LiveArg] int $index): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();

        if ($this->applyToBlockList($blocks, $blockId, function (array &$list, int $idx) use ($field, $index): bool {
            $blockType = (string) ($list[$idx]['type'] ?? '');
            $items = $this->resolveEditableRepeaterItems($list[$idx], $blockType, $field);
            if ($items === null || !isset($items[$index])) {
                return false;
            }
            array_splice($items, $index, 1);
            $list[$idx]['data'] ??= [];
            $list[$idx]['data'][$field] = array_values($items);

            return true;
        })) {
            if ($this->writeBlocks($blocks)) {
                $this->bumpStateRevision();
            }
        }
    }

    #[LiveAction]
    public function moveRepeaterItem(
        #[LiveArg] string $blockId,
        #[LiveArg] string $field,
        #[LiveArg] int $index,
        #[LiveArg] int $direction,
    ): void {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $step = $direction < 0 ? -1 : ($direction > 0 ? 1 : 0);
        if ($step === 0) {
            return;
        }
        $blocks = $this->readBlocks();

        if ($this->applyToBlockList($blocks, $blockId, function (array &$list, int $idx) use ($field, $index, $step): bool {
            $blockType = (string) ($list[$idx]['type'] ?? '');
            $items = $this->resolveEditableRepeaterItems($list[$idx], $blockType, $field);
            if ($items === null) {
                return false;
            }
            $target = $index + $step;
            if ($index < 0 || $index >= count($items) || $target < 0 || $target >= count($items)) {
                return false;
            }
            $moved = array_splice($items, $index, 1);
            array_splice($items, $target, 0, $moved);
            $list[$idx]['data'] ??= [];
            $list[$idx]['data'][$field] = array_values($items);

            return true;
        })) {
            if ($this->writeBlocks($blocks)) {
                $this->bumpStateRevision();
            }
        }
    }

    /**
     * Resolves a repeater field's editable item list with schema-default fallback and 0-based sequential keys.
     *
     * @param array<string, mixed> $rawBlock
     *
     * @return list<array<string, mixed>>|null
     */
    private function resolveEditableRepeaterItems(array $rawBlock, string $blockType, string $field): ?array
    {
        $def = $this->findSchemaFieldDefinition($blockType, $field);
        if ($def === null || $def->type !== FieldType::REPEATER) {
            return null;
        }

        $data = isset($rawBlock['data']) && is_array($rawBlock['data']) ? $rawBlock['data'] : [];
        $source = array_key_exists($field, $data) ? $data[$field] : $def->default;
        if (!is_array($source)) {
            return [];
        }

        return array_values(array_filter($source, 'is_array'));
    }

    #[LiveAction]
    public function updateMeta(#[LiveArg] string $blockId, #[LiveArg] string $section, #[LiveArg] string $key, #[LiveArg] string $value): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $blocks = $this->readBlocks();
        $controlKey = sprintf('meta:%s:%s:%s', $blockId, $section, $key);
        $needsControlBump = false;

        if ($this->applyToBlockList($blocks, $blockId, static function (array &$list, int $idx) use ($section, $key, $value, &$needsControlBump): bool {
            if ($section === 'note') {
                $cleanNote = mb_substr(trim($value), 0, 500);
                if ($cleanNote !== $value) {
                    $needsControlBump = true;
                }
                $list[$idx]['note'] = $cleanNote;

                return true;
            }

            if ($section === 'visibility') {
                if (!in_array($key, ['desktop', 'mobile', 'role', 'utm'], true)) {
                    return false;
                }
                $list[$idx]['visibility'] ??= [];
                if (in_array($key, ['desktop', 'mobile'], true)) {
                    $list[$idx]['visibility'][$key] = ($value === '1' || $value === 'true');
                } else {
                    $cleanVis = mb_substr(trim($value), 0, 120);
                    if ($cleanVis !== $value) {
                        $needsControlBump = true;
                    }
                    $list[$idx]['visibility'][$key] = $cleanVis;
                }

                return true;
            }

            if ($section === 'schedule') {
                if (!in_array($key, ['startAt', 'endAt'], true)) {
                    return false;
                }
                $list[$idx]['schedule'] ??= [];
                $trimmed = mb_substr(trim($value), 0, 40);
                if (mb_substr($trimmed, 0, 10) !== $value) {
                    $needsControlBump = true;
                }
                $list[$idx]['schedule'][$key] = $trimmed !== '' ? $trimmed : null;

                return true;
            }

            if ($section === 'style') {
                if (preg_match('/^[a-zA-Z0-9_-]{1,40}$/', $key) !== 1) {
                    return false;
                }
                $safeVal = BlockInstance::sanitizeStyleValue($value);
                if ($safeVal === null) {
                    $needsControlBump = true;

                    return false;
                }
                $list[$idx]['style'] ??= [];
                if (!is_array($list[$idx]['style'])) {
                    $list[$idx]['style'] = [];
                }
                if (!array_key_exists($key, $list[$idx]['style']) && count($list[$idx]['style']) >= self::MAX_STYLE_KEYS) {
                    $needsControlBump = true;

                    return false;
                }
                if ($safeVal !== $value) {
                    $needsControlBump = true;
                }
                $list[$idx]['style'][$key] = $safeVal;

                return true;
            }

            return false;
        })) {
            $this->writeBlocks($blocks);
            if ($needsControlBump || $this->lastWriteFailed) {
                $this->bumpControlRev($controlKey);
            }
        } elseif ($needsControlBump) {
            $this->bumpControlRev($controlKey);
        }
    }

    #[LiveAction]
    public function importJson(#[LiveArg] string $json): void
    {
        $this->denyUnless(PageBuilderPermissions::IMPORT_EXPORT);
        if (strlen($json) > 524288) {
            $this->errorMessage = 'JSON payload exceeds the 512 KB safety limit.';

            return;
        }

        $decoded = json_decode($json, true, 48);
        if (!is_array($decoded)) {
            $this->errorMessage = 'Invalid JSON format.';

            return;
        }

        $isList = array_is_list($decoded);
        if (!$isList && !is_array($decoded['draftBlocks'] ?? null) && !is_array($decoded['blocks'] ?? null)) {
            $this->errorMessage = 'Invalid JSON structure: expected a block list or page document.';

            return;
        }

        $rawBlocks = $isList
            ? $decoded
            : (is_array($decoded['draftBlocks'] ?? null) ? $decoded['draftBlocks'] : $decoded['blocks']);

        if (count($rawBlocks) > 200) {
            $this->errorMessage = 'Cannot import more than 200 top-level blocks at once.';

            return;
        }

        $canUseRawHtml = $this->canUseRawHtml();
        $valid = [];
        $seenIds = [];
        $totalBlocks = 0;
        foreach ($rawBlocks as $item) {
            if ($totalBlocks >= self::MAX_TOTAL_BLOCKS) {
                break;
            }
            if (is_array($item) && is_string($item['type'] ?? null)) {
                $sanitized = $this->sanitizeImportedRawBlock($item, $canUseRawHtml, 0, $seenIds, $totalBlocks);
                if ($sanitized !== null) {
                    $valid[] = $sanitized;
                }
            }
        }

        $prevUndoSnapshot = $this->buildUndoSnapshotJson();
        $this->writeBlocks($valid, false, false);
        if ($this->lastWriteFailed) {
            return;
        }
        $rawMeta = !$isList ? ($decoded['draftMeta'] ?? $decoded['meta'] ?? null) : null;
        if (is_array($rawMeta)) {
            $this->loadPageMeta($rawMeta);
        }
        $nextUndoSnapshot = $this->buildUndoSnapshotJson();
        if ($nextUndoSnapshot !== $prevUndoSnapshot) {
            $this->pushUndoSnapshot($prevUndoSnapshot);
        }
        if ($this->selectedBlockId !== null && $this->getSelectedBlockSchema() === null) {
            $this->selectedBlockId = null;
        }
        $this->refreshDirtyState();
        $this->bumpStateRevision();
        $this->flashMessage = $this->t('page_builder.flash.json_imported', 'Imported %count% blocks from JSON.', ['%count%' => count($valid)]);
    }

    public function getExportJson(): string
    {
        $this->denyUnless(PageBuilderPermissions::IMPORT_EXPORT);

        $payload = [
            'page' => $this->pageKey()->toString(),
            'blocks' => $this->readBlocks(),
        ];
        $meta = $this->getPageMeta();
        if ($meta['title'] !== '' || $meta['description'] !== '' || $meta['ogImage'] !== '' || $meta['noindex']) {
            $payload['meta'] = $meta;
        }

        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    #[LiveAction]
    public function autoFixIssue(#[LiveArg] string $issueCode, #[LiveArg] ?string $blockId = null): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $before = $this->getBlockInstances();
        $beforeRaw = array_map(static fn (BlockInstance $b): array => $b->toArray(), $before);
        $fixed = $this->pageAuditor->autoFix($this->pageKey(), $before, $issueCode, $blockId);
        $fixedRaw = array_map(static fn (BlockInstance $b): array => $b->toArray(), $fixed);
        if ($fixedRaw === $beforeRaw) {
            return;
        }
        if (!$this->writeBlocks($fixedRaw)) {
            return;
        }
        $this->bumpStateRevision();
        $this->flashMessage = $this->t('page_builder.flash.autofix_applied', 'Applied automatic audit fix.');
    }

    #[LiveAction]
    public function saveDraft(): void
    {
        $this->denyUnless(PageBuilderPermissions::EDIT_DRAFT);
        $this->errorMessage = null;

        try {
            $doc = $this->pageManager->saveDraft(
                key: $this->pageKey(),
                draftBlocks: $this->getBlockInstances(),
                expectedVersion: $this->version,
                updatedBy: $this->currentUsername(),
                draftMeta: $this->getPageMeta(),
            );
            $this->version = $doc->version;
            $this->savedBlocksHash = $this->computeStateHash();
            $this->hasUnsavedChanges = false;
            $this->flashMessage = $this->t('page_builder.flash.draft_saved', 'Draft saved (v%version%).', ['%version%' => $doc->version]);
        } catch (PageConflictException $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    #[LiveAction]
    public function publish(#[LiveArg] string $note = ''): void
    {
        $this->denyUnless(PageBuilderPermissions::PUBLISH);
        $this->errorMessage = null;

        $report = $this->getAuditReport();
        if ($report->hasErrors()) {
            $this->errorMessage = sprintf('Publish blocked: %d critical audit error(s) found.', $report->countBySeverity('error'));

            return;
        }

        try {
            $doc = $this->pageManager->publish(
                key: $this->pageKey(),
                publishedBy: $this->currentUsername(),
                note: mb_substr(trim($note), 0, 255),
                draftBlocks: $this->getBlockInstances(),
                expectedVersion: $this->version,
                meta: $this->getPageMeta(),
            );
            $this->version = $doc->version;
            $this->scheduledAt = null;
            $this->bumpControlRev('schedule');
            $this->savedBlocksHash = $this->computeStateHash();
            $this->hasUnsavedChanges = false;
            $this->flashMessage = $this->t('page_builder.flash.published', 'Page published as v%version%!', ['%version%' => $doc->version]);
        } catch (PageConflictException $e) {
            $this->errorMessage = $e->getMessage();
        }
    }

    #[LiveAction]
    public function restoreRevision(#[LiveArg] string $revisionId): void
    {
        $this->denyUnless(PageBuilderPermissions::ROLLBACK);
        $this->errorMessage = null;

        $revision = $this->pageManager->findRevision($this->pageKey(), $revisionId);
        if ($revision === null) {
            $this->errorMessage = sprintf('Revision "%s" not found.', $revisionId);

            return;
        }

        $rawRevisionBlocks = array_map(static fn (BlockInstance $b): array => $b->toArray(), $revision->blocks);
        if ($this->countTotalBlocks($rawRevisionBlocks) > self::MAX_TOTAL_BLOCKS) {
            $this->errorMessage = sprintf('Cannot restore revision: exceeds maximum of %d total blocks.', self::MAX_TOTAL_BLOCKS);

            return;
        }

        $canUseRawHtml = $this->canUseRawHtml();
        $seenIds = [];
        $totalBlocks = 0;
        $sanitizedRaw = [];
        foreach ($revision->blocks as $block) {
            if ($totalBlocks >= self::MAX_TOTAL_BLOCKS) {
                break;
            }
            $clean = $this->sanitizeImportedRawBlock($this->upgradeBlockTree($block)->toArray(), $canUseRawHtml, 0, $seenIds, $totalBlocks);
            if ($clean !== null) {
                $sanitizedRaw[] = $clean;
            }
        }

        $encodedPreview = json_encode($sanitizedRaw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        if (strlen($encodedPreview) > self::MAX_BLOCKS_JSON_BYTES) {
            $this->errorMessage = 'Page payload exceeds the 1 MB safety limit.';

            return;
        }

        $sanitizedInstances = array_map(static fn (array $r): BlockInstance => BlockInstance::fromArray($r), $sanitizedRaw);
        try {
            $doc = $this->pageManager->saveDraft($this->pageKey(), $sanitizedInstances, $this->version, $this->currentUsername(), $this->getPageMeta());
        } catch (PageConflictException $e) {
            $this->errorMessage = $e->getMessage();

            return;
        }

        $this->writeBlocks($sanitizedRaw, false, true, false);
        $this->bumpStateRevision();
        if ($this->selectedBlockId !== null && $this->getSelectedBlockSchema() === null) {
            $this->selectedBlockId = null;
        }
        $this->loadPageMeta($doc->draftMeta);
        $this->version = $doc->version;
        $this->savedBlocksHash = $this->computeStateHash();
        $this->hasUnsavedChanges = false;
        $this->comparingRevisionId = null;
        $this->flashMessage = $this->t('page_builder.flash.revision_restored', 'Restored revision to draft (v%version%).', ['%version%' => $doc->version]);
    }

    private function pageKey(): PageKey
    {
        return new PageKey(
            PageKey::sanitizeSegment($this->page, 'home', 64),
            PageKey::sanitizeSegment($this->locale, 'default', 24),
            PageKey::sanitizeSegment($this->theme, 'default', 48),
            PageKey::sanitizeSegment($this->channel, 'default', 48),
        );
    }

    private function canUseRawHtml(): bool
    {
        return $this->allowRawHtml
            && ($this->authChecker === null || $this->authChecker->isGranted(PageBuilderPermissions::RAW_HTML));
    }

    private function resolveSchemaFieldType(string $blockType, string $field): ?string
    {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $field) !== 1) {
            return null;
        }

        return $this->findSchemaFieldDefinition($blockType, $field)?->type->value;
    }

    private function resolveRepeaterSubFieldType(string $blockType, string $field, string $subField): ?string
    {
        if (
            preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $field) !== 1
            || preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/', $subField) !== 1
            || !$this->blockRegistry->has($blockType)
        ) {
            return null;
        }

        foreach ($this->blockRegistry->get($blockType)->getSchema()->getFields() as $def) {
            if ($def->name !== $field || $def->type !== FieldType::REPEATER) {
                continue;
            }
            foreach ($def->children as $child) {
                if ($child->name === $subField) {
                    return $child->type->value;
                }
            }
        }

        return null;
    }

    private function castFieldValue(
        string $value,
        string $type,
        string $blockType = '',
        string $field = '',
        ?string $subField = null,
    ): mixed {
        if ($type === FieldType::TOGGLE->value) {
            return $value === '1' || $value === 'true';
        }

        if ($type === FieldType::ENTITY_PICKER->value) {
            $ids = EntityPickerRegistry::sanitizeIds($value);
            $def = $this->findSchemaFieldDefinition($blockType, $field, $subField);
            if ($def !== null && !((bool) ($def->options['multiple'] ?? false))) {
                $ids = array_slice($ids, 0, 1);
            }

            return implode(',', $ids);
        }

        if ($type === FieldType::SELECT->value || $type === FieldType::COLOR_TOKEN->value) {
            return $this->castSelectFieldValue($value, $blockType, $field, $subField);
        }

        if ($type === FieldType::NUMBER->value) {
            $def = $this->findSchemaFieldDefinition($blockType, $field, $subField);
            if (is_numeric($value) && is_finite((float) $value)) {
                $f = (float) $value;
                $intVal = $f >= (float) PHP_INT_MAX ? PHP_INT_MAX : ($f <= (float) PHP_INT_MIN ? PHP_INT_MIN : (int) $f);
            } else {
                $intVal = ($def !== null && is_int($def->default)) ? $def->default : 0;
            }
            if ($def !== null) {
                $min = $def->options['min'] ?? null;
                $max = $def->options['max'] ?? null;
                if (is_int($min) && $intVal < $min) {
                    $intVal = $min;
                }
                if (is_int($max) && $intVal > $max) {
                    $intVal = $max;
                }
            }

            return $intVal;
        }

        return $value;
    }

    private function castSelectFieldValue(string $value, string $blockType, string $field, ?string $subField): string|int
    {
        $def = $this->findSchemaFieldDefinition($blockType, $field, $subField);
        $choices = $def !== null && is_array($def->options['choices'] ?? null)
            ? array_values($def->options['choices'])
            : [];
        if ($choices === []) {
            return $value;
        }

        foreach ($choices as $choice) {
            if (is_scalar($choice) && (string) $choice === $value) {
                return is_int($choice) && is_numeric($value) ? $choice : $value;
            }
        }

        if ($def !== null && ($def->options['allowUnlisted'] ?? false) === true) {
            $trimmed = trim($value);
            if ($trimmed === '' || preg_match('/^[A-Za-z0-9_.:-]{1,64}$/', $trimmed) === 1) {
                return $trimmed;
            }
        }

        if ($def !== null && is_int($def->default)) {
            return $def->default;
        }

        return $def !== null && is_scalar($def->default)
            ? (string) $def->default
            : (is_int($choices[0] ?? null) ? $choices[0] : (is_scalar($choices[0] ?? null) ? (string) $choices[0] : ''));
    }

    private function findSchemaFieldDefinition(string $blockType, string $field, ?string $subField = null): ?FieldDefinition
    {
        if ($blockType === '' || $field === '' || !$this->blockRegistry->has($blockType)) {
            return null;
        }

        foreach ($this->blockRegistry->get($blockType)->getSchema()->getFields() as $def) {
            if ($def->name !== $field) {
                continue;
            }
            if ($subField === null) {
                return $def;
            }
            foreach ($def->children as $child) {
                if ($child->name === $subField) {
                    return $child;
                }
            }

            return null;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRepeaterItemDefaults(string $blockType, string $fieldName): array
    {
        if (!$this->blockRegistry->has($blockType)) {
            return [];
        }

        foreach ($this->blockRegistry->get($blockType)->getSchema()->getFields() as $def) {
            if ($def->name !== $fieldName) {
                continue;
            }
            $item = [];
            foreach ($def->children as $child) {
                $item[$child->name] = $child->default ?? ($child->type->value === 'toggle' ? true : '');
            }

            return $item;
        }

        return [];
    }

    private function createNewInstance(string $type): ?BlockInstance
    {
        if (!$this->blockRegistry->has($type)) {
            $this->errorMessage = sprintf('Block type not found: %s', $type);

            return null;
        }

        $handler = $this->blockRegistry->get($type);
        $meta = $this->blockRegistry->getMetadata($type);

        return new BlockInstance(
            id: 'blk_' . bin2hex(random_bytes(5)),
            type: $type,
            schemaVersion: $meta?->schemaVersion ?? 1,
            active: true,
            data: $handler->getDefaultData(),
        );
    }

    /**
     * @return array<string, string>
     */
    private function resolveSlotDefinitions(BlockInstance $block): array
    {
        if ($this->blockRegistry->has($block->type)) {
            $handler = $this->blockRegistry->get($block->type);
            if ($handler instanceof SlotContainerInterface) {
                $effectiveBlock = $block;
                if ($handler instanceof BlockUpgraderInterface) {
                    $meta = $this->blockRegistry->getMetadata($block->type);
                    if ($meta !== null && $block->schemaVersion < $meta->schemaVersion) {
                        $effectiveBlock = $block->withUpgradedData($handler->upgrade($block->data, $block->schemaVersion), $meta->schemaVersion);
                    }
                }

                return $handler->getSlotDefinitions($effectiveBlock);
            }
        }

        $fallback = [];
        foreach (array_keys($block->slots) as $slotName) {
            $fallback[$slotName] = ucfirst($slotName);
        }

        return $fallback;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSelectedSchemaPayload(
        BlockInstance $block,
        ?BlockInstance $parent,
        ?string $slotName,
        ?string $slotLabel,
    ): array {
        $handler = $this->blockRegistry->has($block->type) ? $this->blockRegistry->get($block->type) : null;
        $fields = $handler !== null ? $handler->getSchema()->toArray() : [];
        $settingsTemplate = $handler?->getSettingsTemplate();

        return [
            'block' => $block,
            'label' => $this->getBlockLabel($block->type),
            'fields' => $fields,
            'settingsTemplate' => $settingsTemplate,
            'slots' => $this->getBlockSlots($block),
            'parentId' => $parent?->id,
            'parentLabel' => $parent !== null ? $this->getBlockLabel($parent->type) : null,
            'slotName' => $slotName,
            'slotLabel' => $slotLabel,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findSelectedInSlots(BlockInstance $parent, string $targetId, int $depth = 0): ?array
    {
        if ($depth >= $this->maxSlotDepth) {
            return null;
        }

        $slotDefs = $this->resolveSlotDefinitions($parent);
        foreach ($parent->slots as $slotName => $children) {
            $slotLabel = $slotDefs[$slotName] ?? ucfirst($slotName);
            foreach ($children as $child) {
                if ($child->id === $targetId) {
                    return $this->buildSelectedSchemaPayload($child, $parent, $slotName, $slotLabel);
                }

                $deeper = $this->findSelectedInSlots($child, $targetId, $depth + 1);
                if ($deeper !== null) {
                    return $deeper;
                }
            }
        }

        return null;
    }

    /**
     * Locates a block either at the root level or inside any nested container slot and applies a mutation.
     *
     * @param list<array<string, mixed>>                             $blocks
     * @param callable(list<array<string, mixed>>&, int, int): bool  $mutator
     */
    private function applyToBlockList(array &$blocks, string $blockId, callable $mutator, int $depth = 0): bool
    {
        $idx = $this->findIndex($blocks, $blockId);
        if ($idx !== null) {
            return $mutator($blocks, $idx, $depth);
        }

        if ($depth >= $this->maxSlotDepth) {
            return false;
        }

        foreach ($blocks as &$parent) {
            if (!isset($parent['slots']) || !is_array($parent['slots'])) {
                continue;
            }
            foreach ($parent['slots'] as &$slotChildren) {
                if (!is_array($slotChildren)) {
                    continue;
                }
                if ($this->applyToBlockList($slotChildren, $blockId, $mutator, $depth + 1)) {
                    return true;
                }
            }
            unset($slotChildren);
        }
        unset($parent);

        return false;
    }

    /**
     * Convenience wrapper for single-block clone/section sanitization.
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function sanitizeSingleBlockTree(array $raw, bool $canUseRawHtml, int $depth = 0): array
    {
        $seenIds = [];
        $totalBlocks = 0;

        return $this->sanitizeImportedRawBlock($raw, $canUseRawHtml, $depth, $seenIds, $totalBlocks) ?? $raw;
    }

    /**
     * Enforces RAW_HTML permission, schema data types, unique block IDs, and slot/total block caps on imported block arrays.
     *
     * @param array<string, mixed> $raw
     * @param array<string, true>  $seenIds
     *
     * @return array<string, mixed>|null
     */
    private function sanitizeImportedRawBlock(array $raw, bool $canUseRawHtml, int $depth, array &$seenIds, int &$totalBlocks): ?array
    {
        if ($totalBlocks >= self::MAX_TOTAL_BLOCKS) {
            return null;
        }
        ++$totalBlocks;

        $rawSlots = isset($raw['slots']) && is_array($raw['slots']) ? $raw['slots'] : [];
        $raw['slots'] = [];
        $flatInstance = BlockInstance::fromArray($raw);
        $raw = $flatInstance->toArray();
        $raw['note'] = mb_substr($raw['note'], 0, 500);
        $raw['id'] = $this->sanitizeImportedBlockId($raw['id'] ?? null, $seenIds);

        $type = is_string($raw['type'] ?? null) ? $raw['type'] : '';
        $rawData = is_array($raw['data'] ?? null) ? $raw['data'] : [];
        $schemaVersion = $flatInstance->schemaVersion;
        if ($this->blockRegistry->has($type)) {
            $handler = $this->blockRegistry->get($type);
            $meta = $this->blockRegistry->getMetadata($type);
            if ($handler instanceof BlockUpgraderInterface && $meta !== null && $schemaVersion < $meta->schemaVersion) {
                $rawData = $handler->upgrade($rawData, $schemaVersion);
                $schemaVersion = $meta->schemaVersion;
                $raw['v'] = $schemaVersion;
            }
            $rawData = $handler->getSchema()->sanitizeData($rawData);
        }
        if ($type === 'core.raw_html' && !$canUseRawHtml) {
            $rawData['mode'] = 'sanitized';
        }
        $raw['data'] = $rawData;

        if ($depth >= $this->maxSlotDepth || $rawSlots === []) {
            $raw['slots'] = [];

            return $raw;
        }

        $raw['slots'] = $this->sanitizeImportedSlotMap($type, $flatInstance->withUpgradedData($rawData, $schemaVersion), $rawSlots, $canUseRawHtml, $depth, $seenIds, $totalBlocks);

        return $raw;
    }

    /**
     * @param array<string, true> $seenIds
     */
    private function sanitizeImportedBlockId(mixed $rawId, array &$seenIds): string
    {
        $id = is_string($rawId) ? trim($rawId) : '';
        if ($id === '' || preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) !== 1 || isset($seenIds[$id])) {
            $id = 'blk_' . bin2hex(random_bytes(5));
        }
        $seenIds[$id] = true;

        return $id;
    }

    /**
     * @param array<mixed, mixed> $rawSlots
     * @param array<string, true> $seenIds
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function sanitizeImportedSlotMap(
        string $type,
        BlockInstance $flatBlock,
        array $rawSlots,
        bool $canUseRawHtml,
        int $depth,
        array &$seenIds,
        int &$totalBlocks,
    ): array {
        $allowedSlotNames = null;
        if ($this->blockRegistry->has($type)) {
            $handler = $this->blockRegistry->get($type);
            if (!$handler instanceof SlotContainerInterface) {
                return [];
            }
            $allowedSlotNames = array_keys($handler->getSlotDefinitions($flatBlock));
        }

        $cleanSlots = [];
        foreach (array_slice($rawSlots, 0, self::MAX_SLOTS_PER_BLOCK, true) as $slotName => $children) {
            if (!is_string($slotName) || preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,39}$/', $slotName) !== 1 || !is_array($children)) {
                continue;
            }
            if ($allowedSlotNames !== null && !in_array($slotName, $allowedSlotNames, true)) {
                continue;
            }
            $cleanChildren = [];
            foreach (array_slice($children, 0, self::MAX_CHILDREN_PER_SLOT) as $child) {
                if ($totalBlocks >= self::MAX_TOTAL_BLOCKS) {
                    break;
                }
                if (!is_array($child)) {
                    continue;
                }
                $childType = (string) ($child['type'] ?? '');
                $meta = $this->blockRegistry->getMetadata($childType);
                if ($meta !== null && !$meta->allowInSlots) {
                    continue;
                }
                $cleanChild = $this->sanitizeImportedRawBlock($child, $canUseRawHtml, $depth + 1, $seenIds, $totalBlocks);
                if ($cleanChild !== null) {
                    $cleanChildren[] = $cleanChild;
                }
            }
            $cleanSlots[$slotName] = $cleanChildren;
        }

        return $cleanSlots;
    }

    /**
     * Deep-clones a raw block array with fresh unique IDs for both the block and any nested slot children.
     *
     * @param array<string, mixed> $raw
     *
     * @return array<string, mixed>
     */
    private function cloneRawBlock(array $raw, int $depth = 0): array
    {
        $copy = $raw;
        $copy['id'] = 'blk_' . bin2hex(random_bytes(5));
        $copy['locked'] = false;

        if ($depth < 6 && isset($copy['slots']) && is_array($copy['slots'])) {
            foreach ($copy['slots'] as $slotName => $children) {
                if (!is_array($children)) {
                    continue;
                }
                $cleanChildren = [];
                foreach ($children as $child) {
                    if (is_array($child)) {
                        $cleanChildren[] = $this->cloneRawBlock($child, $depth + 1);
                    }
                }
                $copy['slots'][$slotName] = $cleanChildren;
            }
        } elseif ($depth >= 6) {
            $copy['slots'] = [];
        }

        return $copy;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function readBlocks(): array
    {
        if ($this->cachedRawBlocks !== null && $this->cachedBlocksSource === $this->blocksJson) {
            return $this->cachedRawBlocks;
        }

        $this->cachedInstances = null;
        $this->editorPreloadedByType = null;
        $this->cachedBlocksSource = $this->blocksJson;

        $decoded = json_decode($this->blocksJson, true);
        if (!is_array($decoded)) {
            return $this->cachedRawBlocks = [];
        }

        $list = [];
        foreach ($decoded as $item) {
            if (is_array($item)) {
                $list[] = $item;
            }
        }

        return $this->cachedRawBlocks = $list;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function writeBlocks(array $blocks, bool $markDirty = true, bool $pushUndo = true, bool $enforceSizeLimit = true): bool
    {
        $this->lastWriteFailed = false;
        $normalizedBlocks = array_values($blocks);
        $nextJson = json_encode(
            $normalizedBlocks,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
        if ($enforceSizeLimit && strlen($nextJson) > self::MAX_BLOCKS_JSON_BYTES) {
            $this->lastWriteFailed = true;
            $this->errorMessage = 'Page payload exceeds the 1 MB safety limit.';

            return false;
        }
        if ($nextJson === $this->blocksJson) {
            return false;
        }

        if ($pushUndo) {
            $this->pushUndoSnapshot($this->buildUndoSnapshotJson());
        }

        $this->editorPreloadedByType = null;
        $this->editorPreloadedKey = null;
        $this->editorPreloadedBlocksJson = null;
        $this->cachedRawBlocks = $normalizedBlocks;
        $this->cachedInstances = null;
        $this->blocksJson = $nextJson;
        $this->cachedBlocksSource = $nextJson;
        if ($markDirty) {
            $this->refreshDirtyState();
        }

        return true;
    }

    private function refreshDirtyState(): void
    {
        $this->hasUnsavedChanges = $this->savedBlocksHash === ''
            || $this->computeStateHash() !== $this->savedBlocksHash;
    }

    public function getEditorUid(): string
    {
        return strtr(
            $this->page . '-' . $this->locale . '-' . $this->theme . '-' . $this->channel,
            [':' => '-', '/' => '-', ' ' => '-'],
        );
    }

    public function controlId(string $prefix, string $key): string
    {
        $safeKey = (string) preg_replace('/[^A-Za-z0-9_-]+/', '-', $key);
        $ctrlRev = is_int($this->controlRevs[$key] ?? null) ? $this->controlRevs[$key] : 0;

        return sprintf('%s-%s-%s-r%d-c%d', $prefix, $this->getEditorUid(), $safeKey, $this->stateRevision, $ctrlRev);
    }

    private function bumpControlRev(string $key): void
    {
        $current = is_int($this->controlRevs[$key] ?? null) ? $this->controlRevs[$key] : 0;
        unset($this->controlRevs[$key]);
        $this->controlRevs[$key] = $current + 1;
        if (count($this->controlRevs) > 64) {
            $this->controlRevs = array_slice($this->controlRevs, -64, null, true);
        }
    }

    private function bumpStateRevision(): void
    {
        ++$this->stateRevision;
        $this->controlRevs = [];
    }

    public function getStateHash(): string
    {
        return $this->computeStateHash();
    }

    private function computeStateHash(): string
    {
        $ctx = hash_init('sha256');
        hash_update($ctx, $this->blocksJson);
        hash_update($ctx, '|');
        hash_update($ctx, $this->metaJson);

        return substr(hash_final($ctx), 0, 16);
    }

    private function buildUndoSnapshotJson(): string
    {
        if ($this->metaJson === '{}' || $this->metaJson === '') {
            return $this->blocksJson;
        }

        return json_encode(
            [
                '__pb_undo' => 1,
                'blocks' => $this->blocksJson,
                'meta' => $this->metaJson,
            ],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
    }

    private function dateTimeParser(): LocalDateTimeParser
    {
        return $this->dateTimeParser ?? new LocalDateTimeParser();
    }

    private function upgradeBlockTree(BlockInstance $block, int $depth = 0): BlockInstance
    {
        $upgraded = $block;
        if ($this->blockRegistry->has($block->type)) {
            $handler = $this->blockRegistry->get($block->type);
            $meta = $this->blockRegistry->getMetadata($block->type);
            if ($handler instanceof BlockUpgraderInterface && $meta !== null && $block->schemaVersion < $meta->schemaVersion) {
                $upgraded = new BlockInstance(
                    id: $block->id,
                    type: $block->type,
                    schemaVersion: $meta->schemaVersion,
                    active: $block->active,
                    data: $handler->upgrade($block->data, $block->schemaVersion),
                    slots: $block->slots,
                    style: $block->style,
                    visibility: $block->visibility,
                    schedule: $block->schedule,
                    locked: $block->locked,
                    globalRef: $block->globalRef,
                    note: $block->note,
                );
            }
        }

        if ($depth >= 6 || $upgraded->slots === []) {
            return $upgraded;
        }

        $upgradedSlots = [];
        foreach ($upgraded->slots as $slotName => $children) {
            $upgradedSlots[$slotName] = array_map(
                fn (BlockInstance $child): BlockInstance => $this->upgradeBlockTree($child, $depth + 1),
                $children,
            );
        }

        return new BlockInstance(
            id: $upgraded->id,
            type: $upgraded->type,
            schemaVersion: $upgraded->schemaVersion,
            active: $upgraded->active,
            data: $upgraded->data,
            slots: $upgradedSlots,
            style: $upgraded->style,
            visibility: $upgraded->visibility,
            schedule: $upgraded->schedule,
            locked: $upgraded->locked,
            globalRef: $upgraded->globalRef,
            note: $upgraded->note,
        );
    }

    /**
     * @return list<string>
     */
    private function readUndoStack(): array
    {
        $decoded = json_decode($this->undoStackJson, true);
        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, static fn (mixed $v): bool => is_string($v)));
    }

    /**
     * @param list<string> $stack
     */
    private function writeUndoStack(array $stack): void
    {
        $this->undoStackJson = json_encode(array_values($stack), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private function pushUndoSnapshot(string $snapshotJson): void
    {
        $stack = $this->readUndoStack();
        if ($stack !== [] && end($stack) === $snapshotJson) {
            return;
        }

        $stack[] = $snapshotJson;
        if (count($stack) > 10) {
            $stack = array_slice($stack, -10);
        }

        // Keep LiveComponent state lightweight (max 256 KB undo history) without repeated JSON encodes
        $estimatedBytes = 2;
        foreach ($stack as $entry) {
            $estimatedBytes += strlen($entry) + 4;
        }
        while ($stack !== [] && $estimatedBytes > self::MAX_UNDO_BYTES) {
            $dropped = array_shift($stack);
            $estimatedBytes -= strlen($dropped) + 4;
        }

        $encoded = json_encode(array_values($stack), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        while ($stack !== [] && strlen($encoded) > self::MAX_UNDO_BYTES) {
            array_shift($stack);
            $encoded = json_encode(array_values($stack), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        }

        $this->undoStackJson = $encoded;
    }

    /**
     * @param list<array<string, mixed>> $blocks
     */
    private function findIndex(array $blocks, string $blockId): ?int
    {
        foreach ($blocks as $idx => $raw) {
            if (($raw['id'] ?? '') === $blockId) {
                return $idx;
            }
        }

        return null;
    }

    private function currentUsername(): ?string
    {
        return $this->tokenStorage?->getToken()?->getUser()?->getUserIdentifier();
    }

    private function denyUnlessViewable(): void
    {
        if (
            $this->authChecker !== null
            && !$this->authChecker->isGranted(PageBuilderPermissions::VIEW)
            && !$this->authChecker->isGranted(PageBuilderPermissions::EDIT_DRAFT)
        ) {
            throw new AccessDeniedException(sprintf('Missing permission: %s', PageBuilderPermissions::VIEW));
        }
    }

    private function denyUnless(string $permission): void
    {
        if ($this->authChecker !== null && !$this->authChecker->isGranted($permission)) {
            throw new AccessDeniedException(sprintf('Missing permission: %s', $permission));
        }
    }
}
