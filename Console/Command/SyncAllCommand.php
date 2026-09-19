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
    private const PASS_THROUGH_FLAGS = ['async', 'status', 'cancel', 'dry-run'];

    protected function configure(): void
    {
        $this->setName('emporiqa:sync:all')
            ->setDescription('Sync all products and CMS pages to Emporiqa')
            ->addOption('async', null, InputOption::VALUE_NONE, 'Queue both syncs and exit')
            ->addOption('status', null, InputOption::VALUE_NONE, 'Show the current or last sync of each and exit')
            ->addOption('cancel', null, InputOption::VALUE_NONE, 'Cancel the running syncs')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Format everything without sending anything')
            ->addOption(
                'batch-size',
                'b',
                InputOption::VALUE_REQUIRED,
                'Deprecated and ignored: set Batch Size in Stores > Configuration > Emporiqa'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $options = [];
        foreach (self::PASS_THROUGH_FLAGS as $flag) {
            if ($input->getOption($flag)) {
                $options['--' . $flag] = true;
            }
        }
        if ($input->getOption('batch-size') !== null) {
            $options['--batch-size'] = $input->getOption('batch-size');
        }

        $output->writeln('<info>--- Products ---</info>');
        $productsResult = $this->getApplication()->find('emporiqa:sync:products')
            ->run(new ArrayInput($options), $output);
        $output->writeln('');

        $output->writeln('<info>--- CMS Pages ---</info>');
        $pagesResult = $this->getApplication()->find('emporiqa:sync:pages')
            ->run(new ArrayInput($options), $output);
        $output->writeln('');

        return $productsResult === Command::SUCCESS && $pagesResult === Command::SUCCESS
            ? Command::SUCCESS
            : Command::FAILURE;
    }
}
