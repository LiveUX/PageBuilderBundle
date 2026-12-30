<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Controller;

use LiveUX\PageBuilderBundle\Block\Core\FormBlock;
use LiveUX\PageBuilderBundle\Contract\BlockUpgraderInterface;
use LiveUX\PageBuilderBundle\Contract\SlotContainerInterface;
use LiveUX\PageBuilderBundle\Contract\VisibilityRuleInterface;
use LiveUX\PageBuilderBundle\Event\BlockInteractionEvent;
use LiveUX\PageBuilderBundle\Event\PageFormSubmittedEvent;
use LiveUX\PageBuilderBundle\Experiment\VariantAssigner;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Model\BlockInstance;
use LiveUX\PageBuilderBundle\Model\PageKey;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Registry\BlockRegistry;
use LiveUX\PageBuilderBundle\Security\LinkValidator;
use LiveUX\PageBuilderBundle\Service\PageManager;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Optional public storefront endpoints (mounted separately from the admin Studio routes):
 *  - POST /form/submit  (core.form submissions -> PageFormSubmittedEvent)
 *  - POST /track        (click/A-B beacon -> BlockInteractionEvent)
 */
final class PublicInteractionController
{
    private const int MAX_TRACK_BYTES = 2048;
    private const int MAX_FIELD_CHARS = 4000;

    /**
     * @param iterable<VisibilityRuleInterface> $visibilityRules
     */
    public function __construct(
        private readonly PageManager $pageManager,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly ?CsrfTokenManagerInterface $csrfTokenManager = null,
        private readonly ?PreviewContext $previewContext = null,
        private readonly bool $trackingEnabled = false,
        private readonly int $maxSlotDepth = 2,
        private readonly iterable $visibilityRules = [],
        private readonly ?LoggerInterface $logger = null,
        private readonly ?BlockRegistry $blockRegistry = null,
        private readonly LinkValidator $linkValidator = new LinkValidator(),
        private readonly ?object $formLimiter = null,
        private readonly ?object $trackLimiter = null,
    ) {
    }

    public function submitForm(Request $request): Response
    {
        if (!$this->isSameOriginRequest($request)) {
            return $this->formResponse($request, false, 'Cross-origin form submissions are not allowed.', [], 403);
        }
        if (!$this->consumeRateLimit($this->formLimiter, $request)) {
            return $this->formResponse($request, false, 'Too many requests. Please try again shortly.', [], 429);
        }

        $post = $request->request->all();
        $pageKeyRaw = is_scalar($post['_pb_page'] ?? null) ? (string) $post['_pb_page'] : '';
        $blockId = is_scalar($post['_pb_block'] ?? null) ? trim((string) $post['_pb_block']) : '';
        if ($pageKeyRaw === '' || $blockId === '') {
            return $this->formResponse($request, false, 'Invalid form submission.', [], 400);
        }

        $pageKey = PageKey::fromString($pageKeyRaw);
        if ($pageKey->isInternal()) {
            return $this->formResponse($request, false, 'Form block not found.', [], 404);
        }
        $block = $this->findFormBlock($pageKey, $blockId, $request);
        if ($block === null) {
            return $this->formResponse($request, false, 'Form block not found.', [], 404);
        }

        $formSchema = ($this->blockRegistry !== null && $this->blockRegistry->has('core.form'))
            ? $this->blockRegistry->get('core.form')->getSchema()
            : (new FormBlock())->getSchema();
        $formData = $formSchema->sanitizeData($block->data);

        $normalizedFields = FormBlock::normalizeFields($formData['fields'] ?? FormBlock::DEFAULT_FIELDS);
        if ($normalizedFields === []) {
            return $this->formResponse($request, false, 'Form block not found.', [], 404);
        }

        $rawSuccess = $formData['successMessage'] ?? null;
        $successStr = is_string($rawSuccess) ? trim($rawSuccess) : '';
        $successMsg = $successStr !== '' ? $successStr : 'Thank you! Your message has been received.';
        $hpRaw = $post['_pb_hp'] ?? '';
        if (!is_scalar($hpRaw) || trim((string) $hpRaw) !== '') {
            // Silently swallow bot honeypot fills without dispatching the event.
            return $this->formResponse($request, true, $successMsg);
        }

        if ($this->csrfTokenManager !== null) {
            $token = is_scalar($post['_pb_token'] ?? null) ? (string) $post['_pb_token'] : '';
            if (!$this->csrfTokenManager->isTokenValid(new CsrfToken(FormBlock::CSRF_PREFIX . $block->id, $token))) {
                return $this->formResponse($request, false, 'Security token expired. Please reload and try again.', [], 403);
            }
        }

        [$values, $errors] = $this->extractAndValidate($request, $normalizedFields);
        if ($errors !== []) {
            return $this->formResponse($request, false, 'Please fix the highlighted fields.', $errors, 422);
        }

        $rawFormName = $formData['formName'] ?? null;
        $formNameStr = is_string($rawFormName) ? $rawFormName : 'contact';
        $formName = FormBlock::sanitizeName($formNameStr, 'contact');
        $event = new PageFormSubmittedEvent($pageKey, $block->id, $formName, $values);
        $this->eventDispatcher->dispatch($event);

        if ($event->errors !== []) {
            return $this->formResponse($request, false, $event->responseMessage ?? 'Please review your submission.', $event->errors, 422);
        }

        if (!$event->handled && $event->responseMessage === null) {
            $this->logger?->warning('PageFormSubmittedEvent was dispatched with no active listener handling it.', [
                'page' => $pageKey->toString(),
                'block_id' => $block->id,
                'form_name' => $formName,
            ]);
        }

        return $this->formResponse($request, true, $event->responseMessage ?? $successMsg);
    }

    public function trackInteraction(Request $request): Response
    {
        if (!$this->trackingEnabled || !$this->isSameOriginRequest($request) || !$this->consumeRateLimit($this->trackLimiter, $request)) {
            return $this->noContentResponse();
        }

        $rawBody = $request->getContent();
        if ($rawBody === '' || strlen($rawBody) > self::MAX_TRACK_BYTES) {
            return $this->noContentResponse();
        }

        $payload = json_decode($rawBody, true, 8);
        if (!is_array($payload)) {
            return $this->noContentResponse();
        }

        $blockId = $this->cleanToken($payload['blockId'] ?? null, 64);
        $blockType = $this->cleanToken($payload['blockType'] ?? null, 80);
        if ($blockId === '' || $blockType === '') {
            return $this->noContentResponse();
        }

        $pageKeyStr = $this->cleanText($payload['pageKey'] ?? null, 200);
        if ($pageKeyStr !== '') {
            $parsedKey = PageKey::fromString($pageKeyStr);
            if ($parsedKey->isInternal() || str_contains(strtolower($pageKeyStr), '__pb_')) {
                return $this->noContentResponse();
            }
            $pageKeyStr = $parsedKey->toString();
        }

        $variant = is_string($payload['variant'] ?? null) ? $payload['variant'] : '';
        $safeHref = $this->linkValidator->sanitize($this->cleanText($payload['href'] ?? null, 300));
        $event = new BlockInteractionEvent(
            pageKey: $pageKeyStr,
            blockId: $blockId,
            blockType: $blockType,
            action: $this->cleanToken($payload['action'] ?? 'click', 32) ?: 'click',
            experiment: $this->cleanToken($payload['experiment'] ?? null, 64),
            variant: in_array($variant, ['a', 'b'], true) ? $variant : '',
            href: $safeHref,
            label: $this->cleanText($payload['label'] ?? null, 120),
        );
        $this->eventDispatcher->dispatch($event);

        return $this->noContentResponse();
    }

    /**
     * @param list<array{name: string, label: string, type: string, placeholder: string, options: list<string>, required: bool}> $fields
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private function extractAndValidate(Request $request, array $fields): array
    {
        $values = [];
        $errors = [];
        $post = $request->request->all();

        foreach ($fields as $field) {
            $name = $field['name'];
            if (str_starts_with($name, '_pb_')) {
                continue;
            }
            $raw = $post[$name] ?? '';
            $rawStr = is_scalar($raw) ? str_replace("\0", '', (string) $raw) : '';
            if ($field['type'] === 'textarea') {
                $rawStr = str_replace(["\r\n", "\r"], "\n", $rawStr);
                $rawStr = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $rawStr);
            } else {
                $rawStr = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $rawStr);
            }
            $val = mb_substr(trim($rawStr), 0, self::MAX_FIELD_CHARS);
            $values[$name] = $val;

            if ($field['required'] && $val === '') {
                $errors[$name] = sprintf('%s is required.', $field['label']);
                continue;
            }
            if ($val !== '' && $field['type'] === 'email' && filter_var($val, FILTER_VALIDATE_EMAIL) === false) {
                $errors[$name] = sprintf('Please enter a valid email address for %s.', $field['label']);
            }
            if ($val !== '' && $field['type'] === 'tel' && preg_match('/^[+]?[0-9][0-9().\s-]{1,30}$/', $val) !== 1) {
                $errors[$name] = sprintf('Please enter a valid phone number for %s.', $field['label']);
            }
            if ($val !== '' && $field['type'] === 'select' && !in_array($val, $field['options'], true)) {
                $errors[$name] = sprintf('Invalid choice selected for %s.', $field['label']);
            }
        }

        return [$values, $errors];
    }

    private function isSameOriginRequest(Request $request): bool
    {
        $secFetchSite = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site', '')));
        if ($secFetchSite !== '' && !in_array($secFetchSite, ['same-origin', 'none'], true)) {
            return false;
        }

        $expectedAuthority = strtolower($request->getSchemeAndHttpHost());
        $origin = trim((string) $request->headers->get('Origin', ''));
        if ($origin !== '') {
            if (strtolower($origin) === 'null') {
                return false;
            }

            return $this->extractAuthority($origin) === $expectedAuthority;
        }

        $referer = trim((string) $request->headers->get('Referer', ''));
        if ($referer === '' || (str_starts_with($referer, '/') && !str_starts_with($referer, '//'))) {
            return true;
        }

        return $this->extractAuthority($referer) === $expectedAuthority;
    }

    private function extractAuthority(string $url): ?string
    {
        $parts = parse_url($url);
        if (!is_array($parts) || !is_string($parts['scheme'] ?? null) || !is_string($parts['host'] ?? null)) {
            return null;
        }

        $originAuthority = strtolower($parts['scheme']) . '://' . strtolower($parts['host']);
        if (isset($parts['port'])) {
            $originAuthority .= ':' . $parts['port'];
        }

        return $originAuthority;
    }

    private function findFormBlock(PageKey $pageKey, string $blockId, Request $request): ?BlockInstance
    {
        $doc = $this->pageManager->load($pageKey);
        if ($doc === null) {
            return null;
        }

        $isPreview = $this->previewContext !== null && $this->previewContext->isPreview($pageKey);
        $blocks = $isPreview ? $doc->draftBlocks : ($doc->effectivePublishedBlocks() ?? []);

        return $this->searchBlocks($pageKey, $blocks, $blockId, $isPreview, $request);
    }

    /**
     * @param list<BlockInstance> $blocks
     */
    private function searchBlocks(PageKey $pageKey, array $blocks, string $blockId, bool $isPreview, Request $request, int $depth = 0): ?BlockInstance
    {
        foreach (array_values($blocks) as $pos => $block) {
            if (!$block->active) {
                continue;
            }
            $effectiveBlock = $this->upgradeBlock($block);
            if (!$this->isBlockSubmittable($pageKey, $effectiveBlock, $pos, $depth, $isPreview)) {
                continue;
            }
            if ($effectiveBlock->id === $blockId && $effectiveBlock->type === 'core.form') {
                return $effectiveBlock;
            }
            if ($depth < $this->maxSlotDepth) {
                $allowedSlots = $this->resolveActiveSlotNames($effectiveBlock, $request);
                foreach ($effectiveBlock->slots as $slotName => $children) {
                    if ($allowedSlots !== null && !in_array($slotName, $allowedSlots, true)) {
                        continue;
                    }
                    $found = $this->searchBlocks($pageKey, $children, $blockId, $isPreview, $request, $depth + 1);
                    if ($found !== null) {
                        return $found;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>|null
     */
    private function resolveActiveSlotNames(BlockInstance $block, Request $request): ?array
    {
        if ($block->type === 'core.ab_test') {
            $forced = in_array($block->data['forceVariant'] ?? null, ['a', 'b'], true)
                ? (string) $block->data['forceVariant']
                : null;
            if ($forced !== null) {
                return [$forced];
            }

            $rawExperimentKey = $block->data['experimentKey'] ?? null;
            $rawKey = (is_string($rawExperimentKey) || is_int($rawExperimentKey) || (is_float($rawExperimentKey) && is_finite($rawExperimentKey)))
                ? trim((string) $rawExperimentKey)
                : 'hero_test';
            $cookieName = VariantAssigner::COOKIE_PREFIX . VariantAssigner::sanitizeKey($rawKey !== '' ? $rawKey : 'exp_' . $block->id);
            $cookies = $request->cookies->all();
            $sticky = $cookies[$cookieName] ?? null;
            if ($sticky === 'a' || $sticky === 'b') {
                return [$sticky];
            }

            $rawSplit = $block->data['splitPercent'] ?? null;
            if (is_int($rawSplit)) {
                $split = $rawSplit;
            } elseif (is_numeric($rawSplit) && is_finite((float) $rawSplit)) {
                $f = (float) $rawSplit;
                $split = $f >= (float) PHP_INT_MAX ? 100 : ($f <= (float) PHP_INT_MIN ? 0 : (int) $f);
            } else {
                $split = 50;
            }
            if ($split <= 0) {
                return ['a'];
            }
            if ($split >= 100) {
                return ['b'];
            }

            return ['a', 'b'];
        }

        if ($this->blockRegistry !== null) {
            if (!$this->blockRegistry->has($block->type)) {
                return [];
            }
            $handler = $this->blockRegistry->get($block->type);
            if (!$handler instanceof SlotContainerInterface) {
                return [];
            }

            return array_keys($handler->getSlotDefinitions($block));
        }

        return null;
    }

    private function upgradeBlock(BlockInstance $block): BlockInstance
    {
        if ($this->blockRegistry === null || !$this->blockRegistry->has($block->type)) {
            return $block;
        }
        $handler = $this->blockRegistry->get($block->type);
        if (!$handler instanceof BlockUpgraderInterface) {
            return $block;
        }
        $meta = $this->blockRegistry->getMetadata($block->type);
        if ($meta === null || $block->schemaVersion >= $meta->schemaVersion) {
            return $block;
        }

        return $block->withUpgradedData($handler->upgrade($block->data, $block->schemaVersion), $meta->schemaVersion);
    }

    private function consumeRateLimit(?object $limiterFactory, Request $request): bool
    {
        if ($limiterFactory === null || !method_exists($limiterFactory, 'create')) {
            return true;
        }

        $ip = $request->getClientIp() ?? 'unknown';
        $limit = $limiterFactory->create($ip)->consume(1);

        return method_exists($limit, 'isAccepted') ? (bool) $limit->isAccepted() : true;
    }

    private function isBlockSubmittable(PageKey $pageKey, BlockInstance $block, int $position, int $depth, bool $isPreview): bool
    {
        if (($block->visibility['desktop'] ?? true) === false && ($block->visibility['mobile'] ?? true) === false) {
            return false;
        }

        $context = new BlockContext(
            block: $block,
            pageKey: $pageKey,
            isEditor: false,
            isPreview: $isPreview,
            position: $position,
            depth: $depth,
        );

        foreach ($this->visibilityRules as $rule) {
            if (!$rule->isVisible($context)) {
                return false;
            }
        }

        return true;
    }

    private function noContentResponse(): Response
    {
        return new Response('', Response::HTTP_NO_CONTENT, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @param array<string, string> $errors
     */
    private function formResponse(Request $request, bool $ok, string $message, array $errors = [], int $status = 200): Response
    {
        $accept = (string) $request->headers->get('Accept', '');
        if ($request->isXmlHttpRequest() || str_contains($accept, 'application/json')) {
            return new JsonResponse([
                'ok' => $ok,
                'message' => $message,
                'errors' => $errors,
            ], $status, [
                'Cache-Control' => 'no-store, private',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $referer = (string) $request->headers->get('Referer', '/');
        $target = $this->safeRedirectTarget($request, $referer);

        return new RedirectResponse($target, Response::HTTP_FOUND, [
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function safeRedirectTarget(Request $request, string $referer): string
    {
        $trimmed = trim($referer);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed) === 1 || str_contains($trimmed, '\\')) {
            return '/';
        }

        if (str_starts_with($trimmed, '/')) {
            return str_starts_with($trimmed, '//') ? '/' : $trimmed;
        }

        $parts = parse_url($trimmed);
        if (is_array($parts) && is_string($parts['host'] ?? null) && strcasecmp($parts['host'], $request->getHost()) === 0) {
            $path = is_string($parts['path'] ?? null) ? $parts['path'] : '/';
            if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
                return '/';
            }
            $query = is_string($parts['query'] ?? null) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

            return $path . $query;
        }

        return '/';
    }

    private function cleanToken(mixed $raw, int $max): string
    {
        if (!is_string($raw)) {
            return '';
        }

        return substr((string) preg_replace('/[^a-zA-Z0-9._:-]+/', '', trim($raw)), 0, $max);
    }

    private function cleanText(mixed $raw, int $max): string
    {
        if (!is_string($raw)) {
            return '';
        }

        return mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $raw)), 0, $max);
    }
}
