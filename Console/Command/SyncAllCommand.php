<?php

declare(strict_types=1);

namespace Emporiqa\ChatAssistant\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class SyncAllCommand extends Command
{
    protected function configure(): void
    {
        $this->setName('emporiqa:sync:all')
            ->setDescription('Sync all products and CMS pages to Emporiqa')
            ->addOption('batch-size', 'b', InputOption::VALUE_REQUIRED, 'Number of events per batch')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do not actually send webhooks');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln('<info>=== Emporiqa Full Sync ===</info>');
        $output->writeln('');

        $options = [];
        if ($input->getOption('batch-size')) {
            $options['--batch-size'] = $input->getOption('batch-size');
        }
        if ($input->getOption('dry-run')) {
            $options['--dry-run'] = true;
        }

        // Sync products
        $output->writeln('<info>--- Products ---</info>');
        $productsCommand = $this->getApplication()->find('emporiqa:sync:products');
        $productsResult = $productsCommand->run(new ArrayInput($options), $output);
        $output->writeln('');

        // Sync pages
        $output->writeln('<info>--- CMS Pages ---</info>');
        $pagesCommand = $this->getApplication()->find('emporiqa:sync:pages');
        $pagesResult = $pagesCommand->run(new ArrayInput($options), $output);
        $output->writeln('');

        if ($productsResult === Command::SUCCESS && $pagesResult === Command::SUCCESS) {
            $output->writeln('<info>Full sync completed successfully!</info>');
            return Command::SUCCESS;
        }

        $output->writeln('<comment>Full sync completed with some errors.</comment>');
        return Command::FAILURE;
    }
}
