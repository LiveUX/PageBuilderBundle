<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule;
use LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\JsonFileStorage;
use PHPUnit\Framework\TestCase;

final class CoreArchitectureTest extends TestCase
{
    public function testBlockAndPageDocumentRoundTripPreservesSlots(): void
    {
        $child = new BlockInstance(id: 'c1', type: 'core.cta', data: ['title' => 'Child CTA']);
        $parent = new BlockInstance(
            id: 'p1',
            type: 'core.columns',
            data: ['ratio' => '50/50'],
            slots: ['left' => [$child]],
            locked: true,
            note: 'Editorial note',
        );

        $doc = new PageDocument(
            key: new PageKey('home', 'tr', 'standart', 'b2b'),
            draftBlocks: [$parent],
            version: 3,
        );

        $restored = PageDocument::fromArray($doc->toArray());

        self::assertSame('home::tr::standart::b2b', $restored->key->toString());
        self::assertSame(3, $restored->version);
        self::assertCount(1, $restored->draftBlocks);
        self::assertTrue($restored->draftBlocks[0]->locked);
        self::assertSame('Editorial note', $restored->draftBlocks[0]->note);
        self::assertCount(1, $restored->draftBlocks[0]->slots['left'] ?? []);
        self::assertSame('Child CTA', $restored->draftBlocks[0]->slots['left'][0]->data['title']);
    }

    public function testOptimisticLockingAndRevisionsInMemoryStorage(): void
    {
        $storage = new InMemoryStorage();
        $key = new PageKey('home');

        $v1 = $storage->saveDraft($key, [new BlockInstance('b1', 'core.cta', data: ['title' => 'V1'])], null, 'admin');
        self::assertSame(1, $v1->version);

        $v2 = $storage->publish($key, 'admin', 'First release');
        self::assertSame(2, $v2->version);
        self::assertNotNull($v2->publishedBlocks);

        $revisions = $storage->listRevisions($key);
        self::assertCount(1, $revisions);
        self::assertSame('First release', $revisions[0]->note);

        $this->expectException(PageConflictException::class);
        $storage->saveDraft($key, [], expectedVersion: 1);
    }

    public function testJsonFileStoragePersistsAndRestoresRevisions(): void
    {
        $tmpDir = sys_get_temp_dir() . '/liveux_pb_test_' . bin2hex(random_bytes(4));
        try {
            $storage = new JsonFileStorage($tmpDir);
            $key = new PageKey('landing_fuar', 'tr');

            $storage->saveDraft($key, [new BlockInstance('b1', 'core.announcement', data: ['title' => 'Fuar 2026'])], null, 'editor');
            $storage->publish($key, 'editor', 'Launch');
            $revs = $storage->listRevisions($key);
            self::assertCount(1, $revs);

            $storage->saveDraft($key, [new BlockInstance('b2', 'core.cta', data: ['title' => 'Changed'])]);
            $restored = $storage->restoreRevision($key, $revs[0]->id, 'editor');

            self::assertCount(1, $restored->draftBlocks);
            self::assertSame('Fuar 2026', $restored->draftBlocks[0]->data['title']);
        } finally {
            $this->removeDirectory($tmpDir);
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    public function testPageAuditorDetectsAndAutoFixesScheduleAndGhostDevice(): void
    {
        $auditor = new PageAuditor([new ScheduleAndVisibilityAuditRule()]);
        $key = new PageKey('home');

        $blocks = [
            new BlockInstance(
                id: 'b1',
                type: 'core.announcement',
                active: true,
                visibility: ['desktop' => false, 'mobile' => false],
                schedule: ['startAt' => '2025-01-01', 'endAt' => '2025-02-01'],
            ),
        ];

        $report = $auditor->audit($key, $blocks);
        self::assertLessThan(100, $report->score);
        self::assertCount(2, $report->issues);

        $fixed = $auditor->autoFix($key, $blocks, ScheduleAndVisibilityAuditRule::CODE_GHOST_DEVICE, 'b1');
        $fixed = $auditor->autoFix($key, $fixed, ScheduleAndVisibilityAuditRule::CODE_SCHEDULE_EXPIRED, 'b1');

        self::assertTrue($fixed[0]->visibility['desktop']);
        self::assertTrue($fixed[0]->visibility['mobile']);
        self::assertFalse($fixed[0]->active);
    }

    public function testLinkValidatorRejectsJavascriptAndDataSchemes(): void
    {
        $validator = new LinkValidator();

        self::assertTrue($validator->isSafe('/kategoriler/kalemler'));
        self::assertTrue($validator->isSafe('https://etkinpromosyon.com'));
        self::assertTrue($validator->isSafe('mailto:info@etkinpromosyon.com'));
        self::assertTrue($validator->isSafe('#fuar-urunleri'));

        self::assertFalse($validator->isSafe('javascript:alert(1)'));
        self::assertFalse($validator->isSafe('data:text/html,<script>alert(1)</script>'));
        self::assertFalse($validator->isSafe('//evil.example.com/phish'));
        self::assertSame('', $validator->sanitize('javascript:void(0)'));
    }

    public function testColumnsBlockSlotDefinitionsSwitchBetweenTwoAndThreeColumns(): void
    {
        $block = new ColumnsBlock();

        $twoCols = $block->getSlotDefinitions(new BlockInstance('c2', 'core.columns', data: ['ratio' => '50-50']));
        self::assertSame(['left', 'right'], array_keys($twoCols));

        $threeCols = $block->getSlotDefinitions(new BlockInstance('c3', 'core.columns', data: ['ratio' => '33-33-33']));
        self::assertSame(['left', 'right', 'third'], array_keys($threeCols));
    }
}
