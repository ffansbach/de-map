<?php

declare(strict_types=1);

namespace FreifunkKarte\Command;

use FreifunkKarte\Stats\LogDump;
use FreifunkKarte\Stats\StatsDatabase;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'stats:import',
    description: 'Fill the SQLite statistics database (Statistik tab) from a phpMyAdmin SQL export of the MySQL table log',
)]
final class StatsImportCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'the SQL export (phpMyAdmin, table log)')
            ->addOption('db', null, InputOption::VALUE_REQUIRED, 'SQLite file of the statistics', 'var/stats.sqlite')
            ->addOption('replace', null, InputOption::VALUE_NONE, 'remove the rows already in the database first');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $from = $input->getOption('from');
        $db = (string) $input->getOption('db');

        if (!is_string($from) || $from === '') {
            $io->error('--from=FILE.sql is missing');

            return Command::INVALID;
        }

        try {
            $rows = LogDump::parseFile($from);
            StatsDatabase::open($db)->import($rows, $input->getOption('replace') === true);
        } catch (\Throwable $e) {
            $io->error($e->getMessage());

            return Command::FAILURE;
        }

        $times = array_column($rows, 'ts');
        $io->success(sprintf(
            'Imported %d rows (%s to %s UTC) into %s',
            count($rows),
            gmdate('Y-m-d H:i', min($times)),
            gmdate('Y-m-d H:i', max($times)),
            $db,
        ));

        return Command::SUCCESS;
    }
}
