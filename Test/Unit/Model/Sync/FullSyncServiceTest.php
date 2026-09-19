<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Model\Sync;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\Queue\SyncPublisher;
use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\EventSender;
use Emporiqa\ChatAssistant\Model\Sync\FullSyncService;
use Emporiqa\ChatAssistant\Model\Sync\ItemIdProvider;
use Emporiqa\ChatAssistant\Model\Sync\RunStateStorage;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Emporiqa\ChatAssistant\Model\Sync\RunWatchdog;
use Emporiqa\ChatAssistant\Model\Sync\SendReport;
use Emporiqa\ChatAssistant\Model\Sync\SyncMessage;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\MessageQueue\Consumer\Config\ConsumerConfigItemInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConfigItemInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConnectionInterface;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class FullSyncServiceTest extends TestCase
{
    private FullSyncService $service;
    private Config&MockObject $config;
    private RunStateStorage&MockObject $runState;
    private RunTracker&MockObject $runTracker;
    private ItemIdProvider&MockObject $idProvider;
    private SyncPublisher&MockObject $publisher;
    private EventSender&MockObject $eventSender;
    private string $queueConnection = 'db';
    private ScopeConfigInterface&MockObject $scopeConfig;

    /** @var array<string, string> */
    private array $queueSettings = [];

    /** @var int[] */
    private array $ids = [];

    /** @var array<string, mixed>|null */
    private ?array $state = null;

    /** @var string[] Order of state changes and publishes, e.g. "state:running", "publish:finish" */
    private array $timeline = [];

    /** @var SyncMessage[] */
    private array $published = [];

    protected function setUp(): void
    {
        $this->config = $this->createMock(Config::class);
        $this->config->method('isEnabled')->willReturn(true);
        $this->config->method('isSyncProductsEnabled')->willReturn(true);
        $this->config->method('isSyncPagesEnabled')->willReturn(true);
        $this->config->method('getEnabledStoreViewIds')->willReturn([1, 2]);

        $this->runState = $this->createMock(RunStateStorage::class);
        $this->runState->method('load')->willReturnCallback(fn () => $this->state);
        $this->runState->method('save')->willReturnCallback(function (string $entity, array $state): void {
            $this->state = $state;
            $this->timeline[] = 'state:' . $state['status'];
        });
        $this->runState->method('update')->willReturnCallback(
            function (string $entity, string $session, array $changes): ?array {
                // Mirrors RunStateStorage: an ended run is never made active again.
                if (!RunStateStorage::isActive($this->state)
                    && in_array($changes['status'] ?? null, ['queueing', 'running'], true)
                ) {
                    return null;
                }
                $this->state = array_merge((array) $this->state, $changes);
                if (isset($changes['status'])) {
                    $this->timeline[] = 'state:' . $changes['status'];
                }
                return $this->state;
            }
        );

        $this->runTracker = $this->createMock(RunTracker::class);
        $this->idProvider = $this->createMock(ItemIdProvider::class);
        $this->eventSender = $this->createMock(EventSender::class);

        $this->publisher = $this->createMock(SyncPublisher::class);
        $this->publisher->method('publish')->willReturnCallback(function (SyncMessage $message): void {
            $this->published[] = $message;
            $this->timeline[] = 'publish:' . $message->getKind();
        });
        $this->publisher->method('publishFullSyncBatch')->willReturnCallback(function (array $messages): void {
            foreach ($messages as $message) {
                $this->published[] = $message;
            }
            $this->timeline[] = 'publish:' . count($messages) . ' chunks';
        });

        $connection = $this->createMock(PublisherConnectionInterface::class);
        $connection->method('getName')->willReturnCallback(fn () => $this->queueConnection);
        $publisherItem = $this->createMock(PublisherConfigItemInterface::class);
        $publisherItem->method('getConnection')->willReturn($connection);
        $publisherConfig = $this->createMock(PublisherConfig::class);
        $publisherConfig->method('getPublisher')->willReturn($publisherItem);

        $consumerItem = $this->createMock(ConsumerConfigItemInterface::class);
        $consumerItem->method('getConnection')->willReturn('db');
        $consumerConfig = $this->createMock(ConsumerConfig::class);
        $consumerConfig->method('getConsumer')->willReturn($consumerItem);

        $cache = $this->createMock(CacheInterface::class);
        $cache->method('load')->willReturn('1');

        $clock = $this->createMock(Clock::class);
        $clock->method('now')->willReturn(1_000_000);

        $this->scopeConfig = $this->createMock(ScopeConfigInterface::class);
        $this->scopeConfig->method('getValue')->willReturnCallback(fn (string $path) => $this->queueSettings[$path] ?? null);

        $this->idProvider->method('hasAny')->willReturnCallback(fn () => !empty($this->ids));
        $this->idProvider->method('getAllIds')->willReturnCallback(function () {
            $this->timeline[] = 'list-ids';
            return $this->ids;
        });

        $this->service = new FullSyncService(
            $this->config,
            $this->runState,
            $this->runTracker,
            $this->createMock(RunWatchdog::class),
            $this->idProvider,
            $this->publisher,
            $this->eventSender,
            $publisherConfig,
            $consumerConfig,
            $cache,
            $clock,
            $this->scopeConfig,
        );
    }

    public function testStartQueuesChunksThenTheFinishMessage(): void
    {
        $this->ids = range(1, 120);
        $this->eventSender->expects($this->once())
            ->method('send')
            ->with($this->callback(fn (array $events) => $events[0]['type'] === 'sync.start'))
            ->willReturn($this->report(SendReport::DELIVERED));
        $this->runTracker->method('getProgress')->willReturn(['done' => 0, 'failed' => 0, 'pending' => 3]);

        $status = $this->service->start('products');

        $chunks = array_values(array_filter(
            $this->published,
            fn (SyncMessage $m) => $m->getKind() === SyncMessage::KIND_CHUNK
        ));
        $this->assertCount(3, $chunks);
        $this->assertSame(range(1, 50), $chunks[0]->getIds());
        $this->assertSame(range(101, 120), $chunks[2]->getIds());
        $this->assertSame([1, 2, 3], array_map(fn (SyncMessage $m) => $m->getNumber(), $chunks));

        $finish = end($this->published);
        $this->assertSame(SyncMessage::KIND_FINISH, $finish->getKind());
        $this->assertSame(3, $finish->getNumber());
        $this->assertSame($this->state['nonce'], $finish->getFlag());

        // IDs are listed only once live changes are tagged with the session,
        // and the finish handler ignores a run that isn't marked running yet.
        $this->assertSame(
            ['state:queueing', 'list-ids', 'publish:3 chunks', 'state:running', 'publish:finish'],
            $this->timeline
        );
        $this->assertSame('running', $status['status']);
        $this->assertSame(120, $status['items']);
        $this->assertSame(3, $status['chunks']);
    }

    public function testStartRefusesWhenTheQueueIsNotMysql(): void
    {
        $this->queueConnection = 'amqp';
        $this->eventSender->expects($this->never())->method('send');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('"db" connection');

        $this->service->start('products');
    }

    public function testStartRefusesWhileARunIsActive(): void
    {
        $this->state = ['session' => 'products-old', 'status' => RunStateStorage::STATUS_RUNNING];
        $this->eventSender->expects($this->never())->method('send');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('already running');

        $this->service->start('products');
    }

    public function testStartRefusesWhenThereIsNothingToSync(): void
    {
        $this->eventSender->expects($this->never())->method('send');

        $this->expectException(LocalizedException::class);

        $this->service->start('products');
    }

    public function testNothingIsQueuedWhenEmporiqaRejectsTheSession(): void
    {
        $this->ids = [1, 2];
        $this->eventSender->method('send')->willReturn($this->report(SendReport::FATAL, 'HTTP 409: Sync session already active'));

        try {
            $this->service->start('products');
            $this->fail('Expected the start to be refused');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('HTTP 409', $e->getMessage());
        }

        $this->assertSame([], $this->published);
        $this->assertNull($this->state);
    }

    public function testARejectedStartEventIsNotTreatedAsAccepted(): void
    {
        $this->ids = [1, 2];
        $report = $this->report(SendReport::DELIVERED);
        $report->reject('sync.start', 'Validation failed');
        $this->eventSender->method('send')->willReturn($report);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Validation failed');

        $this->service->start('products');
    }

    public function testCancelDuringQueueingIsNotUndone(): void
    {
        $this->ids = [1, 2];
        $this->eventSender->method('send')->willReturn($this->report(SendReport::DELIVERED));
        $this->publisher = $this->createMock(SyncPublisher::class);
        $this->publisher->method('publishFullSyncBatch')->willReturnCallback(function (): void {
            // Someone cancels while the chunks are being queued.
            $this->state['status'] = RunStateStorage::STATUS_CANCELLED;
        });
        $this->publisher->expects($this->never())->method('publish');
        $this->rebuildServiceWithPublisher();

        $status = $this->service->start('products');

        $this->assertSame(RunStateStorage::STATUS_CANCELLED, $status['status']);
    }

    public function testStartRefusesWhenQueueCleanupWouldDropWaitingChunks(): void
    {
        $this->ids = [1, 2];
        $this->queueSettings['system/mysqlmq/new_messages_lifetime'] = '60';
        $this->eventSender->expects($this->never())->method('send');

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('New Messages Lifetime');

        $this->service->start('products');
    }

    public function testStartRefusesWhenMagentoWouldRetryChunksTooEarly(): void
    {
        $this->ids = [1, 2];
        $this->queueSettings['system/mysqlmq/retry_inprogress_after'] = '10';

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('Retry Messages In Progress After');

        $this->service->start('products');
    }

    public function testQueueingFailureMarksTheRunFailed(): void
    {
        $this->ids = [1, 2];
        $this->eventSender->method('send')->willReturn($this->report(SendReport::DELIVERED));
        $this->publisher = $this->createMock(SyncPublisher::class);
        $this->publisher->method('publishFullSyncBatch')->willThrowException(new \RuntimeException('DB down'));
        $this->rebuildServiceWithPublisher();

        try {
            $this->service->start('products');
            $this->fail('Expected the start to fail');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('DB down', $e->getMessage());
        }

        $this->assertSame(RunStateStorage::STATUS_FAILED, $this->state['status']);
    }

    public function testCancelStopsTheRun(): void
    {
        $this->state = [
            'session' => 'products-abc',
            'status' => RunStateStorage::STATUS_RUNNING,
            'chunks' => 0,
            'started_at' => 1,
        ];

        $status = $this->service->cancel('products');

        $this->assertSame(RunStateStorage::STATUS_CANCELLED, $status['status']);
    }

    public function testCancelWithoutARunningSyncFails(): void
    {
        $this->expectException(LocalizedException::class);

        $this->service->cancel('products');
    }

    public function testStatusOfARunningSyncIsLive(): void
    {
        $this->state = [
            'session' => 'products-abc',
            'status' => RunStateStorage::STATUS_RUNNING,
            'items' => 1000,
            'chunks' => 20,
            'started_at' => 1,
        ];
        $this->runTracker->method('getProgress')->with('products', 'products-abc', 20)
            ->willReturn(['done' => 10, 'failed' => 1, 'pending' => 9]);

        $status = $this->service->getStatus('products');

        $this->assertSame(10, $status['done']);
        $this->assertSame(1, $status['failed']);
        $this->assertSame(55, $status['progress']);
    }

    public function testCancelledRunKeepsTheProgressItHadWhenCancelled(): void
    {
        $this->state = [
            'session' => 'products-abc',
            'status' => RunStateStorage::STATUS_RUNNING,
            'items' => 100,
            'chunks' => 2,
            'started_at' => 1,
        ];
        $this->runTracker->method('getProgress')->willReturnOnConsecutiveCalls(
            ['done' => 1, 'failed' => 0, 'pending' => 1],
            // Later the left-behind chunk is acknowledged unprocessed and reads as done.
            ['done' => 2, 'failed' => 0, 'pending' => 0],
        );

        $this->service->cancel('products');
        $status = $this->service->getStatus('products');

        $this->assertSame(RunStateStorage::STATUS_CANCELLED, $status['status']);
        $this->assertSame(1, $status['done']);
        $this->assertSame(50, $status['progress']);
    }

    public function testStatusOfANeverRunEntityIsIdle(): void
    {
        $this->assertSame('idle', $this->service->getStatus('pages')['status']);
    }

    private function rebuildServiceWithPublisher(): void
    {
        $reflection = new \ReflectionProperty(FullSyncService::class, 'publisher');
        $reflection->setAccessible(true);
        $reflection->setValue($this->service, $this->publisher);
    }

    private function report(string $outcome, ?string $error = null): SendReport
    {
        $report = new SendReport();
        $report->setOutcome($outcome, $error);

        return $report;
    }
}
