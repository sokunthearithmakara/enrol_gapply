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
use external_api;
use external_function_parameters;
use external_multiple_structure;
use external_single_structure;
use external_value;
use external_warnings;
use enrol_gapply\local\application_exporter;
use invalid_parameter_exception;

/**
 * List applications as JSON, for integrations.
 *
 * Lists one course or instance, or the whole site when neither is given. Results are ordered by
 * time modified, so a client can poll with modifiedsince set to the servertime of its last call.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class list_applications extends external_api {
    /** @var int Largest page size. */
    const MAX_PERPAGE = 1000;

    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course id; 0 with instanceid 0 lists the whole site', VALUE_DEFAULT, 0),
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance id, 0 for any', VALUE_DEFAULT, 0),
            'statuses' => new external_multiple_structure(
                new external_value(PARAM_ALPHA, 'Status: ' . implode(', ', application_exporter::STATUSES)),
                'Only these statuses; empty for all',
                VALUE_DEFAULT,
                []
            ),
            'userids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'User id'),
                'Only these applicants; empty for all',
                VALUE_DEFAULT,
                []
            ),
            'modifiedsince' => new external_value(
                PARAM_INT,
                'Only applications changed at or after this time; pass the servertime of the previous call',
                VALUE_DEFAULT,
                0
            ),
            'page' => new external_value(PARAM_INT, 'Page number, from 0', VALUE_DEFAULT, 0),
            'perpage' => new external_value(PARAM_INT, 'Applications per page, at most ' . self::MAX_PERPAGE, VALUE_DEFAULT, 100),
        ]);
    }

    /**
     * List applications.
     *
     * @param int $courseid
     * @param int $instanceid
     * @param string[] $statuses
     * @param int[] $userids
     * @param int $modifiedsince
     * @param int $page
     * @param int $perpage
     * @return array
     */
    public static function execute(
        int $courseid = 0,
        int $instanceid = 0,
        array $statuses = [],
        array $userids = [],
        int $modifiedsince = 0,
        int $page = 0,
        int $perpage = 100
    ): array {
        global $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'instanceid' => $instanceid,
            'statuses' => $statuses,
            'userids' => $userids,
            'modifiedsince' => $modifiedsince,
            'page' => $page,
            'perpage' => $perpage,
        ]);

        if ($params['page'] < 0 || $params['perpage'] < 1 || $params['perpage'] > self::MAX_PERPAGE) {
            throw new invalid_parameter_exception('page must be 0 or more and perpage between 1 and ' . self::MAX_PERPAGE . '.');
        }
        $invalid = array_diff($params['statuses'], application_exporter::STATUSES);
        if ($invalid) {
            throw new invalid_parameter_exception('Unknown status: ' . implode(', ', $invalid) . '.');
        }

        $where = [];
        $sqlparams = [];

        if ($params['instanceid']) {
            $instance = $DB->get_record('enrol', ['id' => $params['instanceid'], 'enrol' => 'gapply'], '*', MUST_EXIST);
            if ($params['courseid'] && (int) $instance->courseid !== $params['courseid']) {
                throw new invalid_parameter_exception('The instance does not belong to the course.');
            }
            $params['courseid'] = (int) $instance->courseid;
            $where[] = 'g.instance = :instanceid';
            $sqlparams['instanceid'] = $instance->id;
        }
        if ($params['courseid']) {
            $context = context_course::instance($params['courseid']);
            $where[] = 'g.courseid = :courseid';
            $sqlparams['courseid'] = $params['courseid'];
        } else {
            $context = context_system::instance();
        }
        self::validate_context($context);
        require_capability('enrol/gapply:manage', $context);

        if ($params['statuses']) {
            [$insql, $inparams] = $DB->get_in_or_equal($params['statuses'], SQL_PARAMS_NAMED, 'status');
            $where[] = "g.status $insql";
            $sqlparams += $inparams;
        }
        if ($params['userids']) {
            [$insql, $inparams] = $DB->get_in_or_equal($params['userids'], SQL_PARAMS_NAMED, 'user');
            $where[] = "g.userid $insql";
            $sqlparams += $inparams;
        }
        if ($params['modifiedsince']) {
            $where[] = 'g.timemodified >= :modifiedsince';
            $sqlparams['modifiedsince'] = $params['modifiedsince'];
        }
        $wheresql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        // Taken before the query, so a change made while it runs is picked up by the next poll.
        $servertime = time();

        [$select, $joins, $userparams, $identityfields] = application_exporter::get_sql($context);
        $total = $DB->count_records_sql(
            "SELECT COUNT(1)
               FROM {enrol_gapply} g
               JOIN {user} u ON u.id = g.userid AND u.deleted = 0
             $wheresql",
            $sqlparams
        );
        $records = $DB->get_records_sql(
            "SELECT $select
               FROM {enrol_gapply} g
             $joins
             $wheresql
           ORDER BY g.timemodified, g.id",
            $userparams + $sqlparams,
            $params['page'] * $params['perpage'],
            $params['perpage']
        );

        return [
            'applications' => application_exporter::export_records($records, $identityfields),
            'total' => $total,
            'servertime' => $servertime,
            'warnings' => [],
        ];
    }

    /**
     * Return structure.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'applications' => new external_multiple_structure(application_exporter::get_structure()),
            'total' => new external_value(PARAM_INT, 'Number of applications matching, across all pages'),
            'servertime' => new external_value(PARAM_INT, 'Server time of this call; pass it as modifiedsince to poll'),
            'warnings' => new external_warnings(),
        ]);
    }
}
