<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Event;

use LiveUX\PageBuilderBundle\Model\PageKey;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched whenever a storefront visitor submits a `core.form` block.
 *
 * Host applications subscribe to this event to send emails, persist leads, forward to a CRM,
 * or run custom validation without coupling the bundle to any application entity.
 */
final class PageFormSubmittedEvent extends Event
{
    public bool $handled = false;

    public ?string $responseMessage = null;

    /** @var array<string, string> */
    public array $errors = [];

    /**
     * @param array<string, string> $data Validated field values keyed by field name
     */
    public function __construct(
        public readonly PageKey $pageKey,
        public readonly string $blockId,
        public readonly string $formName,
        public readonly array $data,
    ) {
    }

    public function addError(string $field, string $message): void
    {
        $this->errors[$field] = $message;
    }

    public function markHandled(?string $message = null): void
    {
        $this->handled = true;
        if ($message !== null && trim($message) !== '') {
            $this->responseMessage = trim($message);
        }
    }
}
