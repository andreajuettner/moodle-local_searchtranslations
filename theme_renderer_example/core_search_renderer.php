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
 * Search renderer override to apply translation filters to search results
 * and strip translation enrichment markers from display.
 *
 * @package    theme_mb2nl
 * @copyright  2026 Andrea Juettner
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace theme_mb2nl\output;

defined('MOODLE_INTERNAL') || die();

class core_search_renderer extends \core_search\output\renderer {

    /**
     * Override render_result to:
     * 1. Apply translation filter to title and content (core uses FORMAT_PLAIN which skips filters).
     * 2. Strip [searchtranslations] enrichment text from description fields before display.
     */
    public function render_result(\core_search\document $doc) {
        $docdata = $doc->export_for_template($this);

        // Get context for filter application.
        $context = \context::instance_by_id($docdata['contextid'], IGNORE_MISSING);
        if (!$context) {
            $context = \context_system::instance();
        }

        // Apply translation filter to title.
        // Undo htmlspecialchars from FORMAT_PLAIN before applying filter (md5 must match raw text).
        $rawtitle = html_entity_decode($docdata['title'], ENT_QUOTES, 'UTF-8');
        $docdata['title'] = format_string($rawtitle, true, ['context' => $context]);

        // Strip translation enrichment from all text fields before display.
        // The marker [searchtranslations] and everything after it gets removed.
        $marker = '[searchtranslations]';
        $escapedmarker = htmlspecialchars($marker, ENT_QUOTES, 'UTF-8');

        foreach (['content', 'description1', 'description2'] as $field) {
            if (empty($docdata[$field])) {
                continue;
            }
            // Try escaped marker first.
            $pos = strpos($docdata[$field], $escapedmarker);
            if ($pos !== false) {
                $spanstart = strrpos(substr($docdata[$field], 0, $pos), '&lt;span');
                $docdata[$field] = trim($spanstart !== false
                    ? substr($docdata[$field], 0, $spanstart)
                    : substr($docdata[$field], 0, $pos));
            }
            // Try plain marker.
            $pos = strpos($docdata[$field], $marker);
            if ($pos !== false) {
                $docdata[$field] = trim(substr($docdata[$field], 0, $pos));
            }
        }

        // Apply translation filter to content and description.
        if (!empty($docdata['content'])) {
            $rawcontent = html_entity_decode($docdata['content'], ENT_QUOTES, 'UTF-8');
            $docdata['content'] = format_string($rawcontent, true, ['context' => $context]);
        }
        if (!empty($docdata['description1'])) {
            $rawdesc = html_entity_decode($docdata['description1'], ENT_QUOTES, 'UTF-8');
            $docdata['description1'] = format_string($rawdesc, true, ['context' => $context]);
        }

        // Limit text fields size.
        $docdata['title'] = shorten_text($docdata['title'], static::SEARCH_RESULT_STRING_SIZE, true);
        $docdata['content'] = $docdata['content'] ? shorten_text($docdata['content'], static::SEARCH_RESULT_TEXT_SIZE, true) : '';
        $docdata['description1'] = $docdata['description1'] ? shorten_text($docdata['description1'], static::SEARCH_RESULT_TEXT_SIZE, true) : '';
        $docdata['description2'] = $docdata['description2'] ? shorten_text($docdata['description2'], static::SEARCH_RESULT_TEXT_SIZE, true) : '';

        return $this->output->render_from_template('core_search/result', $docdata);
    }
}
