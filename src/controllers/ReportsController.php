<?php
/**
 * Exports Controller
 *
 * @author    Camille Boissel
 * @package   CraftExportCsv
 * @since     1.0.1
 */

namespace kffein\craftexportcsv\controllers;

use kffein\craftexportcsv\CraftExportCsv;
use Craft;
use craft\helpers\ArrayHelper;
use craft\web\Controller;
use craft\helpers\ElementHelper;
use craft\helpers\StringHelper;
use craft\elements\Entry;
use yii\base\InvalidArgumentException;
use yii\web\NotFoundHttpException;

class ReportsController extends Controller
{
    /**
     * The active Plugin class
     *
     * @var Plugin
     */
    public $plugin;

    /**
     * @var kffein\craftexportcsv\models\Settings
     */
    public $settings;

    /**
     * @inheritdoc
     */
    public function init(): void
    {
        /**
         * For unknow reason Craft Controller set request + response to string
         * Manually reset the value fix the problem
         */
        $this->request = Craft::$app->request;
        $this->response = Craft::$app->response;

        $this->plugin = CraftExportCsv::$plugin;
        $this->settings = $this->plugin->getSettings();
    }

    /**
     * Every action needs a control panel request from a user who may use
     * this plugin (Craft's own permission for the plugin's CP section).
     * Logged in alone isn't enough.
     */
    public function beforeAction($action): bool
    {
        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-craft-export-csv');

        return parent::beforeAction($action);
    }

    /**
     *
     * @return \yii\web\Response
     * @throws \yii\base\Exception
     */
    public function actionIndex()
    {
        $section = null;

        // Fetch all exports data to include in the template
        $exportsInfos = [];
        if (!empty($this->settings->exports)) {
            foreach ($this->settings->exports as $export) {
                $export = $this->plugin->reportState->apply($export);
                if ($export['sectionHandle']) {
                    $section = Craft::$app->getEntries()->getSectionByHandle($export['sectionHandle']);
                    $export['section'] = $section;

                    if ($export['entryId'] ?? null) {
                      $entryId = $export['entryId'];

                      $entry = Entry::find()
                      ->id($entryId)
                      ->one();

                      $export['entry'] = $entry;
                    }
                }
                $export['report'] = $this->describeReport($export);
                $exportsInfos[] = $export;
            }
        }

        return $this->renderTemplate('craft-export-csv/reports/index', ['exports' => $exportsInfos]);
    }

    /**
     * What the reports page needs to keep itself up to date while a report is
     * being generated.
     */
    public function actionStatus()
    {
        $this->requireAcceptsJson();

        $reports = [];
        foreach ($this->settings->exports ?? [] as $export) {
            $reports[$export['id']] = $this->describeReport($export);
        }

        return $this->asJson(['reports' => (object) $reports]);
    }

    /**
     *
     * @return \yii\web\Response
     * @throws \yii\base\Exception
     */
    public function actionGenerate()
    {
        // It writes files and can expire entries, so only a POST with a CSRF token
        $this->requirePostRequest();
        $id = Craft::$app->request->getRequiredBodyParam('id');

        // Get the export settings by id
        $export = $this->plugin->exportsService->getExportById($id);
        if (!$export) {
            throw new NotFoundHttpException('Export not found');
        }

        // If for some reason there were no section selected
        if (!$export['sectionHandle']) {
            throw new \Exception('Can\'t start csv generator without section defined');
        }

        // Return an error for empty fields
        if (empty($export['fields'])) {
            Craft::$app->getSession()->setError('There are no field to generate the csv');
            return Craft::$app->controller
                ->redirect('craft-export-csv');
        }

        try {
            if (!$this->plugin->reportsService->generateCsvLines($export)) {
                Craft::$app->getSession()->setNotice(Craft::t('craft-export-csv', 'nothing-to-export'));
                return $this->redirect('craft-export-csv');
            }
        } catch (InvalidArgumentException $e) {
            Craft::$app->getSession()->setError('The export’s file name must be a plain .csv file name. Edit the export and save it again.');
            return $this->redirect('craft-export-csv');
        }

        // Redirect with notice to start the queue
        Craft::$app->getSession()->setNotice('Csv generator started');
        return Craft::$app->controller
                ->redirect('craft-export-csv');
    }

    /**
     * Download generated files by id
     */
    public function actionDownload()
    {
        $id = Craft::$app->request->getRequiredParam('id');

        // Fetch the export by id
        $export = $this->plugin->exportsService->getExportById($id);

        // Only a plain .csv name inside the reports folder is ever read
        $path = $export ? $this->plugin->reportsService->getReportPath($this->plugin->reportState->apply($export)['lastSavedFilename']) : null;
        if ($path === null || !is_file($path)) {
            throw new NotFoundHttpException('Report not found');
        }

        return $this->response->sendFile($path, basename($path), [
            'mimeType' => 'text/csv',
        ]);
    }

    /**
     * Whether a run is in progress, and what there is to download meanwhile.
     */
    private function describeReport($export): array
    {
        // Read before the filename, so that a run which finishes in between is
        // reported on the next request instead of with the old filename
        $status = $this->plugin->reportState->getRunStatus((string) $export['id']);
        $export = $this->plugin->reportState->apply($export);
        $path = $this->plugin->reportsService->getReportPath($export['lastSavedFilename']);

        return [
            'status' => $status,
            'fileExists' => $path !== null && is_file($path),
            'lastExport' => $export['dateUpdated'] ? $this->plugin->exportsService->getDateUpdatedFormated($export['dateUpdated']) : null,
            // Goes up with each completed report
            'batch' => $export['batch'],
        ];
    }

    private function _normalizeSlug(string $slug): string
    {
        // Special case for the homepage
        if ($slug === craft\base\Element::HOMEPAGE_URI) {
            return $slug;
        }

        // Remove HTML tags
        $slug = StringHelper::stripHtml($slug);

        // Remove inner-word punctuation
        $slug = preg_replace('/[\'"‘’“”\[\]\(\)\{\}:]/u', '', $slug);

        // Make it lowercase
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        if (!$generalConfig->allowUppercaseInSlug) {
            $slug = mb_strtolower($slug);
        }

        // Get the "words". Split on anything that is not alphanumeric or allowed punctuation
        // Reference: http://www.regular-expressions.info/unicode.html
        $words = ArrayHelper::filterEmptyStringsFromArray(preg_split('/[^\p{L}\p{N}\p{M}\._\-]+/u', $slug));

        return implode($generalConfig->slugWordSeparator, $words);
    }
}
