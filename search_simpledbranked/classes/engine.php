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
 * Simple DB search engine with relevance-based ranking.
 *
 * Extends simpledb to add PostgreSQL ts_rank ordering so that title matches
 * appear before content matches, and content matches before description matches.
 *
 * @package    search_simpledbranked
 * @copyright  2026 Andrea Juettner
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace search_simpledbranked;

defined('MOODLE_INTERNAL') || die();

class engine extends \search_simpledb\engine {

    /**
     * Executes a search query with relevance-based ranking on PostgreSQL.
     *
     * Title matches are weighted highest (A=1.0), then content (B=0.4),
     * then description1 (C=0.2), then description2 (D=0.1).
     *
     * For non-PostgreSQL databases, falls back to the parent implementation.
     *
     * @param  \stdClass $filters Containing query and filters.
     * @param  array $usercontexts Contexts where the user has access.
     * @param  int $limit The maximum number of results to return.
     * @return \core_search\document[] Results or false if no results
     */
    public function execute_query($filters, $usercontexts, $limit = 0) {
        global $DB, $USER;

        // Only use ranked query for PostgreSQL with a search term.
        if ($DB->get_dbfamily() !== 'postgres' || empty($filters->q)) {
            return parent::execute_query($filters, $usercontexts, $limit);
        }

        $serverstatus = $this->is_server_ready();
        if ($serverstatus !== true) {
            throw new \core_search\engine_exception('engineserverstatus', 'search');
        }

        if (empty($limit)) {
            $limit = \core_search\manager::MAX_RESULTS;
        }

        $params = [];
        $ands = [];

        // Get results only available for the current user.
        $ands[] = '(owneruserid = ? OR owneruserid = ?)';
        $params[] = \core_search\manager::NO_OWNER_ID;
        $params[] = $USER->id;

        // Restrict to contexts where the user can access.
        if ($usercontexts && is_array($usercontexts)) {
            $allcontexts = [];
            foreach ($usercontexts as $areaid => $areacontexts) {
                if (!empty($filters->areaids) && !in_array($areaid, $filters->areaids)) {
                    continue;
                }
                foreach ($areacontexts as $contextid) {
                    $allcontexts[$contextid] = $contextid;
                }
            }
            if (empty($allcontexts)) {
                return [];
            }

            list($contextsql, $contextparams) = $DB->get_in_or_equal($allcontexts);
            $ands[] = 'contextid ' . $contextsql;
            $params = array_merge($params, $contextparams);
        }

        // Course id filter.
        if (!empty($filters->courseids)) {
            list($conditionsql, $conditionparams) = $DB->get_in_or_equal($filters->courseids);
            $ands[] = 'courseid ' . $conditionsql;
            $params = array_merge($params, $conditionparams);
        }

        // Area id filter.
        if (!empty($filters->areaids)) {
            list($conditionsql, $conditionparams) = $DB->get_in_or_equal($filters->areaids);
            $ands[] = 'areaid ' . $conditionsql;
            $params = array_merge($params, $conditionparams);
        }

        if (!empty($filters->title)) {
            $ands[] = $DB->sql_like('title', '?', false, false);
            $params[] = $filters->title;
        }

        if (!empty($filters->timestart)) {
            $ands[] = 'modified >= ?';
            $params[] = $filters->timestart;
        }
        if (!empty($filters->timeend)) {
            $ands[] = 'modified <= ?';
            $params[] = $filters->timeend;
        }

        // Full-text search with ts_rank ordering.
        $ands[] = "(" .
            "to_tsvector('simple', title) @@ plainto_tsquery('simple', ?) OR " .
            "to_tsvector('simple', content) @@ plainto_tsquery('simple', ?) OR " .
            "to_tsvector('simple', description1) @@ plainto_tsquery('simple', ?) OR " .
            "to_tsvector('simple', description2) @@ plainto_tsquery('simple', ?)" .
            ")";
        $params[] = $filters->q;
        $params[] = $filters->q;
        $params[] = $filters->q;
        $params[] = $filters->q;

        $where = implode(' AND ', $ands);

        // Build ranked query: title matches first (weight A=1.0), content (B=0.4),
        // description1 (C=0.2), description2 (D=0.1).
        // IMPORTANT: ts_rank param must come FIRST because PostgreSQL numbers
        // placeholders ($1, $2...) in order of appearance in SQL text,
        // and the SELECT clause comes before the WHERE clause.
        $rankparams = [$filters->q];
        $allparams = array_merge($rankparams, $params);

        $sql = "SELECT *,
                    ts_rank(
                        setweight(to_tsvector('simple', COALESCE(title, '')), 'A') ||
                        setweight(to_tsvector('simple', COALESCE(content, '')), 'B') ||
                        setweight(to_tsvector('simple', COALESCE(description1, '')), 'C') ||
                        setweight(to_tsvector('simple', COALESCE(description2, '')), 'D'),
                        plainto_tsquery('simple', ?)
                    ) AS relevance
                FROM {search_simpledb_index}
                WHERE {$where}
                ORDER BY relevance DESC, modified DESC";

        $documents = $DB->get_records_sql($sql, $allparams, 0, $limit);

        // Count total results (without the ts_rank column, so use only WHERE params).
        $countsql = "SELECT COUNT(*) FROM {search_simpledb_index} WHERE {$where}";
        $this->totalresults = $DB->count_records_sql($countsql, $params);

        $numgranted = 0;
        $docs = [];
        foreach ($documents as $docdata) {
            if ($docdata->owneruserid != \core_search\manager::NO_OWNER_ID && $docdata->owneruserid != $USER->id) {
                continue;
            }

            if (!$searcharea = $this->get_search_area($docdata->areaid)) {
                $this->totalresults--;
                continue;
            }

            // Switch id back to the document id.
            $docdata->id = $docdata->docid;
            unset($docdata->docid);
            unset($docdata->relevance); // Remove our computed column.

            $access = $searcharea->check_access($docdata->itemid);
            switch ($access) {
                case \core_search\manager::ACCESS_DELETED:
                    $this->delete_by_id($docdata->id);
                    $this->totalresults--;
                    break;
                case \core_search\manager::ACCESS_DENIED:
                    $this->totalresults--;
                    break;
                case \core_search\manager::ACCESS_GRANTED:
                    $numgranted++;
                    $docs[] = $this->to_document($searcharea, (array)$docdata);
                    break;
            }

            if ($numgranted >= $limit) {
                $docs = array_slice($docs, 0, $limit, true);
                break;
            }
        }

        return $docs;
    }
}
