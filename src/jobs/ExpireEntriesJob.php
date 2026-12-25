<?php

namespace kffein\craftexportcsv\jobs;

use Craft;
use craft\elements\Entry;
use kffein\craftexportcsv\CraftExportCsv;
use craft\queue\BaseJob;

/**
 * Expires the entries in a completed report, for exports with that option on.
 */
class ExpireEntriesJob extends BaseJob
{
    /**
     * @var int[]
     */
    public $entriesId = [];

    /**
     * @var int|null
     */
    public $siteId;

    /**
     * @var string|null
     */
    public $exportId;

    public function execute($queue): void
    {
        $entries = Entry::find()->id($this->entriesId ?: [0])->siteId($this->siteId)->status(null)->all();
        $expiryDate = new \DateTime('-1 minute');

        foreach ($entries as $i => $entry) {
            // Already expired, e.g. by an earlier attempt at this job
            if (!$entry->expiryDate || $entry->expiryDate > $expiryDate) {
                $entry->expiryDate = $expiryDate;
                if (!Craft::$app->getElements()->saveElement($entry)) {
                    Craft::warning(sprintf('Could not expire exported entry %d: %s', $entry->id, implode(' ', $entry->getFirstErrors())), 'craft-export-csv');
                }
            }
            $this->setProgress($queue, ($i + 1) / count($entries));
        }

        // Not set on jobs queued by 5.4.2
        if ($this->exportId !== null) {
            CraftExportCsv::getInstance()->reportState->finishExpiring($this->exportId, $this->entriesId);
        }
    }

    protected function defaultDescription(): ?string
    {
        return 'Expiring exported entries';
    }
}
