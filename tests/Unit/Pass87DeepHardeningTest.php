<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Tests\Unit;

use DateTimeImmutable;
use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Auditor\Rule\BlockIntegrityAuditRule;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FaqBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Command\ExportPageCommand;
use LiveUX\PageBuilderBundle\Contract\PageStorageInterface;
use LiveUX\PageBuilderBundle\Controller\StudioController;
use LiveUX\PageBuilderBundle\DependencyInjection\Configuration;
use LiveUX\PageBuilderBundle\Exception\PageBuilderException;
use LiveUX\PageBuilderBundle\Exception\PageConflictException;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageDocument;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Model\PageSchedule;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Security\PageBuilderPermissions;
use LiveUX\PageBuilderBundle\Security\PageBuilderVoter;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Storage\InMemoryStorage;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class Pass87DeepHardeningTest extends TestCase
{
    public function testInternalKeysAreProtectedAcrossPageManagerExportCliStudioControllerAndEditorComponent(): void
    {
        $storage = new InMemoryStorage();
        $manager = new PageManager($storage, new EventDispatcher());

        $savedSection = $manager->saveSection(
            new BlockInstance('s1', 'core.cta', 1, true, ['title' => 'Hero CTA']),
            'Reusable CTA',
        );
        self::assertCount(1, $manager->listSections());

        // PageManager::copyPage categorically rejects internal keys
        foreach ([
            static fn () => $manager->copyPage(PageKey::sections(), new PageKey('home')),
            static fn () => $manager->copyPage(new PageKey('home'), PageKey::sections()),
        ] as $forbiddenCall) {
            try {
                $forbiddenCall();
                self::fail('Expected PageBuilderException when copying from/to an internal PageKey.');
            } catch (PageBuilderException) {
                self::assertCount(1, $manager->listSections());
            }
        }

        // ExportPageCommand rejects internal keys
        $exportTester = new CommandTester(new ExportPageCommand($storage));
        self::assertSame(Command::FAILURE, $exportTester->execute(['pageKey' => '__pb_sections']));
        self::assertStringContainsString('reserved internal', $exportTester->getDisplay());

        // StudioController blocks opening/creating __pb_* keys and cross-origin stateless POSTs
        $studio = new StudioController($storage, new HierarchyProviderRegistry(new ServiceLocator([]), []));
        try {
            $studio->edit('__pb_sections', new Request());
            self::fail('Expected NotFoundHttpException on StudioController::edit("__pb_sections").');
        } catch (NotFoundHttpException) {
            self::assertTrue(true);
        }

        $crossPost = Request::create(
            'https://admin.example.com/studio',
            'POST',
            ['code' => 'home'],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://evil.example'],
        );
        try {
            $studio->index($crossPost);
            self::fail('Expected AccessDeniedException on cross-origin stateless Studio POST.');
        } catch (AccessDeniedException) {
            self::assertTrue(true);
        }

        // PageEditorComponent::guardReRender canonicalizes tampered LiveProps and copyPage rejects __pb_*
        $registry = new BlockRegistry(
            new ServiceLocator(['core.cta' => static fn (): object => new CtaBlock()]),
            ['core.cta' => ['type' => 'core.cta', 'label' => 'CTA', 'group' => 'Conversion']],
        );
        $twig = new Environment(new ArrayLoader([]));
        $editor = new PageEditorComponent(
            $manager,
            $registry,
            new PageRenderer($registry, new DefaultTemplateResolver($twig), $twig),
            new PageAuditor([]),
        );
        $editor->page = '__pb_sections';
        $editor->locale = 'TR / bad"chars';
        $editor->guardReRender();
        self::assertSame('pb_sections', $editor->page);
        self::assertSame('tr_bad_chars', $editor->locale);

        $editor->copyPage('__pb_sections');
        self::assertNotNull($editor->errorMessage);

        $manager->deleteSection($savedSection->id);
        self::assertSame([], $manager->listSections());
    }

    public function testSaveSectionRetriesOptimisticLockConflictWithoutLosingSection(): void
    {
        $inner = new InMemoryStorage();
        $flakyOnce = new class($inner) implements PageStorageInterface {
            public int $conflicts = 0;

            public function __construct(private readonly InMemoryStorage $inner)
            {
            }

            public function load(PageKey $key): ?PageDocument
            {
                return $this->inner->load($key);
            }

            public function saveDraft(PageKey $key, array $draftBlocks, ?int $expectedVersion = null, ?string $updatedBy = null, ?array $draftMeta = null): PageDocument
            {
                if ($key->isInternal() && $this->conflicts === 0) {
                    ++$this->conflicts;
                    // Simulate another editor saving a section concurrently right before our write
                    $this->inner->saveDraft($key, [new BlockInstance('concurrent_1', 'core.cta')], 0, 'other');

                    throw new PageConflictException($key->toString(), $expectedVersion ?? 0, 1);
                }

                return $this->inner->saveDraft($key, $draftBlocks, $expectedVersion, $updatedBy, $draftMeta);
            }

            public function publish(PageKey $key, ?string $publishedBy = null, string $note = '', ?array $draftBlocks = null, ?int $expectedVersion = null, ?array $meta = null, bool $keepDraft = false): PageDocument
            {
                return $this->inner->publish($key, $publishedBy, $note, $draftBlocks, $expectedVersion, $meta, $keepDraft);
            }

            public function saveSchedule(PageKey $key, ?PageSchedule $schedule, ?int $expectedVersion = null, ?string $updatedBy = null, ?array $draftBlocks = null, ?array $draftMeta = null): PageDocument
            {
                return $this->inner->saveSchedule($key, $schedule, $expectedVersion, $updatedBy, $draftBlocks, $draftMeta);
            }

            public function delete(PageKey $key): void
            {
                $this->inner->delete($key);
            }

            public function listRevisions(PageKey $key, int $limit = 20): array
            {
                return $this->inner->listRevisions($key, $limit);
            }

            public function restoreRevision(PageKey $key, string $revisionId, ?string $restoredBy = null, ?int $expectedVersion = null): PageDocument
            {
                return $this->inner->restoreRevision($key, $revisionId, $restoredBy, $expectedVersion);
            }

            public function listPages(): array
            {
                return $this->inner->listPages();
            }

            public function findUsages(string $refType, string $refId, bool $prefixMatch = false): array
            {
                return $this->inner->findUsages($refType, $refId, $prefixMatch);
            }
        };

        $manager = new PageManager($flakyOnce, new EventDispatcher());
        $manager->saveSection(new BlockInstance('mine_2', 'core.cta'), 'My CTA', 'me');

        $sections = $manager->listSections();
        self::assertCount(2, $sections);
        self::assertSame('concurrent_1', $sections[0]->id);
        self::assertSame('mine_2', $sections[1]->id);
    }

    public function testFaqBlockTracksJsonLdPerPageKeyAndStripsControlBytes(): void
    {
        $faq = new FaqBlock();
        $block1 = new BlockInstance('faq1', 'core.faq', 1, true, [
            'emitSchema' => true,
            'items' => [
                ['question' => "Delivery\x07 time?", 'answer' => "2-3\x00\x1B days."],
            ],
        ]);
        $block2 = new BlockInstance('faq2', 'core.faq', 1, true, [
            'emitSchema' => true,
            'items' => [
                ['question' => 'Returns?', 'answer' => '14 days.'],
            ],
        ]);

        // Page A first FAQ emits JSON-LD; Page A second FAQ skips JSON-LD
        $resA1 = $faq->resolve(new BlockContext($block1, new PageKey('page_a')));
        $resA2 = $faq->resolve(new BlockContext($block2, new PageKey('page_a')));
        self::assertIsString($resA1['jsonLd']);
        self::assertSame('Delivery time?', $resA1['items'][0]['question']);
        self::assertSame('2-3 days.', $resA1['items'][0]['answer']);
        self::assertNull($resA2['jsonLd']);

        // Page B rendered in the SAME request still gets its own FAQPage JSON-LD!
        $resB1 = $faq->resolve(new BlockContext($block2, new PageKey('page_b')));
        self::assertIsString($resB1['jsonLd']);

        $faq->reset();
        $resA1AfterReset = $faq->resolve(new BlockContext($block1, new PageKey('page_a')));
        self::assertIsString($resA1AfterReset['jsonLd']);
    }

    public function testVideoBlockPercentEncodesRelativeSpacesAndVoterFailsClosedOnBlankRoles(): void
    {
        $video = new VideoBlock();
        $resolved = $video->resolve(new BlockContext(
            new BlockInstance('v1', 'core.video', 1, true, [
                'url' => 'uploads/media/kampanya 2026/tanitim,1.mp4',
            ]),
            new PageKey('home'),
        ));
        self::assertSame('file', $resolved['provider']);
        self::assertSame('/uploads/media/kampanya%202026/tanitim%2C1.mp4', $resolved['fileUrl']);

        // Unsafe metacharacter bare path is rejected by both VideoBlock and BlockIntegrityAuditRule
        $badBlock = new BlockInstance('v_bad', 'core.video', 1, true, [
            'url' => 'uploads/bad"quote.mp4',
        ]);
        $badResolved = $video->resolve(new BlockContext($badBlock, new PageKey('home')));
        self::assertNull($badResolved['provider']);

        $registry = new BlockRegistry(
            new ServiceLocator(['core.video' => static fn (): object => $video]),
            ['core.video' => ['type' => 'core.video', 'label' => 'Video', 'group' => 'Content']],
        );
        $rule = new BlockIntegrityAuditRule($registry, new LinkValidator());
        self::assertCount(1, $rule->audit(new PageKey('home'), [$badBlock]));

        // Voter fails closed if roles are empty/whitespace, and Configuration rejects blank roles
        $voter = new PageBuilderVoter('   ', '', true);
        $user = new InMemoryUser('u', 'p', ['']);
        $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [PageBuilderPermissions::VIEW]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $voter->vote($token, null, [PageBuilderPermissions::RAW_HTML]));

        $processor = new Processor();
        $this->expectException(InvalidConfigurationException::class);
        $processor->processConfiguration(new Configuration(), [['security' => ['editor_role' => '   ']]]);
    }
}
