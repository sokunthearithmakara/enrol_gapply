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

use context_course;
use enrol_gapply\local\application;
use enrol_gapply\local\approval;
use external_api;
use external_function_parameters;
use external_multiple_structure;
use external_single_structure;
use external_value;
use invalid_parameter_exception;
use moodle_url;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../local/external_compat.php');

/**
 * Course-scoped, approval-only management for the official Moodle App.
 *
 * @package    enrol_gapply
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class manager extends external_api {
    /** @var int Maximum page size. */
    const MAX_LIMIT = 100;

    /**
     * The same course access and manage capability as manage.php. This is not an enrolment test.
     *
     * @param context_course $context Course context.
     */
    private static function authorize(context_course $context): void {
        if (!isloggedin() || isguestuser()) {
            throw new \require_login_exception('Application management requires an authenticated user.');
        }
        // Check the management capability before invoking course login, which can run enrolment callbacks.
        require_capability('enrol/gapply:manage', $context);
        // For a course this calls require_login($course, false, ..., false, true), the external equivalent.
        self::validate_context($context);
        require_capability('enrol/gapply:manage', $context);
    }

    /**
     * Resolve one authorized course (optionally with an exact instance), never a site-wide scope.
     *
     * @param int $courseid Course ID or zero if derived from the instance.
     * @param int $instanceid Instance ID or zero for the whole course.
     * @return array Course, validated context, and optional instance.
     */
    private static function scope(int $courseid, int $instanceid): array {
        if ($courseid < 0 || $instanceid < 0 || (!$courseid && !$instanceid)) {
            throw new invalid_parameter_exception('A course or application enrolment instance is required.');
        }
        $instance = $instanceid ? approval::instance($instanceid) : null;
        if ($instance) {
            if ($courseid && $courseid !== (int) $instance->courseid) {
                throw new invalid_parameter_exception('The application enrolment instance does not belong to this course.');
            }
            $courseid = (int) $instance->courseid;
        }
        if ($courseid === SITEID) {
            throw new invalid_parameter_exception('The site home is not an application course.');
        }
        $context = context_course::instance($courseid, IGNORE_MISSING);
        if (!$context) {
            throw new invalid_parameter_exception('Unknown application course.');
        }
        self::authorize($context);
        return [get_course($courseid), $context, $instance];
    }

    /**
     * Convert formatted Moodle names to ordinary text for Angular interpolation.
     *
     * @param string $name Formatted name.
     * @return string
     */
    private static function name(string $name): string {
        return clean_param(html_to_text($name, 0, false), PARAM_TEXT);
    }

    /**
     * Describe the scoped pending list parameters.
     *
     * @return external_function_parameters
     */
    public static function list_pending_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID, or zero to derive it', VALUE_DEFAULT, 0),
            'instanceid' => new external_value(PARAM_INT, 'Instance ID, or zero for the course', VALUE_DEFAULT, 0),
            'offset' => new external_value(PARAM_INT, 'Zero-based page offset', VALUE_DEFAULT, 0),
            'limit' => new external_value(PARAM_INT, 'Page size, 1–100', VALUE_DEFAULT, 20),
        ]);
    }

    /**
     * Return a bounded, stable page of pending applications in the authorized scope.
     *
     * @param int $courseid Course ID or zero.
     * @param int $instanceid Instance ID or zero.
     * @param int $offset Zero-based offset.
     * @param int $limit Page size.
     * @return array
     */
    public static function list_pending(int $courseid = 0, int $instanceid = 0, int $offset = 0, int $limit = 20): array {
        global $DB;
        $p = self::validate_parameters(self::list_pending_parameters(), compact('courseid', 'instanceid', 'offset', 'limit'));
        if ($p['offset'] < 0 || $p['limit'] < 1 || $p['limit'] > self::MAX_LIMIT) {
            throw new invalid_parameter_exception('Invalid page offset or limit.');
        }
        [$course, $context, $instance] = self::scope($p['courseid'], $p['instanceid']);
        [$statesql, $params] = $DB->get_in_or_equal(approval::PENDING, SQL_PARAMS_NAMED, 'pending');
        $params += ['courseid' => $course->id, 'enrol' => 'gapply'];
        $fromwhere = "FROM {enrol_gapply} a
                      JOIN {enrol} e ON e.id = a.instance AND e.courseid = a.courseid AND e.enrol = :enrol
                      JOIN {user} u ON u.id = a.userid AND u.deleted = 0
                     WHERE a.courseid = :courseid AND a.status $statesql";
        if ($instance) {
            $fromwhere .= ' AND a.instance = :instanceid';
            $params['instanceid'] = $instance->id;
        }

        $total = $DB->count_records_sql("SELECT COUNT(1) $fromwhere", $params);
        $fields = \core_user\fields::for_name()->get_sql('u');
        $records = $DB->get_records_sql(
            "SELECT a.id, a.instance, a.status, a.timecreated, e.name AS instancename {$fields->selects}
               $fromwhere
           ORDER BY a.timecreated DESC, a.id DESC",
            $params + $fields->params,
            $p['offset'],
            $p['limit']
        );
        $enrol = enrol_get_plugin('gapply');
        $items = [];
        foreach ($records as $record) {
            $namedinstance = (object) ['courseid' => $course->id, 'name' => $record->instancename];
            $items[] = [
                'applicationid' => (int) $record->id,
                'instanceid' => (int) $record->instance,
                'instancename' => self::name($enrol->get_instance_name($namedinstance)),
                'fullname' => clean_param(fullname($record), PARAM_TEXT),
                'status' => $record->status,
                'appliedat' => (int) $record->timecreated,
            ];
        }
        return [
            'courseid' => (int) $course->id,
            'coursename' => self::name(format_string($course->fullname, true, ['context' => $context])),
            'items' => $items,
            'total' => $total,
            'hasmore' => $p['offset'] + count($items) < $total,
        ];
    }

    /**
     * Describe the fields common to the queue and detail.
     *
     * @return external_single_structure
     */
    private static function application_fields(): external_single_structure {
        return new external_single_structure([
            'applicationid' => new external_value(PARAM_INT, 'Application ID'),
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance ID'),
            'instancename' => new external_value(PARAM_TEXT, 'Instance name, plain text'),
            'fullname' => new external_value(PARAM_TEXT, 'Applicant display name only'),
            'status' => new external_value(PARAM_ALPHA, 'Application status'),
            'appliedat' => new external_value(PARAM_INT, 'Application time, Unix seconds'),
        ]);
    }

    /**
     * Describe the pending-list response.
     *
     * @return external_single_structure
     */
    public static function list_pending_returns(): external_single_structure {
        return new external_single_structure([
            'courseid' => new external_value(PARAM_INT, 'Resolved course ID'),
            'coursename' => new external_value(PARAM_TEXT, 'Course name, plain text'),
            'items' => new external_multiple_structure(self::application_fields()),
            'total' => new external_value(PARAM_INT, 'Number of pending applications in scope'),
            'hasmore' => new external_value(PARAM_BOOL, 'Whether there is another page'),
        ]);
    }

    /**
     * Describe the scoped detail parameters.
     *
     * @return external_function_parameters
     */
    public static function get_application_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance ID'),
            'applicationid' => new external_value(PARAM_INT, 'Application ID'),
        ]);
    }

    /**
     * View a scoped application; historical records are read-only in the App.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param int $applicationid Application ID.
     * @return array
     */
    public static function get_application(int $instanceid, int $applicationid): array {
        global $CFG;
        $p = self::validate_parameters(self::get_application_parameters(), compact('instanceid', 'applicationid'));
        if ($p['instanceid'] <= 0) {
            throw new invalid_parameter_exception('An application enrolment instance is required.');
        }
        [$course, $context, $instance] = self::scope(0, $p['instanceid']);
        $record = approval::record($instance, $p['applicationid']);
        $user = \core_user::get_user($record->userid);
        if (!$user || (int) $user->id <= 0 || $user->deleted) {
            throw new invalid_parameter_exception('Application unavailable for this instance.');
        }
        $roles = get_assignable_roles($context, ROLENAME_BOTH);
        $groupchoices = [];
        if (has_capability('moodle/course:managegroups', $context)) {
            require_once($CFG->dirroot . '/group/lib.php');
            foreach (groups_get_all_groups($course->id, 0, 0, 'g.id,g.name') as $group) {
                $name = self::name(format_string($group->name, true, ['context' => $context]));
                $groupchoices[] = ['id' => (int) $group->id, 'name' => $name];
            }
        }
        $rolechoices = [];
        foreach ($roles as $id => $name) {
            $rolechoices[] = ['id' => (int) $id, 'name' => self::name($name)];
        }
        $options = ['context' => $context, 'filter' => false, 'para' => false];
        $html = format_text($record->applytext ?? '', (int) $record->format, $options);
        $plain = trim(html_to_text(clean_text($html, FORMAT_HTML), 0, false));
        $enrol = enrol_get_plugin('gapply');
        return [
            'applicationid' => (int) $record->id,
            'instanceid' => (int) $instance->id,
            'courseid' => (int) $course->id,
            'coursename' => self::name(format_string($course->fullname, true, ['context' => $context])),
            'instancename' => self::name($enrol->get_instance_name($instance)),
            'fullname' => clean_param(fullname($user), PARAM_TEXT),
            'status' => $record->status,
            'appliedat' => (int) $record->timecreated,
            'applytext' => $plain,
            'canapprove' => approval::can_approve($instance, $record, $user, $roles),
            'roleid' => (int) $instance->roleid,
            'rolename' => self::name($roles[$instance->roleid] ?? ''),
            'timestart' => (int) $instance->enrolstartdate,
            'timeend' => (int) $instance->enrolenddate,
            'roles' => $rolechoices,
            'groups' => $groupchoices,
            'attachments' => self::attachments($context, (int) $record->id),
        ];
    }

    /**
     * Use the same MIME/action policy as the applicant App and a token-free Moodle file URL.
     *
     * @param context_course $context Already validated management context.
     * @param int $applicationid Already scoped application ID.
     * @return array
     */
    private static function attachments(context_course $context, int $applicationid): array {
        $files = get_file_storage()->get_area_files($context->id, 'enrol_gapply', 'applyfile', $applicationid, 'filename', false);
        $attachments = [];
        foreach ($files as $file) {
            $actions = application::app_attachment_actions($file);
            $fileurl = '';
            if ($actions['cansave']) {
                $fileurl = moodle_url::make_webservice_pluginfile_url(
                    $context->id,
                    'enrol_gapply',
                    'applyfile',
                    $applicationid,
                    $file->get_filepath(),
                    $file->get_filename()
                )->out(false);
            }
            $attachments[] = $actions + [
                'filename' => $file->get_filename(),
                'filesize' => $file->get_filesize(),
                'mimetype' => (string) $file->get_mimetype(),
                'fileurl' => $fileurl,
            ];
        }
        return $attachments;
    }

    /**
     * Describe an array of role or group choices.
     *
     * @return external_multiple_structure
     */
    private static function choices(): external_multiple_structure {
        return new external_multiple_structure(new external_single_structure([
            'id' => new external_value(PARAM_INT, 'Choice ID'),
            'name' => new external_value(PARAM_TEXT, 'Choice label, plain text'),
        ]));
    }

    /**
     * Describe the scoped application detail response.
     *
     * @return external_single_structure
     */
    public static function get_application_returns(): external_single_structure {
        return new external_single_structure(self::application_fields()->keys + [
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'coursename' => new external_value(PARAM_TEXT, 'Course name, plain text'),
            'applytext' => new external_value(PARAM_RAW, 'Sanitized plain application text with line breaks'),
            'canapprove' => new external_value(PARAM_BOOL, 'Whether the caller may approve in the App'),
            'roleid' => new external_value(PARAM_INT, 'Current instance default role'),
            'rolename' => new external_value(PARAM_TEXT, 'Name of the default role, empty if not assignable'),
            'timestart' => new external_value(PARAM_INT, 'Current instance default start, Unix seconds'),
            'timeend' => new external_value(PARAM_INT, 'Current instance default end, Unix seconds'),
            'roles' => self::choices(),
            'groups' => self::choices(),
            'attachments' => new external_multiple_structure(new external_single_structure([
                'filename' => new external_value(PARAM_FILE, 'Name of the submitted file'),
                'filesize' => new external_value(PARAM_INT, 'Size in bytes'),
                'mimetype' => new external_value(PARAM_RAW, 'Stored MIME type'),
                'previewkind' => new external_value(PARAM_ALPHA, 'Supported preview kind or empty'),
                'cansave' => new external_value(PARAM_BOOL, 'Can save explicitly on a supported device'),
                'fileurl' => new external_value(PARAM_URL, 'Token-free file endpoint or empty'),
            ])),
        ]);
    }

    /**
     * Describe the single-approval parameters.
     *
     * @return external_function_parameters
     */
    public static function approve_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance ID'),
            'applicationid' => new external_value(PARAM_INT, 'Application ID'),
            'roleid' => new external_value(PARAM_INT, 'Role ID; zero uses the instance default', VALUE_DEFAULT, 0),
            'timestart' => new external_value(PARAM_INT, 'Start; -1 uses the default and zero is unbounded', VALUE_DEFAULT, -1),
            'timeend' => new external_value(PARAM_INT, 'End; -1 uses the default and zero is unbounded', VALUE_DEFAULT, -1),
            'groups' => new external_multiple_structure(new external_value(PARAM_INT, 'Group ID'), 'Groups', VALUE_DEFAULT, []),
            'message' => new external_value(PARAM_RAW_TRIMMED, 'Optional outcome message', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Approve exactly one pending application using the locked Web transaction.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param int $applicationid Application ID.
     * @param int $roleid Role ID or zero for the default.
     * @param int $timestart Start or -1 for the default.
     * @param int $timeend End or -1 for the default.
     * @param int[] $groups Existing course group IDs.
     * @param string $message Optional outcome message.
     * @return array
     */
    public static function approve(
        int $instanceid,
        int $applicationid,
        int $roleid = 0,
        int $timestart = -1,
        int $timeend = -1,
        array $groups = [],
        string $message = ''
    ): array {
        $p = self::validate_parameters(
            self::approve_parameters(),
            compact('instanceid', 'applicationid', 'roleid', 'timestart', 'timeend', 'groups', 'message')
        );
        if ($p['instanceid'] <= 0 || $p['applicationid'] <= 0 || \core_text::strlen($p['message']) > 4000) {
            throw new invalid_parameter_exception('Invalid application, enrolment instance, or outcome message.');
        }
        self::scope(0, $p['instanceid']);
        approval::approve(
            $p['instanceid'],
            [$p['applicationid']],
            $p['roleid'],
            $p['timestart'],
            $p['timeend'],
            $p['groups'],
            $p['message'],
            true,
            static function (context_course $context): void {
                self::authorize($context);
            }
        );
        return ['approved' => true];
    }

    /**
     * Describe the committed approval response.
     *
     * @return external_single_structure
     */
    public static function approve_returns(): external_single_structure {
        return new external_single_structure(['approved' => new external_value(PARAM_BOOL, 'Approval committed')]);
    }
}
