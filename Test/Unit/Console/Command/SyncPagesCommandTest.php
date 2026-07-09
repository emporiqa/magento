<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Console\Command;

use Emporiqa\ChatAssistant\Console\Command\SyncPagesCommand;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Cms\Model\Page;
use Magento\Cms\Model\ResourceModel\Page\Collection;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Framework\App\State;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Locks in the CLI half of the sync.complete data-loss guard: a session
 * with failed batches must never be finalized, because sync.complete
 * deletes every item Emporiqa didn't see during the session.
 */
class SyncPagesCommandTest extends TestCase
{
    private SyncPagesCommand $command;
    private WebhookClient&MockObject $webhookClient;

    protected function setUp(): void
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('isSyncPagesEnabled')->willReturn(true);
        $config->method('getBatchSize')->willReturn(50);
        $config->method('getEnabledStoreViewIds')->willReturn([1]);

        $this->webhookClient = $this->createMock(WebhookClient::class);

        $pageFormatter = $this->createMock(PageFormatter::class);
        $pageFormatter->method('format')->willReturn([
            ['type' => 'page.updated', 'data' => ['identification_number' => 'page-1']],
        ]);

        $collection = $this->createMock(Collection::class);
        $collection->method('getSize')->willReturn(1);
        $collection->method('getIterator')->willReturn(
            new \ArrayIterator([$this->createMock(Page::class)])
        );

        $collectionFactory = $this->createMock(CollectionFactory::class);
        $collectionFactory->method('create')->willReturn($collection);

        $this->command = new SyncPagesCommand(
            $config,
            $this->webhookClient,
            $pageFormatter,
            $collectionFactory,
            $this->createMock(State::class),
        );
    }

    public function testCompleteIsSkippedWhenBatchFailed(): void
    {
        $this->webhookClient->method('startSyncSession')->willReturn('pages-abc123');
        $this->webhookClient->method('sendBatchEvents')->willReturn(false);
        $this->webhookClient->expects($this->never())->method('completeSyncSession');

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('was not finalized', $tester->getDisplay());
        $this->assertStringContainsString('NOT removed from Emporiqa', $tester->getDisplay());
    }

    public function testCompleteIsSentWhenAllBatchesSucceeded(): void
    {
        $this->webhookClient->method('startSyncSession')->willReturn('pages-abc123');
        $this->webhookClient->method('sendBatchEvents')->willReturn(true);
        $this->webhookClient->expects($this->once())->method('completeSyncSession')
            ->with('pages-abc123', 'pages')
            ->willReturn(true);

        $tester = new CommandTester($this->command);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Completed sync session', $tester->getDisplay());
    }
}
