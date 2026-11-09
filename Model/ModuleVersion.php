<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Model;

/**
 * The module version, sent as X-Emporiqa-Plugin-Version and at connect.
 * Bump together with composer.json.
 */
class ModuleVersion
{
    public const VERSION = '1.4.4';

    public const HEADER_VALUE = 'magento/' . self::VERSION;
}
