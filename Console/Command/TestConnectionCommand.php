<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Console\Command;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ConnectService;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\StorefrontCheck;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory as ProductCollectionFactory;
use Magento\ConfigurableProduct\Model\Product\Type\Configurable;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

class TestConnectionCommand extends Command
{
    /**
     * $connectService is optional because bin/magento builds every command at
     * start: after an upgrade from 1.3.x the interceptor generated for the
     * old five-argument constructor is still there, and a required sixth
     * argument made the first `setup:upgrade` fail before it could clean it.
     * $storefrontCheck (1.4.1) is optional for the same reason.
     */
    public function __construct(
        private Config $config,
        private WebhookClient $webhookClient,
        private ProductFormatter $productFormatter,
        private ProductCollectionFactory $productCollectionFactory,
        private State $state,
        private ?ConnectService $connectService = null,
        private ?StorefrontCheck $storefrontCheck = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('emporiqa:test-connection')
            ->setDescription('Test the webhook connection to Emporiqa using a real product dry run');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(\Magento\Framework\App\Area::AREA_ADMINHTML);
        } catch (\Magento\Framework\Exception\LocalizedException $e) {
            // Area code already set
        }

        if (!$this->config->isEnabled()) {
            $output->writeln('<error>Emporiqa is not enabled. Enable it in Stores > Configuration > Emporiqa.</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>Testing connection to Emporiqa (dry run)...</info>');
        $output->writeln(sprintf('Store ID: %s', $this->config->getStoreId()));

        $product = $this->findTestProduct();
        if ($product === null) {
            $output->writeln('<comment>' . __(
                // phpcs:ignore Generic.Files.LineLength.TooLong -- one literal, so the phrase collector finds it
                'There is no enabled, visible product yet, so only the connection was tested. Add a product, then run Test Connection again to check the product data.'
            ) . '</comment>');
            $events = WebhookClient::connectionProbeEvents();
        } else {
            $output->writeln(sprintf(
                'Using product: %s (SKU: %s, type: %s, ID: %d)',
                $product->getName(),
                $product->getSku(),
                $product->getTypeId(),
                $product->getId()
            ));

            $events = $this->productFormatter->format($product);
            if (empty($events)) {
                $output->writeln('<error>Product formatter returned no events.</error>');
                return Command::FAILURE;
            }
        }

        $output->writeln(sprintf('Sending %d event(s) to dry run endpoint...', count($events)));

        $result = $this->webhookClient->dryRun($events);
        $output->writeln(sprintf('URL: %s', $result['url']));

        if (!$result['success']) {
            $error = $result['error'] ?? ('Status ' . ($result['status_code'] ?? 'unknown'));
            $output->writeln(sprintf('<error>Dry run failed: %s</error>', $error));
            if (isset($result['dry_run'])) {
                $output->writeln(json_encode($result['dry_run'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            }
            return Command::FAILURE;
        }

        $dryRun = $result['dry_run'] ?? [];
        if (is_array($dryRun) && $this->connectService !== null) {
            $this->connectService->storeRulesStatus($dryRun);
        }
        $clockWarning = WebhookClient::clockWarning($result['clock_skew'] ?? null);
        if ($clockWarning !== null) {
            $output->writeln('<comment>' . $clockWarning . '</comment>');
        }
        $output->writeln('');
        $output->writeln(sprintf('<info>Dry run successful!</info> Status: %s', $dryRun['status'] ?? 'ok'));
        $output->writeln(sprintf('Signature: %s', $dryRun['signature'] ?? 'n/a'));
        $output->writeln(sprintf('Events validated: %d', $dryRun['events_validated'] ?? 0));

        $hasWarnings = false;
        foreach ($dryRun['events'] ?? [] as $event) {
            $output->writeln('');
            $output->writeln(sprintf(
                '  [%s] %s (SKU: %s) — %s',
                $event['type'] ?? '?',
                $event['identification_number'] ?? '?',
                $event['sku'] ?? '?',
                ($event['valid'] ?? false) ? '<info>valid</info>' : '<error>invalid</error>'
            ));

            if (!empty($event['languages_detected'])) {
                $output->writeln(sprintf('  Languages: %s', implode(', ', $event['languages_detected'])));
            }
            if (!empty($event['channels_detected'])) {
                $output->writeln(sprintf('  Channels:  %s', implode(', ', array_map(fn($c) => $c === '' ? '(default)' : $c, $event['channels_detected']))));
            }

            if (!empty($event['fields'])) {
                $fieldStatus = [];
                foreach ($event['fields'] as $field => $ok) {
                    $fieldStatus[] = $ok ? "<info>$field</info>" : "<error>$field</error>";
                }
                $output->writeln('  Fields:    ' . implode(', ', $fieldStatus));
            }

            if (!empty($event['warnings'])) {
                $hasWarnings = true;
                foreach ($event['warnings'] as $warning) {
                    $output->writeln(sprintf('  <comment>Warning: %s</comment>', $warning));
                }
            }
        }

        if ($this->storefrontCheck !== null) {
            foreach ($this->storefrontCheck->warnings($this->storefrontCheck->run()) as $warning) {
                $output->writeln('');
                $output->writeln('<comment>Warning: ' . $warning . '</comment>');
            }
        }

        return $hasWarnings ? Command::SUCCESS : Command::SUCCESS;
    }

    private function findTestProduct(): ?\Magento\Catalog\Model\Product
    {
        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('*');
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $collection->addAttributeToFilter('type_id', ['eq' => Configurable::TYPE_CODE]);
        $collection->setPageSize(1)->setCurPage(1);

        /** @var \Magento\Catalog\Model\Product $product */
        $product = $collection->getFirstItem();
        if ($product->getId()) {
            return $product;
        }

        $collection = $this->productCollectionFactory->create();
        $collection->addAttributeToSelect('*');
        $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $collection->setPageSize(1)->setCurPage(1);

        /** @var \Magento\Catalog\Model\Product $product */
        $product = $collection->getFirstItem();
        return $product->getId() ? $product : null;
    }
}
