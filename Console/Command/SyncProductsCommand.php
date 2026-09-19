<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Console\Command;

use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;

class SyncProductsCommand extends AbstractSyncCommand
{
    protected function getEntity(): string
    {
        return SyncMessage::ENTITY_PRODUCTS;
    }

    protected function getCommandName(): string
    {
        return 'emporiqa:sync:products';
    }

    protected function getItemLabel(): string
    {
        return 'products';
    }
}
