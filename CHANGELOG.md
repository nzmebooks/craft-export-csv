# craft-export-csv Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](http://keepachangelog.com/) and this project adheres to [Semantic Versioning](http://semver.org/).

## 5.4.3 - 2026-12-25
### Added
- The reports page now shows when a report is being generated, and enables the download button when it's ready. Before, the page had to be refreshed. It also shows when a report couldn't be generated.

### Fixed
- Generating a report when there's nothing to export no longer replaces the current report with an empty one. For exports that expire their entries, that could delete the only copy.
- Entries waiting to be expired are left out of the next report, so generating again straight away can't replace the report they're in.

## 5.4.2 - 2026-12-25
### Fixed
- Reports can be generated when `allowAdminChanges` is off. The latest filename, date and batch number were saved to project config, which Craft refuses in that case. They're now kept in `storage/reports/.data/`, so a deploy no longer resets them either. Existing values are used until the next report.
- The previous report is only deleted once the new one is complete, so a failed run no longer loses it.
- Entries are only expired once they're in a completed report. Before, a run that failed part-way could expire entries that no report contained.
- Retrying an export job no longer adds its rows twice.
- Generating a duplicated export no longer deletes the original's report.

## 5.4.1 - 2026-12-25
### Security
- The export filename can no longer contain a path. Reports are only ever read from, written to and deleted inside `storage/reports/`, so a filename such as `../../web/x.php` can't write, overwrite or read a file elsewhere (path traversal / arbitrary file write). Filenames are validated when settings are saved and again before a report is generated.
- The action controllers now require a control panel request and the `accessPlugin-craft-export-csv` permission. Previously any logged-in user could reach them.
- Generating, duplicating and deleting an export are now POST-only and CSRF-protected; the control panel buttons submit forms instead of following links.
- CSV cells that begin with `= + - @` are prefixed with `'` so a spreadsheet does not run them as a formula (CSV injection). Plain and phone-style numbers are left unchanged.

## 5.4.0 - 2026-02-10
### Fix
- Ensure saving plugin config still works with Craft CMS 5.9

## 5.3.0 - 2026-01-28
### Added
- Allow custom date formatting using the syntax `{fieldHandle:format}`

## 5.2.0 - 2025-11-12
### Fix
- Ensure we process statuses correctly.
- Add ability to dedup records by a field id

## 5.1.2 - 2025-02-04
### Fix
- Guard against expireEntries not being an array.

## 5.1.1 - 2024-11-06
### Fix
- Ensure we get all expired entries from the section to exclude entries from export.

## 5.1.0 - 2024-09-14
### Added
- Add ability to specify section handle and field handle to use to exclude entries from export. This is needed to allow us to export those schools that have not placed any FIS orders.

## 5.0.1 - 2024-08-12
### Added
- getSections is now getEntries

## 5.0.0 - 2024-08-11
### Added
- Convert to craft-5 using craftcms/rector

## 4.4.0 - 2024-04-08
### Added
- Allow the entry id to be used in contact handle

## 4.3.0 - 2024-02-27
### Added
- Fork this plugin as nzmebooks/craft-export-csv as we want to introduce functionality specific to
sites run by meBooks, namely the ability to export eventRegiestrations that are releated to a certain event.

## 4.2.2 - 2024-02-25
### Fix
- Fix duplication

## 4.2.1 - 2024-02-25
### Added
- For `eventRegistration` section, allow the user to filter by choosing an entry from the 'events' section

## 4.2.0 - 2022-12-19
### Added
- Allow use of {batch} in filename

## 4.1.1 - 2022-12-14
### Fix
- Ensure composer.json version matches tag

## 4.1.0 - 2022-12-14
### Added
- Allow editing of a previously-created export
- Allow an export to be duplicated
- Include a name for the export and reformat reports screen
- Allow empty field values
- Allow exported entries to be expired
### Fix
- Assignment operator should be equality operator

## 4.0.0 - 2022-12-11
### Added
- Convert to craft-4 using craftcms/rector
- Add .editorconfig
- Bump to 4.0.0
### Fix
- Fix typo
- Ensure editableTableField is visible in craft-4
-  Standardise formatting

## 1.1.1 - 2020-11-16
### Added
- Add support for Craft 3.6

## 1.0.13 - 2021-03-10
### Fix
- Fix compatibility issues with Craft CMS 3.4.x

## 1.0.12 - 2020-11-16
### Fix
- Change composer version

## 1.0.11 - 2020-11-16
### Fix
- Fix namespace for composer v2 compliance

## 1.0.10 - 2020-08-28
### Fix
- Update package configuration

## 1.0.9 - 2020-08-28
### Fix
- Fix controllers errors
- Update UI for Craft 3.5

## 1.0.8 - 2019-04-24
### Added
- Add support for entries status

## 1.0.7 - 2019-04-24
### Added
- Add support for assets. Return the url of the first one.
- Add support for multisites.

## 1.0.6 - 2018-12-10
### Fix
- Fix array/object export fields data. Convert to string with json_encode()

## 1.0.5 - 2018-11-28
### Fix
- Update README.md

## 1.0.4 - 2018-11-05
### Fix
- Fix minor error if the number of rows was empty.
- Fix translation error.

## 1.0.3 - 2018-10-29
### Fix
- Changed temporary file location. Recomanded to regenerate all existing exports.
- Generating existing reports now update it by removing the old one.
- Fixed error with custom handle.

## 1.0.2 - 2018-10-10
### Fix
- Fixed filename variable conversion
- Fixed download location minor bugs
- Fixed reports sections error when exports list is empty

## 1.0.1 - 2018-10-10
### Added
- Initial release
