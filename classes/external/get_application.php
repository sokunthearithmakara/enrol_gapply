<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

namespace enrol_gapply\external;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../local/external_compat.php');

use context_course;
use external_api;
use external_function_parameters;
use external_single_structure;
use external_value;
use enrol_gapply\local\application_exporter;

/**
 * Get one application as JSON, with its text, outcome message and files.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_application extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'applicationid' => new external_value(PARAM_INT, 'Application id'),
        ]);
    }

    /**
     * Get an application.
     *
     * @param int $applicationid
     * @return array
     */
    public static function execute(int $applicationid): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), ['applicationid' => $applicationid]);

        // A missing application and one the caller can't manage give the same error, so ids can't be probed.
        $courseid = $DB->get_field('enrol_gapply', 'courseid', ['id' => $params['applicationid']]);
        $context = $courseid ? context_course::instance($courseid, IGNORE_MISSING) : false;
        if (!$context || !has_capability('enrol/gapply:manage', $context)) {
            throw new \moodle_exception('invalidrecord', 'error', '', 'enrol_gapply');
        }
        self::validate_context($context);

        [$select, $joins, $userparams, $identityfields] = application_exporter::get_sql($context);
        $records = $DB->get_records_sql(
            "SELECT $select
               FROM {enrol_gapply} g
             $joins
              WHERE g.id = :applicationid",
            $userparams + ['applicationid' => $params['applicationid']]
        );
        if (!$records) {
            // The applicant's account was deleted.
            throw new \moodle_exception('invalidrecord', 'error', '', 'enrol_gapply');
        }

        return application_exporter::export_records($records, $identityfields, true)[0];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return application_exporter::get_structure(true);
    }
}
