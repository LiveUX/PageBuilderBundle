<?php

declare(strict_types=1);

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use LiveUX\PageBuilderBundle\Auditor\PageAuditor;
use LiveUX\PageBuilderBundle\Auditor\Rule\BlockIntegrityAuditRule;
use LiveUX\PageBuilderBundle\Auditor\Rule\MediaAndCtaAuditRule;
use LiveUX\PageBuilderBundle\Auditor\Rule\ScheduleAndVisibilityAuditRule;
use LiveUX\PageBuilderBundle\Block\Core\AbTestBlock;
use LiveUX\PageBuilderBundle\Block\Core\AnnouncementBlock;
use LiveUX\PageBuilderBundle\Block\Core\ColumnsBlock;
use LiveUX\PageBuilderBundle\Block\Core\CountdownBlock;
use LiveUX\PageBuilderBundle\Block\Core\CtaBlock;
use LiveUX\PageBuilderBundle\Block\Core\FaqBlock;
use LiveUX\PageBuilderBundle\Block\Core\FeatureGridBlock;
use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Block\Core\HeroSliderBlock;
use LiveUX\PageBuilderBundle\Block\Core\ImageBannerBlock;
use LiveUX\PageBuilderBundle\Block\Core\LogoCloudBlock;
use LiveUX\PageBuilderBundle\Block\Core\RawHtmlBlock;
use LiveUX\PageBuilderBundle\Block\Core\RichTextBlock;
use LiveUX\PageBuilderBundle\Block\Core\SpacerBlock;
use LiveUX\PageBuilderBundle\Block\Core\TestimonialsBlock;
use LiveUX\PageBuilderBundle\Block\Core\VideoBlock;
use LiveUX\PageBuilderBundle\Command\AuditPagesCommand;
use LiveUX\PageBuilderBundle\Command\ClearCacheCommand;
use LiveUX\PageBuilderBundle\Command\DoctorCommand;
use LiveUX\PageBuilderBundle\Command\ExportPageCommand;
use LiveUX\PageBuilderBundle\Command\ImportPageCommand;
use LiveUX\PageBuilderBundle\Command\ListBlocksCommand;
use LiveUX\PageBuilderBundle\Command\PublishScheduledCommand;
use LiveUX\PageBuilderBundle\Contract\ImageUrlResolverInterface;
use LiveUX\PageBuilderBundle\Contract\MediaPickerInterface;
use LiveUX\PageBuilderBundle\Contract\PreviewUrlResolverInterface;
use LiveUX\PageBuilderBundle\Contract\TemplateResolverInterface;
use LiveUX\PageBuilderBundle\Controller\PublicInteractionController;
use LiveUX\PageBuilderBundle\Controller\StudioController;
use LiveUX\PageBuilderBundle\DataCollector\PageBuilderDataCollector;
use LiveUX\PageBuilderBundle\Diff\BlockTreeDiffer;
use LiveUX\PageBuilderBundle\Experiment\AbCookieResponseListener;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Preview\PatternPreviewUrlResolver;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Preview\PreviewResponseListener;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Registry\EntityPickerRegistry;
use LiveUX\PageBuilderBundle\Registry\HierarchyProviderRegistry;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use LiveUX\PageBuilderBundle\Renderer\BasicMediaPicker;
use LiveUX\PageBuilderBundle\Renderer\DefaultTemplateResolver;
use LiveUX\PageBuilderBundle\Renderer\PageRenderer;
use LiveUX\PageBuilderBundle\Renderer\PassThroughImageResolver;
use LiveUX\PageBuilderBundle\Renderer\ScheduleVisibilityRule;
use LiveUX\PageBuilderBundle\Schedule\LocalDateTimeParser;
use LiveUX\PageBuilderBundle\Security\ContentSanitizer;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Security\PageBuilderVoter;
use LiveUX\PageBuilderBundle\Service\PageManager;
use LiveUX\PageBuilderBundle\Service\PageBuilderCacheInvalidator;
use LiveUX\PageBuilderBundle\Service\PreviewTokenService;
use LiveUX\PageBuilderBundle\Service\UiTranslator;
use LiveUX\PageBuilderBundle\Storage\ReferenceExtractor;
use LiveUX\PageBuilderBundle\Twig\Components\EntityPickerComponent;
use LiveUX\PageBuilderBundle\Twig\Components\HierarchySorterComponent;
use LiveUX\PageBuilderBundle\Twig\Components\PageEditorComponent;
use LiveUX\PageBuilderBundle\Twig\PageBuilderExtension;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
            ->autowire()
            ->autoconfigure();

    $services->set(BlockRegistry::class);
    $services->set(HierarchyProviderRegistry::class);

    $services->set(LinkValidator::class);
    $services->set(LocalDateTimeParser::class)
        ->arg('$timezone', param('liveux_page_builder.timezone'));
    $services->set(ContentSanitizer::class)
        ->arg('$htmlSanitizer', service('html_sanitizer')->nullOnInvalid());

    $services->set(PageBuilderVoter::class)
        ->arg('$editorRole', param('liveux_page_builder.security.editor_role'))
        ->arg('$rawHtmlRole', param('liveux_page_builder.security.raw_html_role'))
        ->arg('$allowRawHtml', param('liveux_page_builder.security.allow_raw_html'))
        ->arg('$roleHierarchy', service('security.role_hierarchy')->nullOnInvalid());

    $services->set(ReferenceExtractor::class);
    $services->set(PageManager::class);
    $services->set(UiTranslator::class)
        ->arg('$translator', service('translator')->nullOnInvalid());
    $services->set(BlockTreeDiffer::class);
    $services->set(PreviewTokenService::class)
        ->arg('$secret', param('kernel.secret'));
    $services->set(PatternPreviewUrlResolver::class)
        ->arg('$patterns', param('liveux_page_builder.preview.url_patterns'));
    $services->alias(PreviewUrlResolverInterface::class, PatternPreviewUrlResolver::class);
    $services->set(PreviewContext::class)
        ->arg('$requestStack', service('request_stack')->nullOnInvalid())
        ->arg('$tokens', service(PreviewTokenService::class)->nullOnInvalid());
    $services->set(PreviewResponseListener::class);
    $services->set(VariantAssigner::class)
        ->arg('$requestStack', service('request_stack')->nullOnInvalid());
    $services->set(AbCookieResponseListener::class);

    if (class_exists(\Symfony\Component\Console\Command\Command::class)) {
        $services->set(DoctorCommand::class);
        $services->set(ListBlocksCommand::class);
        $services->set(AuditPagesCommand::class);
        $services->set(ExportPageCommand::class);
        $services->set(ImportPageCommand::class)
            ->arg('$allowRawHtml', param('liveux_page_builder.security.allow_raw_html'))
            ->arg('$maxSlotDepth', param('liveux_page_builder.max_slot_depth'));
        $services->set(PublishScheduledCommand::class);
        $services->set(ClearCacheCommand::class);
    }

    $services->set(PageBuilderDataCollector::class)
        ->tag('data_collector', [
            'id' => 'liveux_page_builder',
            'template' => '@LiveUXPageBuilder/profiler/page_builder.html.twig',
        ])
        ->tag('liveux.profiler_panel', [
            'id' => 'liveux_page_builder',
            'label' => 'PageBuilder',
            'template' => '@LiveUXPageBuilder/profiler/page_builder.html.twig',
            'priority' => 30,
        ]);

    $services->set(DefaultTemplateResolver::class)
        ->arg('$uiPreset', param('liveux_page_builder.ui_preset'));
    $services->alias(TemplateResolverInterface::class, DefaultTemplateResolver::class);

    $services->set(PassThroughImageResolver::class);
    $services->alias(ImageUrlResolverInterface::class, PassThroughImageResolver::class);

    $services->set(BasicMediaPicker::class);
    $services->alias(MediaPickerInterface::class, BasicMediaPicker::class);

    $services->set(ScheduleVisibilityRule::class)
        ->tag('liveux_page_builder.visibility_rule');
    $services->set(AudienceVisibilityRule::class)
        ->arg('$authChecker', service('security.authorization_checker')->nullOnInvalid())
        ->arg('$requestStack', service('request_stack')->nullOnInvalid())
        ->tag('liveux_page_builder.visibility_rule');

    $services->set(PageRenderer::class)
        ->arg('$visibilityRules', tagged_iterator('liveux_page_builder.visibility_rule'))
        ->arg('$logger', service('logger')->nullOnInvalid())
        ->arg('$maxSlotDepth', param('liveux_page_builder.max_slot_depth'))
        ->arg('$cache', service('cache.app')->nullOnInvalid())
        ->arg('$ui', service(UiTranslator::class)->nullOnInvalid());

    $services->set(ScheduleAndVisibilityAuditRule::class)
        ->tag('liveux_page_builder.audit_rule', ['priority' => 50]);
    $services->set(BlockIntegrityAuditRule::class)
        ->tag('liveux_page_builder.audit_rule', ['priority' => 40]);
    $services->set(MediaAndCtaAuditRule::class)
        ->tag('liveux_page_builder.audit_rule', ['priority' => 30]);

    $services->set(PageAuditor::class)
        ->arg('$rules', tagged_iterator('liveux_page_builder.audit_rule'));

    $services->set(AnnouncementBlock::class);
    $services->set(HeroSliderBlock::class);
    $services->set(CtaBlock::class);
    $services->set(RichTextBlock::class);
    $services->set(ColumnsBlock::class);
    $services->set(FaqBlock::class);
    $services->set(VideoBlock::class);
    $services->set(CountdownBlock::class);
    $services->set(FeatureGridBlock::class);
    $services->set(ImageBannerBlock::class);
    $services->set(TestimonialsBlock::class);
    $services->set(LogoCloudBlock::class);
    $services->set(SpacerBlock::class);
    $services->set(FormBlock::class)
        ->arg('$urlGenerator', service('router')->nullOnInvalid())
        ->arg('$csrfTokenManager', service('security.csrf.token_manager')->nullOnInvalid());
    $services->set(AbTestBlock::class);
    $services->set(RawHtmlBlock::class)
        ->arg('$allowRawHtml', param('liveux_page_builder.security.allow_raw_html'));

    $services->set(PublicInteractionController::class)
        ->tag('controller.service_arguments')
        ->arg('$csrfTokenManager', service('security.csrf.token_manager')->nullOnInvalid())
        ->arg('$previewContext', service(PreviewContext::class))
        ->arg('$trackingEnabled', param('liveux_page_builder.tracking.enabled'))
        ->arg('$maxSlotDepth', param('liveux_page_builder.max_slot_depth'))
        ->arg('$visibilityRules', tagged_iterator('liveux_page_builder.visibility_rule'))
        ->arg('$logger', service('logger')->nullOnInvalid());

    $services->set(PageBuilderExtension::class)
        ->arg('$ui', service(UiTranslator::class))
        ->arg('$preview', service(PreviewContext::class))
        ->arg('$requestStack', service('request_stack')->nullOnInvalid())
        ->arg('$urlGenerator', service('router')->nullOnInvalid())
        ->arg('$trackingEnabled', param('liveux_page_builder.tracking.enabled'))
        ->arg('$trackingEndpoint', param('liveux_page_builder.tracking.endpoint'));
    $services->set(StudioController::class)
        ->tag('controller.service_arguments')
        ->arg('$authChecker', service('security.authorization_checker')->nullOnInvalid())
        ->arg('$csrfTokenManager', service('security.csrf.token_manager')->nullOnInvalid());
    $services->set(HierarchySorterComponent::class)
        ->arg('$authChecker', service('security.authorization_checker')->nullOnInvalid())
        ->arg('$imageUrlResolver', service(ImageUrlResolverInterface::class)->nullOnInvalid());
    $services->set(PageEditorComponent::class)
        ->arg('$authChecker', service('security.authorization_checker')->nullOnInvalid())
        ->arg('$tokenStorage', service('security.token_storage')->nullOnInvalid())
        ->arg('$mediaPicker', service(MediaPickerInterface::class)->nullOnInvalid())
        ->arg('$allowRawHtml', param('liveux_page_builder.security.allow_raw_html'))
        ->arg('$maxSlotDepth', param('liveux_page_builder.max_slot_depth'))
        ->arg('$entityPickers', service(EntityPickerRegistry::class))
        ->arg('$ui', service(UiTranslator::class))
        ->arg('$previewTokens', service(PreviewTokenService::class))
        ->arg('$previewUrlResolver', service(PreviewUrlResolverInterface::class)->nullOnInvalid())
        ->arg('$differ', service(BlockTreeDiffer::class))
        ->arg('$dateTimeParser', service(LocalDateTimeParser::class))
        ->arg('$previewTtlSeconds', param('liveux_page_builder.preview.ttl_seconds'));

    $services->set(EntityPickerRegistry::class)
        ->arg('$providers', tagged_iterator('liveux_page_builder.entity_picker'));
    $services->set(EntityPickerComponent::class)
        ->arg('$authChecker', service('security.authorization_checker')->nullOnInvalid());

    $services->set(PageBuilderCacheInvalidator::class);
};
