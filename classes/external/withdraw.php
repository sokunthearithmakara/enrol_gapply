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

use context_system;
use enrol_gapply\local\applicant;
use external_api;
use external_function_parameters;
use external_single_structure;
use external_value;

/**
 * Withdraw the application of the current user, from the Moodle App.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class withdraw extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Enrol instance id'),
            'reason' => new external_value(PARAM_RAW, 'Why they withdraw, in plain text', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Withdraw the application.
     *
     * @param int $instanceid
     * @param string $reason
     * @return array
     */
    public static function execute(int $instanceid, string $reason = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'instanceid' => $instanceid,
            'reason' => $reason,
        ]);

        // Applicants can't access the course yet, so its context can't be validated.
        self::validate_context(context_system::instance());
        applicant::withdraw(applicant::get_instance($params['instanceid']), $params['reason']);

        return ['status' => true];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'status' => new external_value(PARAM_BOOL, 'Whether the application was withdrawn'),
        ]);
    }
}
