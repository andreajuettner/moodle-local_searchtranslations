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
 * Scheduled task to enrich search index with translations.
 *
 * @package    local_searchtranslations
 * @copyright  2026 Andrea Juettner
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_searchtranslations\task;

defined('MOODLE_INTERNAL') || die();

/**
 * Task that enriches the simpledb search index with translations from filter_translations.
 */
class enrich_index extends \core\task\scheduled_task {

    /** Marker to identify already-enriched entries. */
    const MARKER = '[searchtranslations]';

    /**
     * Return the task name.
     */
    public function get_name() {
        return get_string('taskenrichindex', 'local_searchtranslations');
    }

    /**
     * Execute the task.
     */
    public function execute() {
        $this->enrich();
    }

    /**
     * Run the enrichment process.
     *
     * @param bool $verbose Whether to output progress messages.
     * @return array Stats with keys: updated, skipped, total.
     */
    public function enrich(bool $verbose = false): array {
        global $DB;

        $stats = ['updated' => 0, 'skipped' => 0, 'total' => 0];

        // Check if the search index table exists.
        $tables = $DB->get_tables();
        if (!in_array('search_simpledb_index', $tables)) {
            if ($verbose) {
                mtrace(get_string('nosearchindex', 'local_searchtranslations'));
            }
            return $stats;
        }

        // Load all translations into memory, grouped by md5key.
        // Structure: [md5key => [lang => substitutetext, ...]].
        $translations = $this->load_translations();
        if (empty($translations)) {
            if ($verbose) {
                mtrace(get_string('notranslations', 'local_searchtranslations'));
            }
            return $stats;
        }

        if ($verbose) {
            mtrace(get_string('enriching', 'local_searchtranslations'));
            mtrace('  Loaded ' . count($translations) . ' unique translation keys.');
        }

        // Process search index entries in batches.
        $batchsize = 500;
        $offset = 0;

        while (true) {
            $records = $DB->get_records_sql(
                "SELECT id, title, content, description1
                   FROM {search_simpledb_index}
                  ORDER BY id",
                [],
                $offset,
                $batchsize
            );

            if (empty($records)) {
                break;
            }

            foreach ($records as $record) {
                $stats['total']++;

                // Skip already enriched entries.
                if (strpos($record->description1 ?? '', self::MARKER) !== false) {
                    $stats['skipped']++;
                    continue;
                }

                // Collect translations for this document's title and content.
                $doctranslations = $this->find_translations($record->title, $record->content, $translations);

                if (!empty($doctranslations)) {
                    // Append translations as plain text after the marker.
                    // The renderer will strip everything from the marker onwards before display.
                    $translationtext = self::MARKER . ' ' . implode(' ', $doctranslations);

                    // Append to description1.
                    $existing = trim($record->description1 ?? '');
                    $newdesc = $existing ? $existing . ' ' . $translationtext : $translationtext;

                    $DB->set_field('search_simpledb_index', 'description1', $newdesc, ['id' => $record->id]);
                    $stats['updated']++;
                } else {
                    // Mark as processed even if no translations found, to avoid re-checking.
                    $existing = trim($record->description1 ?? '');
                    $newdesc = $existing ? $existing . ' ' . self::MARKER : self::MARKER;
                    $DB->set_field('search_simpledb_index', 'description1', $newdesc, ['id' => $record->id]);
                    $stats['skipped']++;
                }
            }

            $offset += $batchsize;

            if ($verbose && $stats['total'] % 2000 === 0) {
                mtrace('  Processed ' . $stats['total'] . ' documents...');
            }
        }

        if ($verbose) {
            mtrace(get_string('enrichcomplete', 'local_searchtranslations', (object) $stats));
        }

        return $stats;
    }

    /**
     * Load all translations from filter_translations into memory.
     *
     * @return array Keyed by md5key, value is array of [lang => text].
     */
    private function load_translations(): array {
        global $DB;

        $translations = [];

        $records = $DB->get_recordset('filter_translations', null, '', 'md5key, targetlanguage, substitutetext');
        foreach ($records as $record) {
            if (empty($record->substitutetext)) {
                continue;
            }
            $translations[$record->md5key][$record->targetlanguage] = $record->substitutetext;
        }
        $records->close();

        return $translations;
    }

    /**
     * Find translations for a document's title and content.
     *
     * @param string $title The document title.
     * @param string $content The document content.
     * @param array $translations The loaded translations array.
     * @return array List of translation texts to append.
     */
    private function find_translations(string $title, string $content, array $translations): array {
        $result = [];

        // Look up title translations.
        if (!empty($title)) {
            $titlehash = md5($title);
            if (isset($translations[$titlehash])) {
                foreach ($translations[$titlehash] as $lang => $text) {
                    $result[] = $text;
                }
            }
        }

        // Look up content translations.
        // Content can be long, so also try the first 500 chars (some translations use trimmed text).
        if (!empty($content)) {
            $contenthash = md5($content);
            if (isset($translations[$contenthash])) {
                foreach ($translations[$contenthash] as $lang => $text) {
                    // Strip HTML for cleaner index.
                    $cleantext = strip_tags($text);
                    if (!empty($cleantext)) {
                        $result[] = $cleantext;
                    }
                }
            }
        }

        return $result;
    }
}
