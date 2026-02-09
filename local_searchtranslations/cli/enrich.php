<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * CLI script to enrich the search index with translations.
 *
 * Usage: php local/searchtranslations/cli/enrich.php [--reset]
 *
 * @package    local_searchtranslations
 * @copyright  2026 Andrea Juettner
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/clilib.php');

list($options, $unrecognized) = cli_get_params(
    ['reset' => false, 'help' => false],
    ['r' => 'reset', 'h' => 'help']
);

if ($unrecognized) {
    $unrecognized = implode("\n  ", $unrecognized);
    cli_error(get_string('cliunknowoption', 'admin', $unrecognized));
}

if ($options['help']) {
    $help = <<<EOT
Enrich the search index with translations from filter_translations.

Options:
-r, --reset   Remove existing translation enrichments and re-process all entries.
-h, --help    Show this help.

Example:
  php local/searchtranslations/cli/enrich.php
  php local/searchtranslations/cli/enrich.php --reset

EOT;
    mtrace($help);
    exit(0);
}

// Reset if requested.
if ($options['reset']) {
    mtrace('Resetting enrichment markers...');
    $marker = \local_searchtranslations\task\enrich_index::MARKER;

    // Remove the marker and translation text from description1.
    $records = $DB->get_recordset_sql(
        "SELECT id, description1 FROM {search_simpledb_index} WHERE description1 LIKE ?",
        ['%' . $DB->sql_like_escape($marker) . '%']
    );

    $count = 0;
    foreach ($records as $record) {
        $pos = strpos($record->description1, $marker);
        if ($pos !== false) {
            $cleaned = trim(substr($record->description1, 0, $pos));
            $DB->set_field('search_simpledb_index', 'description1', $cleaned, ['id' => $record->id]);
            $count++;
        }
    }
    $records->close();
    mtrace("Reset $count entries.");
}

// Run the enrichment.
$task = new \local_searchtranslations\task\enrich_index();
$stats = $task->enrich(true);

exit(0);
