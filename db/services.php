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
 * Web services definition.
 *
 * @package    enrol_gapply
 * @copyright  2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'enrol_gapply_add_group_members' => [
        'classname'   => 'core_group_external',
        'methodname'  => 'add_group_members',
        'classpath'   => 'group/externallib.php',
        'description' => 'Adds group members.',
        'type'        => 'write',
        'ajax'        => true,
        'capabilities' => 'moodle/course:managegroups',
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_delete_group_members' => [
        'classname'   => 'core_group_external',
        'methodname'  => 'delete_group_members',
        'classpath'   => 'group/externallib.php',
        'description' => 'Deletes group members.',
        'type'        => 'write',
        'ajax'        => true,
        'capabilities' => 'moodle/course:managegroups',
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_create_groups' => [
        'classname'   => 'core_group_external',
        'methodname'  => 'create_groups',
        'classpath'   => 'group/externallib.php',
        'description' => 'Creates new groups.',
        'type'        => 'write',
        'ajax'        => true,
        'capabilities' => 'moodle/course:managegroups',
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_assign_grouping' => [
        'classname'   => 'core_group_external',
        'methodname'  => 'assign_grouping',
        'classpath'   => 'group/externallib.php',
        'description' => 'Assign groups to groupings.',
        'type'        => 'write',
        'ajax'        => true,
        'capabilities' => 'moodle/course:managegroups',
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_course_groupings' => [
        'classname'   => 'core_group_external',
        'methodname'  => 'get_course_groupings',
        'classpath'   => 'group/externallib.php',
        'description' => 'Returns all groupings in specified course.',
        'type'        => 'read',
        'ajax'        => true,
        'capabilities' => 'moodle/course:managegroups',
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_manage_applications' => [
        'classname'   => 'enrol_gapply\external',
        'methodname'  => 'manage_applications',
        'description' => 'Manage applications (approve, reject, waitlist, delete, withdraw).',
        'type'        => 'write',
        'ajax'        => true,
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_user_summary' => [
        'classname'   => 'enrol_gapply\external',
        'methodname'  => 'get_user_summary',
        'description' => 'Internal: used by the manage page. Get user summary HTML.',
        'type'        => 'read',
        'ajax'        => true,
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_roles_and_dates' => [
        'classname'   => 'enrol_gapply\external',
        'methodname'  => 'get_roles_and_dates',
        'description' => 'Get roles and dates for an instance.',
        'type'        => 'read',
        'ajax'        => true,
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_applications' => [
        'classname'   => 'enrol_gapply\external',
        'methodname'  => 'get_applications',
        'description' => 'Internal: used by the manage page. Get applications for an instance.',
        'type'        => 'read',
        'ajax'        => true,
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_groups' => [
        'classname'   => 'enrol_gapply\external',
        'methodname'  => 'get_groups',
        'description' => 'Get groups for a course.',
        'type'        => 'read',
        'ajax'        => true,
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_application_info' => [
        'classname'   => 'enrol_gapply\external',
        'methodname'  => 'get_application_info',
        'description' => 'Internal: used by the manage page. Get basic info and attachments for a specific application.',
        'type'        => 'read',
        'ajax'        => true,
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_status_counts' => [
        'classname'   => 'enrol_gapply\external',
        'methodname'  => 'get_status_counts',
        'description' => 'Get application counts grouped by status.',
        'type'        => 'read',
        'ajax'        => true,
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_list_applications' => [
        'classname'   => 'enrol_gapply\external\list_applications',
        'description' => 'List applications as JSON for a course, an enrolment instance or the whole site, '
            . 'with filters and polling by time modified.',
        'type'        => 'read',
        'capabilities' => 'enrol/gapply:manage',
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_application' => [
        'classname'   => 'enrol_gapply\external\get_application',
        'description' => 'Get one application as JSON, with its text, outcome message and files.',
        'type'        => 'read',
        'capabilities' => 'enrol/gapply:manage',
        //'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_get_application_state' => [
        'classname' => 'enrol_gapply\external\applicant',
        'methodname' => 'get_state',
        'description' => 'Get application settings, prerequisites and status for the current applicant.',
        'type' => 'read',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_submit_application' => [
        'classname' => 'enrol_gapply\external\applicant',
        'methodname' => 'submit',
        'description' => 'Submit an application for the current user without enrolling them.',
        'type' => 'write',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_withdraw_application' => [
        'classname' => 'enrol_gapply\external\applicant',
        'methodname' => 'withdraw',
        'description' => 'Withdraw an eligible application owned by the current user.',
        'type' => 'write',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_manager_list' => [
        'classname' => 'enrol_gapply\external\manager',
        'methodname' => 'list_pending',
        'description' => 'List pending applications in an authorized course or enrolment instance.',
        'type' => 'read',
        'capabilities' => 'enrol/gapply:manage',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_manager_get_application' => [
        'classname' => 'enrol_gapply\external\manager',
        'methodname' => 'get_application',
        'description' => 'Review an application in its authorized enrolment instance.',
        'type' => 'read',
        'capabilities' => 'enrol/gapply:manage',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
    'enrol_gapply_manager_approve' => [
        'classname' => 'enrol_gapply\external\manager',
        'methodname' => 'approve',
        'description' => 'Approve one pending application in an authorized enrolment instance.',
        'type' => 'write',
        'capabilities' => 'enrol/gapply:manage',
        'services' => [MOODLE_OFFICIAL_MOBILE_SERVICE],
    ],
];

$services = [
    'Enrollment application API' => [
        'shortname' => 'enrol_gapply_api',
        'functions' => [
            'enrol_gapply_list_applications',
            'enrol_gapply_get_application',
            'enrol_gapply_get_status_counts',
            'enrol_gapply_manage_applications',
            'core_user_get_users_by_field',
        ],
        'enabled' => 0,
        'restrictedusers' => 1,
        'downloadfiles' => 1,
    ],
];
