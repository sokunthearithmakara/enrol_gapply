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
use context_system;
use enrol_gapply\local\applicant;
use external_api;
use external_function_parameters;
use external_single_structure;
use external_value;
use moodle_exception;

/**
 * Submit an application of the current user, from the Moodle App.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class apply extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Enrol instance id'),
            'applytext' => new external_value(PARAM_RAW, 'Application text, in HTML', VALUE_DEFAULT, ''),
            'draftitemid' => new external_value(PARAM_INT, 'Draft area with the attachments, 0 for none', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Submit an application.
     *
     * @param int $instanceid
     * @param string $applytext
     * @param int $draftitemid
     * @return array
     */
    public static function execute(int $instanceid, string $applytext = '', int $draftitemid = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'applytext' => $applytext,
            'draftitemid' => $draftitemid,
        ]);

        // Applicants can't access the course yet, so its context can't be validated.
        self::validate_context(context_system::instance());
        $instance = applicant::get_instance($params['instanceid']);

        // The app repeats a request when the response got lost. The application is in, so that is a success.
        if (applicant::get_application($instance)) {
            return ['status' => true];
        }

        if (is_enrolled(context_course::instance($instance->courseid), null, '', true)) {
            throw new moodle_exception('alreadyenrolled', 'enrol_gapply');
        }
        $block = applicant::get_block_reason($instance);
        if ($block) {
            throw new moodle_exception('applicationrefused', 'enrol_gapply', '', html_to_text($block['message'], 0, false));
        }

        $requirements = applicant::get_requirements($instance);
        $text = $requirements['showtext'] ? clean_text($params['applytext'], FORMAT_HTML) : '';
        $draftitemid = $requirements['showfiles'] ? $params['draftitemid'] : 0;
        applicant::validate($instance, $text, $draftitemid);
        applicant::submit($instance, $text, $draftitemid);

        return ['status' => true];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_BOOL, 'Whether the application was submitted'),
        ]);
    }
}
