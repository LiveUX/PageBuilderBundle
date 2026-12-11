<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Parses editor-entered dates (datetime-local / date inputs carry no timezone) in the editors' timezone.
 *
 * Without this, a server running PHP in UTC would shift every "start at 00:00" schedule entered by
 * editors in e.g. Europe/Istanbul by 3 hours. Configure via `liveux_page_builder.timezone`;
 * defaults to PHP's date_default_timezone_get(). Explicit offsets in the value (…Z, +03:00) still win.
 */
final class LocalDateTimeParser
{
    private readonly DateTimeZone $timezone;

    public function __construct(?string $timezone = null)
    {
        $name = $timezone !== null && trim($timezone) !== '' ? trim($timezone) : date_default_timezone_get();
        try {
            $this->timezone = new DateTimeZone($name);
        } catch (Throwable) {
            $this->timezone = new DateTimeZone(date_default_timezone_get());
        }
    }

    public function getTimezone(): DateTimeZone
    {
        return $this->timezone;
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', $this->timezone);
    }

    private const string ISO_DATE_PATTERN = '/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/i';

    /**
     * Returns null for empty input, false for malformed/impossible dates or relative phrases,
     * or the parsed moment. A date-only end value (Y-m-d) can be expanded to 23:59:59 so
     * "ends on Friday" includes Friday.
     */
    public function parse(mixed $raw, bool $endOfDayIfDateOnly = false): DateTimeImmutable|false|null
    {
        if (!is_string($raw) || trim($raw) === '') {
            return null;
        }

        $trimmed = trim($raw);
        if (preg_match(self::ISO_DATE_PATTERN, $trimmed) !== 1) {
            return false;
        }

        try {
            $dt = new DateTimeImmutable($trimmed, $this->timezone);
        } catch (Throwable) {
            return false;
        }

        $errors = DateTimeImmutable::getLastErrors();
        if (is_array($errors) && (($errors['warning_count'] ?? 0) > 0 || ($errors['error_count'] ?? 0) > 0)) {
            return false;
        }

        if ($endOfDayIfDateOnly && preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            return $dt->setTime(23, 59, 59);
        }

        return $dt;
    }
}
