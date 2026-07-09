<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Console\Command;

use Emporiqa\ChatAssistant\Model\Config;
use Emporiqa\ChatAssistant\Model\PageFormatter;
use Emporiqa\ChatAssistant\Model\WebhookClient;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Framework\App\State;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\ProgressBar;

class SyncPagesCommand extends Command
{
    public function __construct(
        private Config $config,
        private WebhookClient $webhookClient,
        private PageFormatter $pageFormatter,
        private CollectionFactory $pageCollectionFactory,
        private State $state,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('emporiqa:sync:pages')
            ->setDescription('Sync all CMS pages to Emporiqa')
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

        if (!$this->config->isSyncPagesEnabled()) {
            $output->writeln('<comment>Page sync is disabled in configuration.</comment>');
            return Command::SUCCESS;
        }

        $batchSize = (int) ($input->getOption('batch-size') ?? $this->config->getBatchSize());
        $dryRun = $input->getOption('dry-run');

        if (empty($this->config->getEnabledStoreViewIds())) {
            $output->writeln('<error>No store views are enabled in Emporiqa configuration.</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>Syncing CMS pages to Emporiqa...</info>');
        if ($dryRun) {
            $output->writeln('<comment>Dry run mode - no webhooks will be sent</comment>');
        }

        $collection = $this->pageCollectionFactory->create();
        $collection->addFieldToFilter('is_active', 1);

        $totalCount = $collection->getSize();
        $output->writeln(sprintf('<info>Found %d active CMS pages</info>', $totalCount));

        if ($totalCount === 0) {
            $output->writeln('<comment>No pages found.</comment>');
            return Command::SUCCESS;
        }

        // Single sync session (no per-store-view loop — formatter handles all translations)
        $sessionId = null;
        if (!$dryRun) {
            $sessionId = $this->webhookClient->startSyncSession('pages');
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

        $progressBar = new ProgressBar($output, $totalCount);
        $progressBar->start();

        $eventsBatch = [];
        $successCount = 0;
        $errorCount = 0;
        $lastWebhookError = null;

        foreach ($collection as $page) {
            try {
                $events = $this->pageFormatter->format($page);
            } catch (\Throwable $e) {
                $errorCount++;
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
            // Same guard as the product path: never finalize a session with
            // failed batches, or the unseen pages would be deleted remotely.
            if ($errorCount > 0) {
                $output->writeln(
                    '<comment>Sync session was not finalized because errors occurred: '
                    . 'items missing from this sync were NOT removed from Emporiqa. '
                    . 'Re-run the sync after resolving the errors.</comment>'
                );
            } elseif ($successCount === 0) {
                $output->writeln('<comment>Sync session was not finalized because no events were sent.</comment>');
            } elseif ($this->webhookClient->completeSyncSession($sessionId, 'pages')) {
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
            $output->writeln('<info>Page sync completed successfully!</info>');
            $output->writeln('<info>Pages will be processed and available in Emporiqa within a few minutes — check progress at https://emporiqa.com/platform/pages/</info>');
            return Command::SUCCESS;
        }

        $output->writeln('<comment>Page sync completed with some errors.</comment>');
        return Command::FAILURE;
    }
}
