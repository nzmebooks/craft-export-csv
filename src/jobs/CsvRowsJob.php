<?php

/**
 * Job that serve to divide entries into group to be exported and compile together in one Csv.
 *
 * @author    Pierre-Luc Laurin
 * @package   CraftExportCsv
 * @since     1.0.1
 */

namespace kffein\craftexportcsv\jobs;

use kffein\craftexportcsv\CraftExportCsv;
use \Datetime;
use craft\queue\BaseJob;
use craft\elements\Entry;
use craft\elements\db\CategoryQuery;
use craft\elements\db\EntryQuery;
use Craft;

class CsvRowsJob extends BaseJob
{
    // Constants
    // =========================================================================
    const MYSQL_DATETIME = 'Y-m-d H:i:s';
    const UTC = 'UTC';

    // Public properties
    ////////////////////////////////////////////////////

    /**
     * @var array
     */
    public $entriesId;

    /**
     * @var array
     */
    public $export;

    /**
     * The run this job belongs to, and which part of the report it writes
     *
     * @var string|null
     */
    public $runId;

    /**
     * @var int
     */
    public $part = 0;

    /**
     * Unused: only here so that jobs queued by 5.4.1 and earlier still load
     *
     * @var bool|null
     */
    public $last;

    /**
     * @inheritdoc
     */
    public function execute($queue): void
    {
        $reports = CraftExportCsv::getInstance()->reportsService;
        $state = CraftExportCsv::getInstance()->reportState;
        $exportId = (string) $this->export['id'];

        if ($this->runId === null) {
            throw new \RuntimeException('This export was started by an earlier version of the plugin. Please generate it again.');
        }

        // The report is already complete, or a newer run has replaced this one
        if (!$state->isPending($exportId, $this->runId)) {
            return;
        }

        // Written by an earlier attempt at this job
        if ($state->hasPart($exportId, $this->runId, $this->part)) {
            $reports->completeReport($this->export, $this->runId);
            return;
        }

        Craft::$app->sites->setCurrentSite($reports->getExportSiteId($this->export));

        // Prepare the properties for the loop
        $lines = [];
        $exportedIds = [];
        $jobDone = 0;

        // Get all the fields from entries once
        CraftExportCsv::getInstance()->reportsService->setEntryFields($this->export['sectionHandle']);

        // DEBUG: Log the IDs being processed in this job
        Craft::info(sprintf('CsvRowsJob: Processing %d entry IDs', count($this->entriesId)), 'craft-export-csv');

        // Get all entries from the array of ids, using the same status filter as the export configuration
        $entries = CraftExportCsv::getInstance()->reportsService->getEntriesById($this->entriesId, $this->export['entryStatus'] ?? null);

        // DEBUG: Log how many entries were retrieved
        Craft::info(sprintf('CsvRowsJob: Retrieved %d entries for IDs (expected %d)',
            count($entries), count($this->entriesId)), 'craft-export-csv');

        foreach ($entries as $entry) {
            // Is the entry empty?
            if (empty($entry)) {
                continue;
            }

            $entryData = [];
            foreach ($this->export['fields'] as $field) {
                // Add a row of data if it's one field or multiple.
                switch ($field['type']) {
                    case CraftExportCsv::FIELD_TYPE_CONCAT_HANDLE:
                        $entryData[] = CraftExportCsv::getInstance()->reportsService->replaceFieldsHandle($field['value'], $entry, $this->export['sectionHandle']);
                        break;
                    case CraftExportCsv::FIELD_TYPE_HANDLE:
                    default:
                        // Some field data contains different object.
                        if (!$field['value']) {
                          $entryData[] = '';
                        } elseif ($entry->{$field['value']} instanceof CategoryQuery || $entry->{$field['value']} instanceof EntryQuery) {
                            $entryData[] = CraftExportCsv::getInstance()->reportsService->getTitles($entry->{$field['value']}->all());
                        } elseif (is_object($entry->{$field['value']}) && get_class($entry->{$field['value']}) === 'craft\elements\db\AssetQuery') {
                            $entryData[] = $entry->{$field['value']}->one() !== null ? $entry->{$field['value']}->one()->url : null;
                        } elseif ($entry->{$field['value']} instanceof DateTime) {
                            $entryData[] = $entry->{$field['value']}->format('Y-m-d H:i:s');
                        } elseif (is_array($entry->{$field['value']}) || is_object($entry->{$field['value']})) {
                            $entryData[] = json_encode($entry->{$field['value']});
                        } else {
                            $entryData[] = $entry->{$field['value']};
                        }
                }
            }

            // One entry is done so we make the bar progress
            $jobDone++;
            $this->setProgress($queue, ($jobDone / count($this->entriesId)));

            // Add all the info array as one line
            $lines[] = $entryData;
            $exportedIds[] = $entry->id;
        }

        $state->writePart($exportId, $this->runId, $this->part, [
            'rows' => $lines,
            'entriesId' => $exportedIds,
        ]);
        $reports->completeReport($this->export, $this->runId);

        // Job done
        $this->setProgress($queue, 1);
    }

    protected function defaultDescription(): ?string
    {
        return 'Exporting Csv';
    }
}
