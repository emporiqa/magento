<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Console\Command;

use Emporiqa\ChatAssistant\Console\Command\SyncPagesCommand;
use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\EventBuilder;
use Emporiqa\ChatAssistant\Model\Sync\FullSyncService;
use Emporiqa\ChatAssistant\Model\Sync\ItemIdProvider;
use Emporiqa\ChatAssistant\Model\Sync\QueueDrainer;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class SyncPagesCommandTest extends TestCase
{
    private FullSyncService&MockObject $fullSyncService;
    private QueueDrainer&MockObject $queueDrainer;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $this->fullSyncService = $this->createMock(FullSyncService::class);
        $this->queueDrainer = $this->createMock(QueueDrainer::class);

        $command = new SyncPagesCommand(
            $this->fullSyncService,
            $this->queueDrainer,
            $this->createMock(ItemIdProvider::class),
            $this->createMock(EventBuilder::class),
            $this->createMock(State::class),
            $this->createMock(Clock::class),
        );
        $this->tester = new CommandTester($command);
    }

    public function testAsyncQueuesAndExits(): void
    {
        $this->fullSyncService->expects($this->once())->method('start')->with('pages')
            ->willReturn($this->statusRow('running'));
        $this->queueDrainer->expects($this->never())->method('processOne');

        $exitCode = $this->tester->execute(['--async' => true]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Queued 30 CMS pages in 2 chunks', $this->tester->getDisplay());
    }

    public function testFollowsTheSyncUntilItCompletes(): void
    {
        $this->fullSyncService->method('start')->willReturn($this->statusRow('running'));
        $this->fullSyncService->method('getStatus')->willReturnOnConsecutiveCalls(
            $this->statusRow('running', 1),
            $this->statusRow('completed', 2),
        );
        $this->queueDrainer->expects($this->exactly(2))
            ->method('processOne')
            ->willReturn(['processed' => true, 'retry_after' => null, 'error' => null]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('sync completed', $this->tester->getDisplay());
    }

    public function testReportsAFailedSync(): void
    {
        $this->fullSyncService->method('start')->willReturn($this->statusRow('running'));
        $failed = $this->statusRow('failed', 1);
        $failed['error'] = '1 of 2 chunks failed, so the sync was not finalized.';
        $this->fullSyncService->method('getStatus')->willReturn($failed);
        $this->queueDrainer->method('processOne')
            ->willReturn(['processed' => true, 'retry_after' => null, 'error' => null]);

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('not finalized', $this->tester->getDisplay());
    }

    public function testStartRefusalIsShown(): void
    {
        $this->fullSyncService->method('start')->willThrowException(
            new LocalizedException(__('A page sync is already running.'))
        );

        $exitCode = $this->tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('already running', $this->tester->getDisplay());
    }

    public function testStatusOption(): void
    {
        $this->fullSyncService->expects($this->never())->method('start');
        $this->fullSyncService->method('getStatus')->willReturn($this->statusRow('running', 1));

        $this->tester->execute(['--status' => true]);

        $this->assertStringContainsString('1 done, 0 failed, 1 pending of 2', $this->tester->getDisplay());
    }

    public function testCancelOption(): void
    {
        $this->fullSyncService->expects($this->once())->method('cancel')->with('pages')
            ->willReturn($this->statusRow('cancelled'));

        $this->assertSame(Command::SUCCESS, $this->tester->execute(['--cancel' => true]));
    }

    /**
     * @return array<string, mixed>
     */
    private function statusRow(string $status, int $done = 0): array
    {
        return [
            'entity' => 'pages',
            'status' => $status,
            'session' => 'pages-abc',
            'items' => 30,
            'chunks' => 2,
            'done' => $done,
            'failed' => 0,
            'pending' => 2 - $done,
            'progress' => $done * 50,
            'started_at' => 1,
            'finished_at' => null,
            'error' => null,
        ];
    }
}
