<?php
/**
 * craft-export-csv plugin for Craft CMS
 *
 * @link      https://mebooks.co.nz
 */

namespace kffein\craftexportcsv\services;

use Craft;
use craft\base\Component;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\queue\Queue;
use kffein\craftexportcsv\CraftExportCsv;

/**
 * What changes each time a report is generated: the latest filename, its date,
 * the batch number, the run in progress and the entries still to be expired.
 *
 * This isn't a setting, so it's kept beside the reports instead of in project
 * config. Craft refuses project config changes when allowAdminChanges is off,
 * and a deploy overwrites them.
 *
 * Files are named after a hash of the export ID, and sit in a folder that
 * getReportPath() can't return, so they can't be downloaded as a report.
 */
class ReportState extends Component
{
    /**
     * Returns the export as an array, with its latest runtime values applied.
     * Values saved in the settings by earlier versions are the starting point.
     */
    public function apply($export): array
    {
        $export = is_array($export) ? $export : $export->toArray();
        $state = $this->read((string) $export['id']);

        $export['lastSavedFilename'] = $state['filename'] ?? $export['lastSavedFilename'] ?? null;
        $export['dateUpdated'] = $state['dateUpdated'] ?? $export['dateUpdated'] ?? null;
        $export['batch'] = max((int) ($state['batch'] ?? 0), (int) ($export['batch'] ?? 0));

        return $export;
    }

    public function read(string $exportId): array
    {
        $path = $this->statePath($exportId);

        return is_file($path) ? Json::decode((string) file_get_contents($path)) ?? [] : [];
    }

    public function write(string $exportId, array $state): void
    {
        $this->writeFile($this->statePath($exportId), Json::encode($state));
    }

    /**
     * Runs a callback while no other request or job can change this export's state.
     */
    public function lock(string $exportId, callable $callback): void
    {
        $mutex = Craft::$app->getMutex();
        $name = 'craft-export-csv-' . sha1($exportId);
        if (!$mutex->acquire($name, 30)) {
            throw new \RuntimeException('Another process is updating this export. Please try again.');
        }

        try {
            $callback();
        } finally {
            $mutex->release($name);
        }
    }

    /**
     * Whether a run is the one in progress. It isn't once its report is
     * complete, or once a newer run has replaced it.
     */
    public function isPending(string $exportId, string $runId): bool
    {
        return ($this->read($exportId)['pending']['runId'] ?? null) === $runId;
    }

    /**
     * How the latest run is going: 'generating', 'failed', or null if none is
     * in progress.
     */
    public function getRunStatus(string $exportId): ?string
    {
        $pending = $this->read($exportId)['pending'] ?? null;
        if ($pending === null) {
            return null;
        }

        // The jobs are still being queued, or the run was started by 5.4.2
        if (!isset($pending['jobIds'])) {
            return time() - ($pending['startedAt'] ?? 0) < 300 ? 'generating' : 'failed';
        }

        $queue = Craft::$app->getQueue();
        $active = false;
        foreach ($pending['jobIds'] as $jobId) {
            $status = $queue->status($jobId);
            if ($status === Queue::STATUS_FAILED) {
                return 'failed';
            }
            $active = $active || $status !== Queue::STATUS_DONE;
        }

        if ($active) {
            return 'generating';
        }

        // The jobs are gone. Look again, as the last one may only just have
        // finished; if the run is still in progress, it was cancelled.
        return $this->isPending($exportId, $pending['runId']) ? 'failed' : null;
    }

    /**
     * Records that entries in the current report no longer need expiring.
     */
    public function finishExpiring(string $exportId, array $entriesId): void
    {
        $this->lock($exportId, function() use ($exportId, $entriesId) {
            $state = $this->read($exportId);
            $state['expiring'] = array_values(array_diff($state['expiring'] ?? [], $entriesId));
            $this->write($exportId, $state);
        });
    }

    public function writePart(string $exportId, string $runId, int $index, array $part): void
    {
        $this->writeFile($this->partPath($exportId, $runId, $index), Json::encode($part));
    }

    public function hasPart(string $exportId, string $runId, int $index): bool
    {
        return is_file($this->partPath($exportId, $runId, $index));
    }

    public function readPart(string $exportId, string $runId, int $index): array
    {
        return Json::decode((string) file_get_contents($this->partPath($exportId, $runId, $index)));
    }

    public function deleteParts(string $exportId): void
    {
        FileHelper::removeDirectory($this->folder() . '/' . sha1($exportId));
    }

    private function folder(): string
    {
        return CraftExportCsv::getInstance()->reportsService->getReportsFolder() . '/.data';
    }

    private function statePath(string $exportId): string
    {
        return $this->folder() . '/' . sha1($exportId) . '.json';
    }

    private function partPath(string $exportId, string $runId, int $index): string
    {
        return $this->folder() . '/' . sha1($exportId) . '/' . sha1($runId) . '-' . $index . '.json';
    }

    /**
     * Writes to a temporary file first, so a reader never sees half a file.
     */
    private function writeFile(string $path, string $contents): void
    {
        FileHelper::createDirectory(dirname($path));
        $temp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temp, $contents) !== strlen($contents) || !rename($temp, $path)) {
            throw new \RuntimeException('Could not write the export’s data file.');
        }
    }
}
