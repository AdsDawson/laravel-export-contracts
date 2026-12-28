<?php

declare(strict_types=1);

namespace DawsonyWeb\ExportContracts\Laravel;

use DawsonyWeb\ExportContracts\ExportContract;
use DawsonyWeb\ExportContracts\InvalidExport;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

final class CompareCommand extends Command
{
    protected $signature = 'exports:compare
        {contract? : Path to the JSON contract}
        {baseline? : Approved export file}
        {actual? : Export file to check}
        {--json : Print a machine-readable report}';

    protected $description = 'Compare an export against an approved baseline using a versioned contract';

    public function handle(): int
    {
        $json = $this->option('json');

        try {
            if ($this->argument('contract') === null || $this->argument('baseline') === null || $this->argument('actual') === null) {
                throw new InvalidExport('Provide a contract, baseline and actual export path.');
            }
            $report = ExportContract::fromFile($this->argument('contract'))
                ->compare($this->argument('baseline'), $this->argument('actual'));

            $output = $json ? json_encode($report, JSON_THROW_ON_ERROR) : $report->summary();
            $exit = $report->passed() ? self::SUCCESS : self::FAILURE;
        } catch (Throwable $exception) {
            // Database, filesystem and framework errors can expose paths or row data.
            $message = $exception instanceof InvalidExport ? $exception->getMessage() : 'Export comparison failed.';
            $output = $json
                ? json_encode(['version' => 1, 'status' => 'error', 'error' => $message], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)
                : 'Error: '.$message;
            $exit = self::INVALID;
        }

        $this->output->writeln($output, OutputInterface::OUTPUT_RAW);

        return $exit;
    }
}
