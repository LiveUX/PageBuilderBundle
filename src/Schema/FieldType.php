<?php

declare(strict_types=1);

namespace LiveUX\PageBuilderBundle\Schema;

enum FieldType: string
{
    case TEXT = 'text';
    case TEXTAREA = 'textarea';
    case RICH_TEXT = 'rich_text';
    case MEDIA = 'media';
    case LINK = 'link';
    case SELECT = 'select';
    case TOGGLE = 'toggle';
    case NUMBER = 'number';
    case COLOR_TOKEN = 'color_token';
    case DATETIME = 'datetime';
    case REPEATER = 'repeater';
    case ENTITY_PICKER = 'entity_picker';
    case CODE = 'code';
}
