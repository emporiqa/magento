<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Test\Unit\Console\Command;

use Emporiqa\ChatAssistant\Console\Command\TestConnectionCommand;
use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Catalog\Model\Product;
use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\State;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command must build from the five arguments the 1.3.x constructor had:
 * bin/magento builds every command at start, so the interceptor generated
 * for 1.3.x has to work until the first setup:upgrade after an upgrade
 * cleans it. With ConnectService injected, a dry run stores the rules status.
 */
class TestConnectionCommandTest extends TestCase
{
    public function testBuildsWithTheFiveArgumentsOf13x(): void
    {
        $command = new TestConnectionCommand(...$this->baseArguments());

        $this->assertSame('emporiqa:test-connection', $command->getName());
        $this->assertSame(Command::SUCCESS, (new CommandTester($command))->execute([]));
    }

    public function testADryRunStoresTheRulesStatus(): void
    {
        $connect = $this->createMock(ConnectService::class);
        $connect->expects($this->once())->method('storeRulesStatus')
            ->with($this->callback(fn (array $dryRun) => $dryRun['rules_available'] === true));

        $command = new TestConnectionCommand(...[...$this->baseArguments(), $connect]);

        $this->assertSame(Command::SUCCESS, (new CommandTester($command))->execute([]));
    }

    /**
     * @return array<int, object>
     */
    private function baseArguments(): array
    {
        $config = $this->createMock(Config::class);
        $config->method('isEnabled')->willReturn(true);
        $config->method('getStoreId')->willReturn('store-1');

        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn(7);
        $collection = $this->createMock(Collection::class);
        $collection->method('addAttributeToSelect')->willReturnSelf();
        $collection->method('addAttributeToFilter')->willReturnSelf();
        $collection->method('setPageSize')->willReturnSelf();
        $collection->method('setCurPage')->willReturnSelf();
        $collection->method('getFirstItem')->willReturn($product);
        $collections = $this->createMock(CollectionFactory::class);
        $collections->method('create')->willReturn($collection);

        $formatter = $this->createMock(ProductFormatter::class);
        $formatter->method('format')->willReturn([['type' => 'product.updated', 'data' => []]]);

        $client = $this->createMock(WebhookClient::class);
        $client->method('dryRun')->willReturn([
            'success' => true,
            'url' => 'https://emporiqa.test/webhooks/sync/store-1/dry-run/',
            'dry_run' => ['status' => 'ok', 'rules_available' => true, 'events' => []],
        ]);

        return [$config, $client, $formatter, $collections, $this->createMock(State::class)];
    }
}
