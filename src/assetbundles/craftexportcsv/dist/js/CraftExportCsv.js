/**
 * craft-export-csv plugin for Craft CMS
 *
 * craft-export-csv JS
 *
 * @author    KFFEIN
 * @copyright Copyright (c) 2018 KFFEIN
 * @link      http://kffein.com
 * @package   CraftExportCsv
 * @since     1.0.1
 */

// Reports are built by the queue, after the page has loaded. While one is in
// progress, check on it and update the page when it's done.
(function() {
  var INTERVAL = 2000;

  function t(key) {
    return Craft.t('craft-export-csv', key);
  }

  function update(row, report) {
    var wasGenerating = row.dataset.status === 'generating';
    var generating = report.status === 'generating';
    var isNew = String(report.batch) !== row.dataset.batch;
    var message = row.querySelector('[data-report-status]');
    var generate = row.querySelector('[data-generate]');
    var download = row.querySelector('[data-download]');

    generate.disabled = generating;
    generate.classList.toggle('disabled', generating);

    download.classList.toggle('disabled', !report.fileExists);
    if (report.fileExists) {
      download.removeAttribute('aria-disabled');
      download.removeAttribute('tabindex');
    }
    download.textContent = t(generating && report.fileExists ? 'download-previous-button' : 'download-button');

    if (!generating && wasGenerating) {
      if (report.status === 'failed') {
        message.textContent = t('generate-failed');
      } else {
        message.textContent = t(isNew ? 'report-ready' : 'nothing-to-export');
      }
    }
    message.classList.toggle('error', report.status === 'failed');

    if (!generating) {
      row.querySelector('[data-last-export]').textContent = report.lastExport || 'none';
      row.dataset.batch = report.batch;
    }
    row.dataset.status = report.status || '';
  }

  function check() {
    var rows = document.querySelectorAll('.reports-section[data-status="generating"]');
    if (!rows.length) {
      return;
    }

    Craft.sendActionRequest('GET', 'craft-export-csv/reports/status', {params: {dontExtendSession: 1}})
      .then(function(response) {
        rows.forEach(function(row) {
          var report = response.data.reports[row.dataset.exportId];
          if (report) {
            update(row, report);
          }
        });
      })
      .catch(function() {
        // Try again: the site may be restarting
      })
      .then(function() {
        setTimeout(check, INTERVAL);
      });
  }

  document.addEventListener('DOMContentLoaded', function() {
    setTimeout(check, INTERVAL);
  });
})();
