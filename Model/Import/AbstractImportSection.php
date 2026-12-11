<?php

namespace SITC\Sinchimport\Model\Import;

use Monolog\Logger;
use Monolog\Handler\StreamHandler;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use SITC\Sinchimport\Helper\Download;
use Symfony\Component\Console\Output\ConsoleOutput;

abstract class AbstractImportSection {
    const LOG_PREFIX = "AbstractImportSection: ";
    const LOG_FILENAME = "unknown";

    protected ResourceConnection $resourceConn;
    protected Logger $logger;
    protected ConsoleOutput $output;
    protected Download $dlHelper;

    /** @var mixed */
    protected $timingStep = [];

    private string $statusTable;

    public function __construct(
        ResourceConnection $resourceConn,
        ConsoleOutput $output,
        Download $downloadHelper
    ){
        $this->resourceConn = $resourceConn;

        $writer = new StreamHandler(BP . "/var/log/sinch_" . static::LOG_FILENAME . ".log");
        $logger = new Logger(static::LOG_FILENAME);
        $logger->pushHandler($writer);
        $this->logger = $logger;
        $this->output = $output;
        $this->dlHelper = $downloadHelper;

        $this->statusTable = $this->getTableName('sinch_import_status');
    }

    /**
     * @return float
     */
    protected function microtime_float(): float
    {
        list($usec, $sec) = explode(" ", microtime());
        return ((float)$usec + (float)$sec);
    }

    /**
     * @return AdapterInterface
     */
    protected function getConnection(): AdapterInterface
    {
        return $this->resourceConn->getConnection(ResourceConnection::DEFAULT_CONNECTION);
    }

    /**
     * @param string $table Table name
     * @return string Resolved table name
     */
    protected function getTableName(string $table): string
    {
        return $this->resourceConn->getTableName($table);
    }

    /**
     * Check whether a column exists on a table
     * @param string $table Resolved table name
     * @param string $column Column name
     * @return bool
     */
    protected function columnExists(string $table, string $column): bool
    {
        return $this->getConnection()->tableColumnExists($table, $column);
    }

    /**
     * Add a column to an import (staging) table if a previous version of the module created it without
     * the column. Import tables are cleared and repopulated each run, so a plain ALTER is safe here and
     * avoids needing a setup-upgrade on every environment running a new feed format
     * @param string $table Resolved table name
     * @param string $column Column name
     * @param string $definition Column definition, e.g. "int(1) NOT NULL DEFAULT 1"
     * @return void
     */
    protected function addColumnIfMissing(string $table, string $column, string $definition): void
    {
        if (!$this->columnExists($table, $column)) {
            // We do the alter ourselves as addColumn notes that definition is expected to be an array to maintain cross-DB compatibility
            $this->getConnection()->query("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
    }

    /**
     * Drop a column from an import (staging) table if a previous version of the module created it with
     * the column, but the new feed format no longer provides the data
     * @param string $table Resolved table name
     * @param string $column Column name
     * @return void
     */
    protected function dropColumnIfPresent(string $table, string $column): void
    {
        if ($this->columnExists($table, $column)) {
            $this->getConnection()->dropColumn($table, $column);
        }
    }

    /**
     * Check whether a column is currently declared NOT NULL
     * @param string $table Resolved table name
     * @param string $column Column name
     * @return bool
     */
    protected function columnIsNotNull(string $table, string $column): bool
    {
        $nullable = $this->getConnection()->fetchOne(
            "SELECT IS_NULLABLE
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = :table
                AND COLUMN_NAME = :column",
            [":table" => $table, ":column" => $column]
        );
        return $nullable === 'NO';
    }

    /**
     * Drop an import (staging) table which the current feed format no longer produces data for.
     * Only intended for tables no other table has foreign keys to
     * @param string $table Unprefixed table name
     * @return void
     */
    protected function dropTableIfPresent(string $table): void
    {
        $this->getConnection()->query("DROP TABLE IF EXISTS {$this->getTableName($table)}");
    }

    protected function log($msg, $print = true): void
    {
        if($print){
            $this->output->writeln(static::LOG_PREFIX . $msg);
        }
        $this->logger->info(static::LOG_PREFIX . $msg);
    }

    /**
     * Start timing execution time (not intended for nested timing)
     * @param string $name A name to describe what occurs in the step
     * @return void
     */
    protected function startTimingStep(string $name): void
    {
        $this->log("Timing Step: " . $name);
        $now = $this->microtime_float();
        $this->timingStep[] = [
            'start' => $now,
            'name' => $name,
            'end' => null
        ];
        //Insert into the import status table so the admin panel can see the import progressing
        $this->getConnection()->query(
            "INSERT INTO {$this->statusTable} (message, finished) VALUES(:msg, 0)
                ON DUPLICATE KEY UPDATE message = :msg, finished = 0",
            [":msg" => static::LOG_PREFIX . $name]
        );
    }

    /**
     * Ends timing execution for the most recent step
     * @return void
     */
    protected function endTimingStep(): void
    {
        $now = $this->microtime_float();
        $endedStepIdx = count($this->timingStep) - 1;
        $this->timingStep[$endedStepIdx]['end'] = $now;
        $this->getConnection()->query(
            "INSERT INTO {$this->statusTable} (message, finished) VALUES(:msg, 1)
                    ON DUPLICATE KEY UPDATE finished = 1",
            [":msg" => static::LOG_PREFIX . $this->timingStep[$endedStepIdx]['name']]
        );
    }

    /**
     * Print timing information created by startTimingStep and endTimingStep
     * @return void
     */
    protected function timingPrint(): void
    {
        $totalElapsed = 0.0;
        foreach ($this->timingStep as $timeStep) {
            if (empty($timeStep['end'])) {
                continue;
            }
            $totalElapsed += $timeStep['end'] - $timeStep['start'];
            $elapsed = number_format($timeStep['end'] - $timeStep['start'], 2);
            $this->log("{$timeStep['name']} => {$elapsed} seconds");
        }
        $elapsed = number_format($totalElapsed, 2);
        $this->log("Took {$elapsed} seconds total");
    }

    public abstract function parse(): void;

    /**
     * Get the filenames required for this import section
     * @return array filenames needed to successfully run parse
     */
    public abstract function getRequiredFiles(): array;

    /**
     * Get whether we have the files needed for this import section to run
     * @return bool
     */
    public function haveRequiredFiles(): bool
    {
        foreach ($this->getRequiredFiles() as $file) {
            if (!$this->dlHelper->validateFile($file)) {
                return false;
            }
        }
        return true;
    }
}