<?php
/**
 * craft-export-csv plugin for Craft CMS 3.x
 *
 * Description
 *
 * @link      http://kffein.com
 * @copyright Copyright (c) 2018 KFFEIN
 */

namespace kffein\craftexportcsv\services;

use kffein\craftexportcsv\CraftExportCsv;
use kffein\craftexportcsv\jobs\CsvRowsJob;
use kffein\craftexportcsv\jobs\ExpireEntriesJob;
use \Datetime;
use Craft;
use craft\base\Component;
use craft\elements\Entry;

/**
 * Reports Service
 *
 * @author    KFFEIN
 * @package   CraftExportCsv
 * @since     1.0.1
 */
class Reports extends Component
{
    /**
     * A generated report filename: a plain .csv name, no path and no leading dot.
     */
    const FILENAME_PATTERN = '/^[A-Za-z0-9_-][A-Za-z0-9._-]*\.csv$/';

    /**
     * The tokens getCsvFilename() replaces in an export's filename setting.
     */
    const FILENAME_TOKENS = ['{timestamp}', '{Y}', '{m}', '{d}', '{H}', '{i}', '{batch}', '{section-handle}', '{entry-id}'];

    private $_entryFields;
    // Public Methods
    // =========================================================================

    /**
     * The folder generated reports are written to (outside the webroot).
     */
    public function getReportsFolder(): string
    {
        return CRAFT_BASE_PATH . '/storage/reports';
    }

    /**
     * Whether a filename setting (with its {tokens}) can only ever produce a
     * plain .csv filename. The tokens only produce letters, digits and
     * section handles, so they are checked as a placeholder letter.
     */
    public function isValidFilenameSetting($filename): bool
    {
        if (!is_string($filename)) {
            return false;
        }

        return (bool) preg_match(self::FILENAME_PATTERN, str_replace(self::FILENAME_TOKENS, 'x', $filename));
    }

    /**
     * The full path of a generated report, or null if the name isn't a plain
     * .csv filename. Every read, write and delete of a report goes through
     * this, so a stored name like "../../web/x.html" can never leave the
     * reports folder.
     */
    public function getReportPath($filename): ?string
    {
        if (!is_string($filename) || !preg_match(self::FILENAME_PATTERN, $filename)) {
            return null;
        }

        return $this->getReportsFolder() . '/' . $filename;
    }

    /**
     * Like getReportPath(), but creates the reports folder and throws if the
     * name isn't allowed. For writing.
     */
    public function requireReportPath($filename): string
    {
        $path = $this->getReportPath($filename);
        if ($path === null) {
            throw new \yii\base\InvalidArgumentException('Invalid report filename');
        }
        \craft\helpers\FileHelper::createDirectory($this->getReportsFolder());

        return $path;
    }

    /**
     * Stop a spreadsheet treating a cell as a formula: entries can hold text
     * from public forms, and these files are opened in Excel. Plain numbers
     * and phone numbers such as "+64 9 123 4567" or "-5" are left alone.
     */
    public static function escapeCsvCell($value)
    {
        // Field values such as option fields or Twig markup print as strings
        if ($value instanceof \Stringable) {
            $value = (string) $value;
        }
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (!in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return $value;
        }
        if (preg_match('/^[+-]?[0-9][0-9 ().-]*$/', $value)) {
            return $value;
        }

        return "'" . $value;
    }

    /**
     * Write one CSV row with every cell escaped.
     */
    public static function putCsvRow($handle, array $row): void
    {
        fputcsv($handle, array_map([self::class, 'escapeCsvCell'], $row), ',', '"', '\\');
    }

    /**
     * Get all entries not exported yet
     *
     * @return Array
     */
    public function getActiveEntriesForSection($sectionHandle, $limit = null)
    {
        return Entry::find()
            ->section($sectionHandle)
            ->status(Entry::STATUS_ENABLED)
            ->limit($limit)
            ->all();
    }

    /**
     * Return the filename
     *
     * @return string
     */
    public function getCsvFilename($exportSettings)
    {
        $now = new DateTime();

        $filename = $exportSettings['filename'];
        $filename = preg_replace('/{timestamp}/', $now->getTimestamp(), $filename);
        $filename = preg_replace('/{Y}/', $now->format('Y'), $filename);
        $filename = preg_replace('/{m}/', $now->format('m'), $filename);
        $filename = preg_replace('/{d}/', $now->format('d'), $filename);
        $filename = preg_replace('/{H}/', $now->format('H'), $filename);
        $filename = preg_replace('/{i}/', $now->format('i'), $filename);
        if ($exportSettings['batch']) {
          $filename = str_replace('{batch}', (string) $exportSettings['batch'], $filename);
        }
        if ($exportSettings['sectionHandle']) {
            $filename = str_replace('{section-handle}', (string) $exportSettings['sectionHandle'], $filename);
        }
        if ($exportSettings['entryId'] ?? null) {
          $filename = str_replace('{entry-id}', (string) $exportSettings['entryId'], $filename);
        }
        // An empty {batch} or {entry-id} leaves nothing behind
        $filename = str_replace(self::FILENAME_TOKENS, '', $filename);

        return $filename;
    }

    /**
     * Get all fields for section handle (empty array if not section defined)
     *
     * @return array
     */
    public function getAllFields($sectionHandle)
    {
        $fields = [];

        $section = Craft::$app->getEntries()->getSectionByHandle($sectionHandle);
        if (!$section) {
            return $fields;
        }

        $sectionFields = $section->getEntryTypes()[0]->getFieldLayout()->getCustomFields();

        foreach ($sectionFields as $field) {
            $fields[$field->handle] = $field->name;
        }

        return $fields;
    }

    /**
     * Generate array for csv
     *
     * @var array
     */
    public function generateCsvLines($export): bool
    {
        // Refuse a filename setting that could leave the reports folder (saved
        // before this check existed, or written into project config directly)
        if (!$this->isValidFilenameSetting($export['filename'] ?? null)) {
            throw new \yii\base\InvalidArgumentException('Invalid report filename');
        }

        // Get the number of rows the job should be divided
        $numberOfRows = $export['numberOfRows'] ? $export['numberOfRows'] : 100;

        // Get all id of all the entries that we want to export
        $entriesId = $this->getActiveEntriesId(
            $export['sectionHandle'],
            $export['excludeRelatedSectionHandle'] ?? null,
            $export['excludeRelatedFieldHandle'] ?? null,
            $export['entryId'] ?? null,
            null,
            $export['entryStatus'],
            $export['deduplicateByField'] ?? null
        );

        // The jobs each write their rows to a part file, and whichever finishes
        // last builds the report (see completeReport). The current report stays
        // available until then.
        $state = CraftExportCsv::getInstance()->reportState;
        $exportId = (string) $export['id'];

        // Already in the current report, and about to be expired by the queue
        $entriesId = array_values(array_diff($entriesId, $state->read($exportId)['expiring'] ?? []));

        // An empty report would replace the current one, which may be the only
        // copy of entries that were expired when it was made
        if (!$entriesId) {
            return false;
        }

        $export = $state->apply($export);
        $chunks = array_chunk($entriesId, (int) $numberOfRows);
        $runId = bin2hex(random_bytes(8));
        $filename = $this->getCsvFilename($export);
        $this->requireReportPath($filename);

        $state->lock($exportId, function() use ($state, $exportId, $runId, $filename, $chunks) {
            // A newer run replaces one still in progress, whose jobs then do nothing
            $state->deleteParts($exportId);
            $state->write($exportId, array_merge($state->read($exportId), [
                'pending' => ['runId' => $runId, 'filename' => $filename, 'parts' => count($chunks), 'startedAt' => time()],
            ]));
        });

        $jobIds = [];
        foreach ($chunks as $index => $chunk) {
            $jobIds[] = Craft::$app->queue->push(new CsvRowsJob([
                'entriesId' => $chunk,
                'export' => $export,
                'runId' => $runId,
                'part' => $index,
            ]));
        }

        // Lets the reports page tell a run that failed from one still in progress
        $state->lock($exportId, function() use ($state, $exportId, $runId, $jobIds) {
            if ($state->isPending($exportId, $runId)) {
                $current = $state->read($exportId);
                $current['pending']['jobIds'] = $jobIds;
                $state->write($exportId, $current);
            }
        });

        return true;
    }

    /**
     * Builds the report if every part of the run has been written. Only then is
     * the previous report deleted and, if the export asks for it, are its
     * entries expired: they're left out of the next report, so they must be
     * in this one first.
     */
    public function completeReport(array $export, string $runId): void
    {
        $state = CraftExportCsv::getInstance()->reportState;
        $exportId = (string) $export['id'];

        $state->lock($exportId, function() use ($state, $export, $exportId, $runId) {
            if (!$state->isPending($exportId, $runId)) {
                return;
            }

            $pending = $state->read($exportId)['pending'];
            for ($i = 0; $i < $pending['parts']; $i++) {
                if (!$state->hasPart($exportId, $runId, $i)) {
                    return;
                }
            }

            $path = $this->requireReportPath($pending['filename']);
            $temp = $path . '.' . $runId . '.tmp';
            $entriesId = $this->writeReport($temp, $export['fields'], $exportId, $runId, $pending['parts']);

            // The entries changed status after the run started: keep the current report
            if (!$entriesId) {
                unlink($temp);
                $current = $state->read($exportId);
                unset($current['pending']);
                $state->write($exportId, $current);
                $state->deleteParts($exportId);
                return;
            }

            if (!rename($temp, $path)) {
                throw new \RuntimeException('Could not save the report.');
            }

            // Queued before the run is marked complete: if this fails, the job
            // can be retried and nothing is missed
            $expiring = $state->read($exportId)['expiring'] ?? [];
            if (is_array($export['expireEntries'] ?? null) && $export['expireEntries']) {
                $expiring = array_values(array_unique(array_merge($expiring, $entriesId)));
                foreach (array_chunk($entriesId, 100) as $chunk) {
                    Craft::$app->queue->push(new ExpireEntriesJob([
                        'entriesId' => $chunk,
                        'siteId' => $this->getExportSiteId($export),
                        'exportId' => $exportId,
                    ]));
                }
            }

            $previous = $state->apply($export);
            $state->write($exportId, [
                'filename' => $pending['filename'],
                'dateUpdated' => time(),
                'batch' => $previous['batch'] + 1,
                'expiring' => $expiring,
            ]);
            $state->deleteParts($exportId);
            $this->deleteOldReport($previous, $pending['filename']);
        });
    }

    /**
     * Writes the header and every part's rows, and returns the IDs of the entries.
     *
     * @return int[]
     */
    private function writeReport(string $path, $fields, string $exportId, string $runId, int $parts): array
    {
        $state = CraftExportCsv::getInstance()->reportState;
        $entriesId = [];
        $file = fopen($path, 'w');
        if ($file === false) {
            throw new \RuntimeException('Could not create the report.');
        }

        try {
            $this->writeHeader($fields, $file);
            for ($i = 0; $i < $parts; $i++) {
                $part = $state->readPart($exportId, $runId, $i);
                foreach ($part['rows'] as $row) {
                    self::putCsvRow($file, $row);
                }
                array_push($entriesId, ...$part['entriesId']);
            }
        } finally {
            fclose($file);
        }

        return $entriesId;
    }

    /**
     * The site an export reads from: its own setting, or the primary site.
     */
    public function getExportSiteId($export): int
    {
        $site = Craft::$app->sites->getSiteById((int) ($export['siteId'] ?? 0));

        return $site !== null ? $site->id : Craft::$app->sites->primarySite->id;
    }

    /**
     * Return concatened string with categories name
     *
     * @return string
     */
    public function getTitles($entries)
    {
        $titles = [];

        foreach ($entries as $entry) {
            $titles[] = $entry->title;
        }

        return implode(', ', $titles);
    }

    /**
     * Return field types for select options
     *
     * @return array
     */
    public function getFieldTypeOptions()
    {
        return [
            [
                'label' => Craft::t('craft-export-csv', 'field-type-' . CraftExportCsv::FIELD_TYPE_HANDLE),
                'value' => CraftExportCsv::FIELD_TYPE_HANDLE,
            ],
            [
                'label' => Craft::t('craft-export-csv', 'field-type-' . CraftExportCsv::FIELD_TYPE_CONCAT_HANDLE),
                'value' => CraftExportCsv::FIELD_TYPE_CONCAT_HANDLE,
            ],
            // [
            //     'label' => Craft::t('craft-export-csv', 'field-type-' . CraftExportCsv::FIELD_TYPE_CUSTOM_QUERY),
            //     'value' => CraftExportCsv::FIELD_TYPE_CUSTOM_QUERY,
            // ]
        ];
    }

    /**
     * Replace field handle text with the field value
     *
     * Supports two syntaxes:
     * - {fieldHandle} - returns the field value as-is (DateTime formatted as Y-m-d H:i:s)
     * - {fieldHandle:format} - for DateTime fields, applies the PHP date format string
     *
     * Examples:
     * - {postDate:d/m/Y} returns "28/01/2026"
     * - {postDate:H:i} returns "14:30"
     * - {title} returns the title as-is
     *
     * @param string $string
     * @param Entry $entry
     * @param string|null $sectionHandle
     * @return string
     */
    public function replaceFieldsHandle($string, $entry, $sectionHandle = null)
    {
        $formattedString = $string;

        // Match {fieldHandle} or {fieldHandle:format}
        $pattern = '/{([a-zA-Z_][a-zA-Z0-9_]*)(?::([^}]+))?}/';

        $formattedString = preg_replace_callback($pattern, function($matches) use ($entry) {
            $handle = $matches[1];
            $format = $matches[2] ?? null;

            // Get the field value
            $value = $entry->{$handle} ?? null;

            if ($value === null) {
                return '';
            }

            // If format is specified and value is DateTime, apply format
            if ($format && $value instanceof Datetime) {
                return $value->format($format);
            }

            // For DateTime without format, use default format
            if ($value instanceof Datetime) {
                return $value->format('Y-m-d H:i:s');
            }

            return (string) $value;
        }, $formattedString);

        return $formattedString;
    }

    /**
     * Return array of ids
     *
     * @param string $sectionHandle
     * @param int $limit
     * @param string|null $deduplicateByField Field handle to deduplicate by (keeps most recent entry per unique field value)
     * @return array
     */
    public function getActiveEntriesId($sectionHandle, $excludeRelatedSectionHandle, $excludeRelatedFieldHandle, $entryId, $limit = null, array $status, $deduplicateByField = null)
    {
        // Normalize status values to lowercase to match Craft's constants
        // The UI saves capitalized values (e.g., "Expired", "Live"), but Craft expects lowercase (e.g., "expired", "live")
        $normalizedStatus = array_map('strtolower', $status);

        $customFieldValues = [];
        if ($excludeRelatedSectionHandle) {
          $excludeEntries = Entry::find()
              ->section($excludeRelatedSectionHandle)
              ->status([Entry::STATUS_ARCHIVED, Entry::STATUS_DISABLED, Entry::STATUS_ENABLED])
              ->all();

          foreach ($excludeEntries as $entry) {
            $customFieldValue = $entry->getFieldValue($excludeRelatedFieldHandle);
            $customFieldValues[] = $customFieldValue;
          }
        }

        if ($entryId) {
          $entry = Entry::find()
            ->id($entryId)
            ->one();

          $entries = Entry::find()
          ->section($sectionHandle)
          ->title($entry->title)
          ->status($normalizedStatus);
        } else {
          $entries = Entry::find()
            ->section($sectionHandle)
            ->status($normalizedStatus);
        }

        if (count($customFieldValues)) {
          $section = Craft::$app->getEntries()->getSectionByHandle($sectionHandle);
          $entryTypes = $section->getEntryTypes();
          // Get the first entry type
          $entryType = array_shift($entryTypes);
          $entryType = Craft::$app->getEntries()->getEntryTypeByHandle($entryType['handle']);
          $fieldLayout = $entryType->getFieldLayout();
          $sourceField = $fieldLayout->getFieldByHandle($excludeRelatedFieldHandle);

          $ids = $entries
            ->andWhere(['not in', $sourceField->getValueSql(), $customFieldValues])
            ->limit($limit)
            ->ids();
        } else {
          $ids = $entries
          ->limit($limit)
          ->ids();
        }

        // DEBUG: Log initial ID count
        Craft::info(sprintf('getActiveEntriesId: Retrieved %d IDs before deduplication (section=%s, status=%s)',
            count($ids), $sectionHandle, implode(',', $normalizedStatus)), 'craft-export-csv');

        // If deduplication is requested, keep only the most recent entry per unique field value
        if ($deduplicateByField && !empty($ids)) {
          $ids = $this->deduplicateEntriesByField($ids, $deduplicateByField, $status);
          Craft::info(sprintf('getActiveEntriesId: After deduplication by %s: %d IDs',
              $deduplicateByField, count($ids)), 'craft-export-csv');
        }

        return $ids;
    }

    /**
     * Deduplicate entries by a field value, keeping only the most recent entry for each unique value
     *
     * @param array $ids Entry IDs to deduplicate
     * @param string $fieldHandle Field handle to group by
     * @param array $status Status filter to apply when fetching entries
     * @return array Deduplicated entry IDs
     */
    private function deduplicateEntriesByField($ids, $fieldHandle, $status)
    {
        if (empty($ids)) {
            return $ids;
        }

        // Normalize status to lowercase
        $normalizedStatus = array_map('strtolower', $status);

        // DEBUG: Log input
        Craft::info(sprintf('Deduplication starting: %d IDs passed in, field=%s, status=%s',
            count($ids), $fieldHandle, implode(',', $normalizedStatus)), 'craft-export-csv');

        // Get all entries with the field value and postDate
        // Use the same status filter as the export to ensure we get all entries
        // Order by postDate DESC, then by id DESC to ensure consistent ordering when postDates are the same
        $entries = Entry::find()
            ->id($ids)
            ->status($normalizedStatus)
            ->orderBy(['postDate' => SORT_DESC, 'elements.id' => SORT_DESC]) // Most recent first, highest ID for ties
            ->all();

        // DEBUG: Log retrieved entries
        Craft::info(sprintf('Deduplication retrieved: %d entries from query', count($entries)), 'craft-export-csv');

        $seenFieldValues = [];
        $deduplicatedIds = [];
        $duplicateCount = 0;
        $emptyFieldCount = 0;

        foreach ($entries as $entry) {
            $fieldValue = $entry->getFieldValue($fieldHandle);

            // Skip entries without a field value
            if ($fieldValue === null || $fieldValue === '') {
                $deduplicatedIds[] = $entry->id;
                $emptyFieldCount++;
                continue;
            }

            // Keep only the first (most recent) entry for each unique field value
            if (!isset($seenFieldValues[$fieldValue])) {
                $seenFieldValues[$fieldValue] = true;
                $deduplicatedIds[] = $entry->id;
            } else {
                $duplicateCount++;
            }
        }

        // DEBUG: Log results
        Craft::info(sprintf('Deduplication results: %d unique values, %d duplicates removed, %d empty fields, %d IDs returned',
            count($seenFieldValues), $duplicateCount, $emptyFieldCount, count($deduplicatedIds)), 'craft-export-csv');

        return $deduplicatedIds;
    }

    /**
     * Return an array of entries
     *
     * @param array $ids
     * @param array|null $status Optional status filter - should match the export configuration
     * @return array
     */
    public function getEntriesById($ids, $status = null)
    {
        // DEBUG: Log input
        Craft::info(sprintf('getEntriesById: Retrieving %d entry IDs', count($ids)), 'craft-export-csv');
        $query = Entry::find()
            ->id($ids)
            ->limit(null)
            ->orderBy(['title' => SORT_ASC]);

        // If status is provided, normalize to lowercase and apply it
        // This ensures we retrieve entries matching the export's configured statuses
        if ($status !== null) {
            $normalizedStatus = array_map('strtolower', $status);
            $query->status($normalizedStatus);
            Craft::info(sprintf('getEntriesById: Using status filter: %s', implode(',', $normalizedStatus)), 'craft-export-csv');
        } else {
            // Default to null which will use Craft's default (enabled only)
            $query->status(null);
            Craft::info('getEntriesById: Using default status filter (enabled only)', 'craft-export-csv');
        }

        $entries = $query->all();

        // DEBUG: Log result
        Craft::info(sprintf('getEntriesById: Retrieved %d entries (expected %d)', count($entries), count($ids)), 'craft-export-csv');

        return $entries;
    }

    /**
     * Set this class properties of fields to be used by other function
     *
     * @param string @sectionHandle
     * @return void
     */
    public function setEntryFields($sectionHandle)
    {
        $this->_entryFields = $this->getAllFields($sectionHandle);
    }

    /**
     * Write the head of all the field in a csv file
     *
     * @param array $fields
     * @param string $filename
     * @return void
     */
    public function writeHeader($fields, $exportFile)
    {
        $headers = [];
        foreach ($fields as $field) {
            $headers[] = (string) ($field['name'] ?? '');
        }
        fputs($exportFile, "\xEF\xBB\xBF"); // UTF-8 BOM !!!!!
        self::putCsvRow($exportFile, $headers);
    }

    /**
     * Deletes an export's previous report, once a new one has replaced it.
     *
     * @param array $export The export as it was before the new report
     * @param string $newFilename
     * @return void
     */
    public function deleteOldReport(array $export, string $newFilename)
    {
        $filename = $export['lastSavedFilename'] ?? null;
        $path = $this->getReportPath($filename);
        if ($path === null || $filename === $newFilename || !is_file($path)) {
            return;
        }

        // A duplicated export starts out pointing at the original's report
        $plugin = CraftExportCsv::getInstance();
        foreach ($plugin->getSettings()->exports ?? [] as $other) {
            if ($other['id'] !== $export['id'] && $plugin->reportState->apply($other)['lastSavedFilename'] === $filename) {
                return;
            }
        }

        unlink($path);
    }
}
