<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Console\Command;

use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;

class SyncPagesCommand extends AbstractSyncCommand
{
    protected function getEntity(): string
    {
        return SyncMessage::ENTITY_PAGES;
    }

    protected function getCommandName(): string
    {
        return 'emporiqa:sync:pages';
    }

    protected function getItemLabel(): string
    {
        return 'CMS pages';
    }
}
