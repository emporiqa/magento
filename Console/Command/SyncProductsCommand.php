<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Console\Command;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\ProductFormatter;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\ProgressBar;

class SyncProductsCommand extends Command
{
    public function __construct(
        private Config $config,
        private WebhookClient $webhookClient,
        private ProductFormatter $productFormatter,
        private CollectionFactory $productCollectionFactory,
        private State $state,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('emporiqa:sync:products')
            ->setDescription('Sync all products to Emporiqa')
            ->addOption('batch-size', 'b', InputOption::VALUE_REQUIRED, 'Number of events per batch', null)
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not actually send webhooks');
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

        if (!$this->config->isSyncProductsEnabled()) {
            $output->writeln('<comment>Product sync is disabled in configuration.</comment>');
            return Command::SUCCESS;
        }

        $batchSize = (int) ($input->getOption('batch-size') ?? $this->config->getBatchSize());
        $dryRun = $input->getOption('dry-run');

        if (empty($this->config->getEnabledStoreViewIds())) {
            $output->writeln('<error>No store views are enabled in Emporiqa configuration.</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>Syncing products to Emporiqa...</info>');
        if ($dryRun) {
            $output->writeln('<comment>Dry run mode - no webhooks will be sent</comment>');
        }

        $sizeCollection = $this->productCollectionFactory->create();
        $sizeCollection->addAttributeToFilter('status', Status::STATUS_ENABLED);
        $sizeCollection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
        $totalCount = $sizeCollection->getSize();
        $output->writeln(sprintf('<info>Found %d products to sync</info>', $totalCount));

        if ($totalCount === 0) {
            $output->writeln('<comment>No products found.</comment>');
            return Command::SUCCESS;
        }

        // Single sync session (no per-store-view loop — formatter handles all translations)
        $sessionId = null;
        if (!$dryRun) {
            $sessionId = $this->webhookClient->startSyncSession('products');
            if ($sessionId) {
                $output->writeln(sprintf('Started sync session: %s', $sessionId));
            } else {
                $reason = $this->webhookClient->getLastError();
                $output->writeln(sprintf(
                    '<comment>Failed to start sync session%s — continuing without session</comment>',
                    $reason ? ': ' . $reason : ''
                ));
            }
        }

        $lastWebhookError = null;

        $pageSize = 200;
        $totalPages = (int) ceil($totalCount / $pageSize);
        $progressBar = new ProgressBar($output, $totalCount);
        $progressBar->start();

        $eventsBatch = [];
        $successCount = 0;
        $errorCount = 0;

        for ($page = 1; $page <= $totalPages; $page++) {
            $collection = $this->productCollectionFactory->create();
            $collection->addAttributeToSelect(['entity_id', 'type_id', 'sku', 'status', 'visibility']);
            $collection->addAttributeToFilter('status', Status::STATUS_ENABLED);
            $collection->addAttributeToFilter('visibility', ['neq' => Visibility::VISIBILITY_NOT_VISIBLE]);
            $collection->setPageSize($pageSize);
            $collection->setCurPage($page);

            foreach ($collection as $product) {
                try {
                    $events = $this->productFormatter->format($product);
                } catch (\Throwable $e) {
                    $errorCount++;
                    if ($output->isVerbose()) {
                        $output->writeln(sprintf(
                            '<error>  Product #%s (SKU: %s): %s</error>',
                            $product->getId(),
                            $product->getSku(),
                            $e->getMessage()
                        ));
                    }
                    $progressBar->advance();
                    continue;
                }

                if ($sessionId) {
                    foreach ($events as &$event) {
                        $event['data']['sync_session_id'] = $sessionId;
                    }
                    unset($event);
                }

                array_push($eventsBatch, ...$events);

                if (count($eventsBatch) >= $batchSize) {
                    if (!$dryRun) {
                        if ($this->webhookClient->sendBatchEvents($eventsBatch)) {
                            $successCount += count($eventsBatch);
                        } else {
                            $errorCount += count($eventsBatch);
                            $lastWebhookError = $this->webhookClient->getLastError() ?? $lastWebhookError;
                            $output->writeln('');
                            $output->writeln(sprintf(
                                '<error>Batch failed (%d events): %s</error>',
                                count($eventsBatch),
                                $lastWebhookError ?? 'unknown error'
                            ));
                        }
                    } else {
                        $successCount += count($eventsBatch);
                    }
                    $eventsBatch = [];
                }

                $progressBar->advance();
            }

            $collection->clear();
        }

        if (!empty($eventsBatch)) {
            if (!$dryRun) {
                if ($this->webhookClient->sendBatchEvents($eventsBatch)) {
                    $successCount += count($eventsBatch);
                } else {
                    $errorCount += count($eventsBatch);
                    $lastWebhookError = $this->webhookClient->getLastError() ?? $lastWebhookError;
                    $output->writeln('');
                    $output->writeln(sprintf(
                        '<error>Final batch failed (%d events): %s</error>',
                        count($eventsBatch),
                        $lastWebhookError ?? 'unknown error'
                    ));
                }
            } else {
                $successCount += count($eventsBatch);
            }
        }

        $progressBar->finish();
        $output->writeln('');
        $output->writeln(sprintf('%d events sent, %d errors', $successCount, $errorCount));
        if ($lastWebhookError !== null) {
            $output->writeln(sprintf('<comment>Last webhook error: %s</comment>', $lastWebhookError));
        }

        if ($sessionId && !$dryRun) {
            // sync.complete marks items unseen in this session as deleted on
            // the Emporiqa side — never send it when batches failed, or the
            // products from the failed batches would be wiped from the
            // remote index.
            if ($errorCount > 0) {
                $output->writeln(
                    '<comment>Sync session was not finalized because errors occurred: '
                    . 'items missing from this sync were NOT removed from Emporiqa. '
                    . 'Re-run the sync after resolving the errors.</comment>'
                );
            } elseif ($successCount === 0) {
                $output->writeln('<comment>Sync session was not finalized because no events were sent.</comment>');
            } elseif ($this->webhookClient->completeSyncSession($sessionId, 'products')) {
                $output->writeln(sprintf('Completed sync session: %s', $sessionId));
            } else {
                $reason = $this->webhookClient->getLastError();
                $output->writeln(sprintf(
                    '<comment>Failed to complete sync session%s</comment>',
                    $reason ? ': ' . $reason : ''
                ));
            }
        }

        $output->writeln('');
        if ($errorCount === 0) {
            $output->writeln('<info>Product sync completed successfully!</info>');
            $output->writeln('<info>Products will be processed and available in Emporiqa within a few minutes — check progress at https://emporiqa.com/platform/products/</info>');
            return Command::SUCCESS;
        }

        $output->writeln('<comment>Product sync completed with some errors.</comment>');
        return Command::FAILURE;
    }
}
