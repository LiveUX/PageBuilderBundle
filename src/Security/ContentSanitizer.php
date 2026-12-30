<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

final class ContentSanitizer
{
    private const int MAX_DOM_DEPTH = 32;
    private const int MAX_DOM_NODES = 5000;
    private const int MAX_HTML_BYTES = 262144;

    /** @var list<string> */
    private const array ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u',
        'ul', 'ol', 'li', 'a', 'h2', 'h3', 'h4',
        'blockquote', 'span', 'code',
    ];

    /** @var list<string> */
    private const array DROP_WITH_CONTENT_TAGS = [
        'script', 'style', 'iframe', 'object', 'embed',
        'svg', 'math', 'form', 'input', 'button', 'textarea',
        'select', 'template', 'noscript', 'xmp', 'noembed',
        'noframes', 'plaintext', 'title',
    ];

    public function __construct(
        private readonly ?HtmlSanitizerInterface $htmlSanitizer = null,
        private readonly LinkValidator $linkValidator = new LinkValidator(),
    ) {
    }

    public function sanitizePlainText(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $clean = str_replace("\0", '', $value);
        if (function_exists('mb_scrub')) {
            $clean = mb_scrub($clean, 'UTF-8');
        }

        return trim(strip_tags($clean));
    }

    public function sanitizeRichHtml(?string $value): string
    {
        if ($value === null) {
            return '';
        }

        $clean = str_replace("\0", '', $value);
        if (function_exists('mb_scrub')) {
            $clean = mb_scrub($clean, 'UTF-8');
        }
        $trimmed = trim($clean);
        if ($trimmed === '') {
            return '';
        }
        if (strlen($trimmed) > self::MAX_HTML_BYTES) {
            $trimmed = mb_strcut($trimmed, 0, self::MAX_HTML_BYTES, 'UTF-8');
        }

        $preSanitized = $this->htmlSanitizer !== null ? $this->htmlSanitizer->sanitize($trimmed) : $trimmed;

        return $this->sanitizeWithDomAllowlist($preSanitized);
    }

    private function sanitizeWithDomAllowlist(string $html): string
    {
        if (!class_exists(DOMDocument::class)) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>';
        $dom->loadHTML($wrapped, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        $root = $dom->getElementsByTagName('body')->item(0);
        if (!$root instanceof DOMElement) {
            return '';
        }

        $visitedNodes = 0;
        $this->cleanChildren($root, 0, $visitedNodes);

        while ($root->attributes !== null && $root->attributes->length > 0) {
            $attrNode = $root->attributes->item(0);
            if ($attrNode === null) {
                break;
            }
            $root->removeAttribute($attrNode->nodeName);
        }

        $serialized = $dom->saveHTML($root);
        if (!is_string($serialized)) {
            return '';
        }
        $inner = preg_replace('~^<body\b[^>]*>|</body>\s*$~i', '', $serialized) ?? '';

        return trim($inner);
    }

    private function cleanChildren(DOMNode $parent, int $depth, int &$visitedNodes): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if (
                $visitedNodes >= self::MAX_DOM_NODES
                || ($child->nodeType !== XML_TEXT_NODE && !$child instanceof DOMElement)
                || $depth >= self::MAX_DOM_DEPTH
            ) {
                $parent->removeChild($child);
                continue;
            }

            ++$visitedNodes;
            if (!$child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);
            if (in_array($tag, self::DROP_WITH_CONTENT_TAGS, true)) {
                $parent->removeChild($child);
                continue;
            }

            $this->cleanChildren($child, $depth + 1, $visitedNodes);

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                $this->unwrapNode($child);
                continue;
            }

            $this->cleanAttributes($child, $tag);
        }
    }

    private function cleanAttributes(DOMElement $element, string $tag): void
    {
        if (!$element->hasAttributes()) {
            return;
        }

        $attrNames = [];
        foreach ($element->attributes as $attr) {
            $attrNames[] = $attr->name;
        }

        $safeHref = null;
        $safeTitle = null;
        $openBlank = false;

        foreach ($attrNames as $name) {
            $lower = strtolower($name);
            $val = $element->getAttribute($name);
            $element->removeAttribute($name);

            if ($tag === 'a' && $lower === 'href') {
                $sanitized = $this->linkValidator->sanitize($val);
                if ($sanitized !== '') {
                    $safeHref = $sanitized;
                }
            } elseif ($tag === 'a' && $lower === 'target' && strtolower(trim($val)) === '_blank') {
                $openBlank = true;
            } elseif ($lower === 'title') {
                $cleanTitle = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $val) ?? '');
                if ($cleanTitle !== '') {
                    $safeTitle = $cleanTitle;
                }
            }
        }

        if ($safeHref !== null) {
            $element->setAttribute('href', $safeHref);
        }
        if ($safeTitle !== null) {
            $element->setAttribute('title', $safeTitle);
        }
        if ($openBlank) {
            $element->setAttribute('target', '_blank');
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    private function unwrapNode(DOMElement $element): void
    {
        $parent = $element->parentNode;
        $doc = $element->ownerDocument;
        if ($parent === null || $doc === null) {
            return;
        }

        if ($element->firstChild === null) {
            $parent->removeChild($element);

            return;
        }

        $fragment = $doc->createDocumentFragment();
        while ($element->firstChild !== null) {
            $fragment->appendChild($element->firstChild);
        }
        $parent->replaceChild($fragment, $element);
    }
}
