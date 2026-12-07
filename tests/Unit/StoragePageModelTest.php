<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use DateTimeImmutable;
use Doctrine\DBAL\DriverManager;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Exception\PageBuilderException;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageMeta;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\DoctrineDbalStorage;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Storage\JsonFileStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;

final class StoragePageModelTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function storages(): iterable
    {
        yield 'memory' => ['memory'];
        yield 'json' => ['json'];
        yield 'dbal-sqlite' => ['dbal'];
    }

    #[DataProvider('storages')]
    public function testMetaAndScheduleRoundTripWithoutTouchingTheDraft(string $type): void
    {
        $storage = $this->makeStorage($type);
        $key = new PageKey('home');
        $meta = ['title' => 'Summer Sale', 'description' => "Line1\nLine2", 'noindex' => '1', 'evil' => 'x'];

        $v1 = $storage->saveDraft($key, [new BlockInstance('a', 'core.cta')], null, 'ed', $meta);
        self::assertSame(1, $v1->version);
        self::assertSame(['title' => 'Summer Sale', 'description' => 'Line1 Line2', 'noindex' => true], $storage->load($key)?->draftMeta);

        $v2 = $storage->publish($key, 'ed', 'first', null, 1);
        self::assertSame('Summer Sale', $storage->load($key)?->publishedMeta['title'] ?? null);

        $at = new DateTimeImmutable('+1 day');
        $v3 = $storage->saveSchedule($key, new PageSchedule($at, [new BlockInstance('s', 'core.faq')], ['title' => 'Black Friday'], 'ed'), $v2->version);
        $v4 = $storage->saveDraft($key, [new BlockInstance('later', 'core.cta')], $v3->version, 'ed');

        $loaded = $storage->load($key);
        self::assertNotNull($loaded?->schedule, 'Editing the draft must keep the pending schedule.');
        self::assertSame('later', $loaded->draftBlocks[0]->id);
        self::assertSame('a', $loaded->effectivePublishedBlocks()[0]->id, 'Before go-live visitors still see the published version.');
        self::assertSame('s', $loaded->effectivePublishedBlocks($at->modify('+1 minute'))[0]->id, 'At go-live time the snapshot is served immediately.');
        self::assertSame('Black Friday', $loaded->effectivePublishedMeta($at->modify('+1 minute'))['title'] ?? null);

        $promoted = $storage->publish($key, 'scheduler', 'Scheduled publish', $loaded->schedule->blocks, $v4->version, $loaded->schedule->meta, true);
        $final = $storage->load($key);
        self::assertSame($promoted->version, $final?->version);
        self::assertNull($final->schedule);
        self::assertSame('s', $final->publishedBlocks[0]->id);
        self::assertSame('later', $final->draftBlocks[0]->id, 'keepDraft must not overwrite later draft edits.');
        self::assertSame('Black Friday', $final->publishedMeta['title'] ?? null);

        $this->expectException(PageConflictException::class);
        $storage->saveSchedule($key, null, 1);
    }

    public function testDbalStillReadsLegacyPlainListRows(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalStorage($connection);
        $storage->ensureSchema();
        $connection->insert('liveux_pb_pages', [
            'page_key' => 'legacy::default::default::default',
            'code' => 'legacy',
            'locale' => 'default',
            'theme' => 'default',
            'channel' => 'default',
            'draft_json' => '[{"id":"x1","type":"core.cta"}]',
            'published_json' => '[{"id":"x1","type":"core.cta"}]',
            'version' => 3,
        ]);

        $doc = $storage->load(new PageKey('legacy'));
        self::assertSame('x1', $doc?->draftBlocks[0]->id);
        self::assertSame([], $doc->draftMeta);
        self::assertNull($doc->schedule);
        self::assertSame(3, $doc->version);
    }

    public function testPageManagerSchedulesCopiesAndManagesSections(): void
    {
        $manager = new PageManager(new InMemoryStorage(), $this->dispatcher());
        $home = new PageKey('home');
        $manager->publish($home, 'ed', 'v1', [new BlockInstance('old', 'core.cta')]);

        $at = new DateTimeImmutable('+2 hours');
        $scheduled = $manager->schedulePublish($home, $at, [new BlockInstance('new', 'core.cta')], ['title' => 'T'], 'ed', $manager->load($home)?->version);
        self::assertSame('new', $scheduled->schedule?->blocks[0]->id);
        self::assertSame([], $manager->publishDueSchedules(), 'Not due yet.');

        $published = $manager->publishDueSchedules($at->modify('+1 second'));
        self::assertCount(1, $published);
        self::assertSame('new', $manager->load($home)?->publishedBlocks[0]->id);
        self::assertNull($manager->load($home)->schedule);

        $copy = $manager->copyPage($home, new PageKey('home', 'en'), 'ed');
        self::assertSame('new', $copy->draftBlocks[0]->id);
        self::assertNull($copy->publishedBlocks, 'A copy starts as an unpublished draft.');
        try {
            $manager->copyPage($home, new PageKey('home', 'en'));
            self::fail('Copying onto an existing page must be refused.');
        } catch (PageBuilderException) {
            self::addToAssertionCount(1);
        }

        $section = $manager->saveSection(new BlockInstance('hero1', 'core.hero_slider', data: ['x' => 1]), '  Summer hero  ', 'ed');
        self::assertSame('Summer hero', $section->note);
        self::assertCount(1, $manager->listSections());
        self::assertNotContains(PageKey::SECTIONS_CODE, array_map(static fn (PageKey $k): string => $k->code, $manager->listPages()), 'Internal docs stay hidden.');
        $manager->deleteSection('hero1');
        self::assertSame([], $manager->listSections());

        self::assertSame(PageKey::SECTIONS_CODE, PageKey::fromString(PageKey::sections()->toString())->code, 'Reserved code survives round-trips.');
        self::assertSame('pb_sections', PageKey::sanitizeSegment('__pb_sections', 'home'), 'Users can never create internal codes.');
        self::assertSame([], PageMeta::normalize('nope'));
    }

    public function testDbalLoadPublishedSummariesWithMetaScheduleAndChunkedLoadMany(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $storage = new DoctrineDbalStorage($connection);
        $storage->ensureSchema();

        $liveKey = new PageKey('landing');
        $v1 = $storage->saveDraft($liveKey, [new BlockInstance('a', 'core.cta')], null, 'ed', ['title' => 'Landing Live', 'noindex' => true]);
        $storage->publish($liveKey, 'ed', 'v1', null, $v1->version);

        $schedKey = new PageKey('campaign');
        $sv1 = $storage->saveDraft($schedKey, [new BlockInstance('d', 'core.cta')], null, 'ed', ['title' => 'Draft Title']);
        $storage->saveSchedule(
            $schedKey,
            new PageSchedule(new DateTimeImmutable('-5 minutes'), [new BlockInstance('s1', 'core.cta'), new BlockInstance('s2', 'core.faq')], ['title' => 'Due Scheduled'], 'ed'),
            $sv1->version,
        );

        // Internal document must remain hidden from loadPublishedSummaries()
        $storage->saveDraft(PageKey::sections(), [new BlockInstance('sec1', 'core.cta')], null, 'ed', null, 'Saved Section');

        $summaries = $storage->loadPublishedSummaries();
        $byCode = [];
        foreach ($summaries as $row) {
            $byCode[$row['key']->code] = $row;
        }

        self::assertArrayHasKey('landing', $byCode);
        self::assertSame('Landing Live', $byCode['landing']['meta']['title'] ?? null);
        self::assertTrue($byCode['landing']['meta']['noindex'] ?? false);

        self::assertArrayHasKey('campaign', $byCode);
        self::assertSame('Due Scheduled', $byCode['campaign']['meta']['title'] ?? null);
        self::assertArrayNotHasKey(PageKey::SECTIONS_CODE, $byCode);

        $keys = [$liveKey, $schedKey];
        for ($i = 0; $i < 503; ++$i) {
            $keys[] = new PageKey('missing_' . $i);
        }
        $loaded = $storage->loadMany($keys);
        self::assertCount(2, $loaded);
        self::assertArrayHasKey($liveKey->toString(), $loaded);
        self::assertArrayHasKey($schedKey->toString(), $loaded);
    }

    private function makeStorage(string $type): PageStorageInterface
    {
        if ($type === 'memory') {
            return new InMemoryStorage();
        }
        if ($type === 'json') {
            $dir = sys_get_temp_dir() . '/pb_test_' . bin2hex(random_bytes(4));
            $this->tempDirs[] = $dir;

            return new JsonFileStorage($dir);
        }

        return new DoctrineDbalStorage(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }

    private function dispatcher(): EventDispatcherInterface
    {
        return new class implements EventDispatcherInterface {
            public function dispatch(object $event): object
            {
                return $event;
            }
        };
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
