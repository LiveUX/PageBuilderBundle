<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Block\Core;

use LiveUX\PageBuilderBundle\Attribute\AsPageBlock;
use LiveUX\PageBuilderBundle\Block\AbstractPageBlock;
use LiveUX\PageBuilderBundle\Model\BlockContext;
use LiveUX\PageBuilderBundle\Preview\PreviewContext;
use LiveUX\PageBuilderBundle\Renderer\AudienceVisibilityRule;
use LiveUX\PageBuilderBundle\Schema\BlockSchema;
use LiveUX\PageBuilderBundle\Schema\FieldDefinition;
use LiveUX\PageBuilderBundle\Schema\FieldType;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

/**
 * Domain-agnostic configurable form block (contact, lead capture, newsletter, quote request).
 * Submissions validate against the block's saved field schema, verify CSRF + honeypot,
 * and dispatch PageFormSubmittedEvent for the host app to persist or email.
 */
#[AsPageBlock(
    type: 'core.form',
    label: 'Contact / Custom Form',
    group: 'Interactive',
    description: 'Configurable form block (dispatches PageFormSubmittedEvent; CSRF & honeypot protected).',
    icon: 'mail',
    priority: 68,
    allowInSlots: true,
)]
final class FormBlock extends AbstractPageBlock
{
    public const string CSRF_PREFIX = 'liveux_pb_form_';

    /** @var list<array{name: string, label: string, type: string, placeholder: string, options: string, required: bool}> */
    public const array DEFAULT_FIELDS = [
        ['name' => 'name', 'label' => 'Full Name', 'type' => 'text', 'placeholder' => 'Jane Doe', 'options' => '', 'required' => true],
        ['name' => 'email', 'label' => 'Email Address', 'type' => 'email', 'placeholder' => 'jane@example.com', 'options' => '', 'required' => true],
        ['name' => 'message', 'label' => 'Message', 'type' => 'textarea', 'placeholder' => 'How can we help?', 'options' => '', 'required' => true],
    ];

    /** @var list<string> */
    private const array ALLOWED_TYPES = ['text', 'email', 'tel', 'textarea', 'select'];

    public function __construct(
        private readonly ?UrlGeneratorInterface $urlGenerator = null,
        private readonly ?CsrfTokenManagerInterface $csrfTokenManager = null,
        private readonly ?RequestStack $requestStack = null,
    ) {
    }

    public function getSchema(): BlockSchema
    {
        return BlockSchema::create()
            ->addText('formName', 'Form Identifier', 'contact')
            ->addText('title', 'Heading', 'Get in Touch')
            ->addTextarea('subtitle', 'Subtitle', 'Send us a message and our team will reply shortly.')
            ->addText('submitLabel', 'Submit Button Label', 'Send Message')
            ->addText('successMessage', 'Success Message', 'Thank you! Your message has been received.')
            ->addRepeater('fields', 'Form Fields', [
                new FieldDefinition('name', FieldType::TEXT, 'Field Key (e.g. email)', 'message'),
                new FieldDefinition('label', FieldType::TEXT, 'Label', 'Field'),
                new FieldDefinition('type', FieldType::SELECT, 'Input Type', 'text', false, 'content', '', [
                    'choices' => [
                        'Text' => 'text',
                        'Email' => 'email',
                        'Phone' => 'tel',
                        'Textarea' => 'textarea',
                        'Select (Dropdown)' => 'select',
                    ],
                ]),
                new FieldDefinition('placeholder', FieldType::TEXT, 'Placeholder', ''),
                new FieldDefinition('options', FieldType::TEXT, 'Select Choices (comma-separated)', ''),
                new FieldDefinition('required', FieldType::TOGGLE, 'Required', false),
            ], self::DEFAULT_FIELDS);
    }

    public function resolve(BlockContext $context): array
    {
        $data = parent::resolve($context);
        $fields = self::normalizeFields($data['fields'] ?? []);

        return [
            'formName' => self::sanitizeName((string) ($data['formName'] ?? 'contact'), 'contact'),
            'title' => trim((string) ($data['title'] ?? '')),
            'subtitle' => trim((string) ($data['subtitle'] ?? '')),
            'submitLabel' => trim((string) ($data['submitLabel'] ?? '')) ?: 'Send Message',
            'successMessage' => trim((string) ($data['successMessage'] ?? '')) ?: 'Thank you! Your message has been received.',
            'fields' => $fields,
            'pageKey' => $context->pageKey->toString(),
            'actionUrl' => $this->resolveActionUrl($context),
            'csrfToken' => $this->resolveCsrfToken($context),
        ];
    }

    public function shouldRender(BlockContext $context, array $resolvedData): bool
    {
        return $context->isEditor || ($resolvedData['fields'] ?? []) !== [];
    }

    /**
     * @return list<array{name: string, label: string, type: string, placeholder: string, options: list<string>, required: bool}>
     */
    public static function normalizeFields(mixed $rawFields): array
    {
        if (!is_array($rawFields)) {
            return [];
        }

        $out = [];
        $usedNames = [];
        foreach ($rawFields as $item) {
            if (!is_array($item) || count($out) >= 20) {
                continue;
            }
            $rawName = strtolower(trim(self::textScalar($item['name'] ?? null)));
            if (str_starts_with($rawName, '_pb_')) {
                continue;
            }
            $name = self::sanitizeName($rawName, '');
            if ($name === '' || str_starts_with($name, '_pb_') || isset($usedNames[$name])) {
                continue;
            }
            $usedNames[$name] = true;

            $type = self::textScalar($item['type'] ?? null);
            if (!in_array($type, self::ALLOWED_TYPES, true)) {
                $type = 'text';
            }

            $rawOptions = self::textScalar($item['options'] ?? null);
            $options = array_values(array_filter(
                array_map('trim', explode(',', $rawOptions)),
                static fn (string $v): bool => $v !== '',
            ));

            $label = trim(self::textScalar($item['label'] ?? null));
            $placeholder = trim(self::textScalar($item['placeholder'] ?? null));
            $req = $item['required'] ?? false;
            $out[] = [
                'name' => $name,
                'label' => $label !== '' ? $label : ucfirst(str_replace('_', ' ', $name)),
                'type' => $type,
                'placeholder' => $placeholder,
                'options' => $options,
                'required' => in_array($req, [true, 1, '1', 'true'], true),
            ];
        }

        return $out;
    }

    private static function textScalar(mixed $value): string
    {
        if (is_string($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return (string) $value;
        }

        return '';
    }

    public static function sanitizeName(string $raw, string $fallback): string
    {
        $clean = trim((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower(trim($raw))), '_');
        $clean = substr($clean, 0, 48);

        return $clean !== '' ? $clean : $fallback;
    }

    private function resolveActionUrl(BlockContext $context): string
    {
        if ($this->urlGenerator === null) {
            return '';
        }

        $params = [];
        if ($this->requestStack !== null) {
            $current = $this->requestStack->getCurrentRequest();
            $main = $this->requestStack->getMainRequest();
            $currentQuery = $current !== null ? $current->query->all() : [];
            $mainQuery = $main !== null ? $main->query->all() : [];
            if ($context->isPreview) {
                $token = $currentQuery[PreviewContext::QUERY_PARAM] ?? null;
                if (!is_string($token) || $token === '') {
                    $token = $mainQuery[PreviewContext::QUERY_PARAM] ?? null;
                }
                if (is_string($token) && $token !== '') {
                    $params[PreviewContext::QUERY_PARAM] = $token;
                }
            }
            foreach ($this->collectUtmParams($context, $currentQuery, $mainQuery) as $utmParam => $utmVal) {
                $params[$utmParam] = $utmVal;
            }
        }

        try {
            return $this->urlGenerator->generate('liveux_page_builder_form_submit', $params);
        } catch (RoutingException) {
            return '';
        }
    }

    /**
     * @param array<string, mixed> $currentQuery
     * @param array<string, mixed> $mainQuery
     *
     * @return array<string, string>
     */
    private function collectUtmParams(BlockContext $context, array $currentQuery, array $mainQuery): array
    {
        $utmRules = [];
        $ancestorUtms = $context->requestContext['_pb_ancestor_utms'] ?? null;
        if (is_array($ancestorUtms)) {
            foreach ($ancestorUtms as $ancestorUtm) {
                if (is_string($ancestorUtm) && trim($ancestorUtm) !== '') {
                    $utmRules[] = trim($ancestorUtm);
                }
            }
        }
        $selfUtm = is_string($context->block->visibility['utm'] ?? null) ? trim($context->block->visibility['utm']) : '';
        if ($selfUtm !== '') {
            $utmRules[] = $selfUtm;
        }

        $forwarded = [];
        foreach ($utmRules as $utm) {
            $utmParam = str_contains($utm, '=') ? trim(explode('=', $utm, 2)[0]) : 'utm_campaign';
            if (preg_match('/^[a-zA-Z0-9_.-]{1,48}$/', $utmParam) !== 1) {
                continue;
            }
            $utmVal = $currentQuery[$utmParam] ?? null;
            if (!is_string($utmVal) || $utmVal === '') {
                $utmVal = $mainQuery[$utmParam] ?? null;
            }
            if (is_string($utmVal) && $utmVal !== '') {
                $forwarded[$utmParam] = $utmVal;
            }
        }

        return $forwarded;
    }

    private function resolveCsrfToken(BlockContext $context): string
    {
        if ($context->isEditor || $this->csrfTokenManager === null) {
            return '';
        }

        $this->requestStack?->getCurrentRequest()?->attributes->set(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR, true);
        $this->requestStack?->getMainRequest()?->attributes->set(AudienceVisibilityRule::PRIVATE_RESPONSE_ATTR, true);

        return $this->csrfTokenManager->getToken(self::CSRF_PREFIX . $context->block->id)->getValue();
    }
}
