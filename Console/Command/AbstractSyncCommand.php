<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Console\Command;

use Emporiqa\ChatAssistant\Model\Sync\Clock;
use Emporiqa\ChatAssistant\Model\Sync\EventBuilder;
use Emporiqa\ChatAssistant\Model\Sync\FullSyncService;
use Emporiqa\ChatAssistant\Model\Sync\ItemIdProvider;
use Emporiqa\ChatAssistant\Model\Sync\QueueDrainer;
use Emporiqa\ChatAssistant\Model\Sync\RunStateStorage;
use Emporiqa\ChatAssistant\Model\Sync\RunTracker;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shared behaviour of emporiqa:sync:products and emporiqa:sync:pages.
 *
 * A sync is queued as chunks (see FullSyncService). By default this command
 * then processes the queue itself until the sync ends, so it works even
 * where the queue consumers don't run; running consumers help in parallel.
 */
abstract class AbstractSyncCommand extends Command
{
    /** How long one chunk may wait on Emporiqa back-off before it is re-queued. */
    private const DRAIN_BUDGET_SECONDS = 600;

    private const FINISH_WAIT_SECONDS = 5;
    private const IDLE_WAIT_SECONDS = 2;
    private const DRY_RUN_CHUNK_SIZE = 50;

    public function __construct(
        private FullSyncService $fullSyncService,
        private QueueDrainer $queueDrainer,
        private ItemIdProvider $idProvider,
        private EventBuilder $eventBuilder,
        private State $state,
        private Clock $clock,
    ) {
        parent::__construct();
    }

    /**
     * products or pages
     */
    abstract protected function getEntity(): string;

    abstract protected function getCommandName(): string;

    abstract protected function getItemLabel(): string;

    protected function configure(): void
    {
        $label = $this->getItemLabel();

        $this->setName($this->getCommandName())
            ->setDescription(sprintf('Sync all %s to Emporiqa', $label))
            ->addOption(
                'async',
                null,
                InputOption::VALUE_NONE,
                'Queue the sync and exit; the emporiqa.sync.full.consumer queue consumer sends it in the background'
            )
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show the current or last sync and exit')
            ->addOption('cancel', null, InputOption::VALUE_NONE, 'Cancel the running sync')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, sprintf('Format all %s without sending anything', $label))
            ->addOption(
                'batch-size',
                'b',
                InputOption::VALUE_REQUIRED,
                'Deprecated and ignored: set Batch Size in Stores > Configuration > Emporiqa'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->state->setAreaCode(Area::AREA_ADMINHTML);
        } catch (LocalizedException $e) {
            // Area code already set
        }

        if ($input->getOption('batch-size') !== null) {
            $output->writeln('<comment>--batch-size is ignored; set Batch Size in Stores > Configuration > Emporiqa.</comment>');
        }

        if ($input->getOption('status')) {
            $this->printStatus($this->fullSyncService->getStatus($this->getEntity()), $output);
            return Command::SUCCESS;
        }

        if ($input->getOption('cancel')) {
            try {
                $status = $this->fullSyncService->cancel($this->getEntity());
            } catch (LocalizedException $e) {
                $output->writeln('<error>' . $e->getMessage() . '</error>');
                return Command::FAILURE;
            }
            $output->writeln('<info>Sync cancelled.</info> ' . (string) ($status['error'] ?? ''));
            return Command::SUCCESS;
        }

        if ($input->getOption('dry-run')) {
            return $this->dryRun($output);
        }

        try {
            $status = $this->fullSyncService->start($this->getEntity());
        } catch (LocalizedException $e) {
            $output->writeln('<error>' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '<info>Queued %d %s in %d chunks (session %s).</info>',
            $status['items'],
            $this->getItemLabel(),
            $status['chunks'],
            $status['session']
        ));

        if ($input->getOption('async')) {
            $output->writeln(sprintf(
                'The emporiqa.sync.full.consumer queue consumer sends it in the background. Follow it with: '
                . 'bin/magento %s --status',
                $this->getCommandName()
            ));
            return Command::SUCCESS;
        }

        return $this->follow($status, $output);
    }

    /**
     * @param array<string, mixed> $status
     */
    private function follow(array $status, OutputInterface $output): int
    {
        $output->writeln(
            '<comment>Sending from this process, together with any running queue consumers. '
            . 'Ctrl+C only stops watching: the sync carries on through the emporiqa.sync.full.consumer consumer.</comment>'
        );

        $progressBar = new ProgressBar($output, max(1, (int) $status['chunks']));
        $progressBar->start();

        while (in_array($status['status'], [RunStateStorage::STATUS_QUEUEING, RunStateStorage::STATUS_RUNNING], true)) {
            $result = $this->queueDrainer->processOne(
                RunTracker::FULL_QUEUE,
                self::DRAIN_BUDGET_SECONDS,
                self::FINISH_WAIT_SECONDS
            );
            if ($result['error'] !== null && $output->isVerbose()) {
                $output->writeln('');
                $output->writeln('<error>' . $result['error'] . '</error>');
            }
            if (!$result['processed']) {
                $this->clock->sleep(self::IDLE_WAIT_SECONDS);
            }

            $status = $this->fullSyncService->getStatus($this->getEntity());
            $progressBar->setProgress(min((int) $status['chunks'], (int) $status['done'] + (int) $status['failed']));
        }

        $progressBar->finish();
        $output->writeln('');

        if ($status['status'] === RunStateStorage::STATUS_COMPLETED) {
            $output->writeln(sprintf('<info>%s sync completed.</info>', ucfirst($this->getItemLabel())));
            $output->writeln(sprintf(
                'Emporiqa processes them within a few minutes; check https://emporiqa.com/platform/%s/',
                $this->getEntity()
            ));
            return Command::SUCCESS;
        }

        $output->writeln(sprintf('<error>Sync %s.</error> %s', $status['status'], (string) ($status['error'] ?? '')));
        return Command::FAILURE;
    }

    private function dryRun(OutputInterface $output): int
    {
        $ids = $this->idProvider->getAllIds($this->getEntity());
        $output->writeln(sprintf('<info>Formatting %d %s without sending...</info>', count($ids), $this->getItemLabel()));

        $progressBar = new ProgressBar($output, max(1, count($ids)));
        $progressBar->start();

        $eventCount = 0;
        $failures = [];
        foreach (array_chunk($ids, self::DRY_RUN_CHUNK_SIZE) as $chunk) {
            $built = $this->eventBuilder->buildForFullSync($this->getEntity(), $chunk);
            $eventCount += count($built['events']);
            $failures += $built['failed'];
            $progressBar->advance(count($chunk));
        }

        $progressBar->finish();
        $output->writeln('');
        $output->writeln(sprintf('%d events would be sent, %d item(s) failed to format.', $eventCount, count($failures)));
        foreach ($failures as $id => $reason) {
            $output->writeln(sprintf('<error>  %s: %s</error>', $id, $reason));
        }

        return empty($failures) ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param array<string, mixed> $status
     */
    private function printStatus(array $status, OutputInterface $output): void
    {
        if ($status['status'] === 'idle') {
            $output->writeln(sprintf('No %s sync has run yet.', $this->getItemLabel()));
            return;
        }

        $output->writeln(sprintf('Status:   %s', $status['status']));
        $output->writeln(sprintf('Session:  %s', $status['session']));
        $output->writeln(sprintf('Items:    %d', $status['items']));
        $output->writeln(sprintf(
            'Chunks:   %d done, %d failed, %d pending of %d (%d%%)',
            $status['done'],
            $status['failed'],
            $status['pending'],
            $status['chunks'],
            $status['progress']
        ));
        $output->writeln(sprintf('Started:  %s UTC', gmdate('Y-m-d H:i:s', (int) $status['started_at'])));
        if (!empty($status['finished_at'])) {
            $output->writeln(sprintf('Finished: %s UTC', gmdate('Y-m-d H:i:s', (int) $status['finished_at'])));
        }
        if (!empty($status['error'])) {
            $output->writeln(sprintf('<comment>%s</comment>', $status['error']));
        }
    }
}
