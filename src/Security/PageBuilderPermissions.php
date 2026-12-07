<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Security;

final class PageBuilderPermissions
{
    public const string VIEW = 'PB_VIEW';
    public const string EDIT_DRAFT = 'PB_EDIT_DRAFT';
    public const string PUBLISH = 'PB_PUBLISH';
    public const string ROLLBACK = 'PB_ROLLBACK';
    public const string IMPORT_EXPORT = 'PB_IMPORT_EXPORT';
    public const string RAW_HTML = 'PB_RAW_HTML';
    public const string HIERARCHY_EDIT = 'PB_HIERARCHY_EDIT';

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::VIEW,
            self::EDIT_DRAFT,
            self::PUBLISH,
            self::ROLLBACK,
            self::IMPORT_EXPORT,
            self::RAW_HTML,
            self::HIERARCHY_EDIT,
        ];
    }
}
