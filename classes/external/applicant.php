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
use context_system;
use enrol_gapply\local\application;
use external_api;
use external_function_parameters;
use external_multiple_structure;
use external_single_structure;
use external_value;
use moodle_exception;
use moodle_url;

defined('MOODLE_INTERNAL') || die();
require_once(__DIR__ . '/../local/external_compat.php');

/**
 * Moodle App access to the signed-in user's application only.
 *
 * @package    enrol_gapply
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class applicant extends external_api {
    /**
     * Authenticate as a prospective applicant and locate the visible course and enabled instance.
     *
     * @param int $instanceid Enrolment instance ID.
     * @return array Instance, course and its context.
     */
    private static function resolve(int $instanceid): array {
        // Core self enrolment validates the system context first. This calls require_login without
        // enrolling the user or requiring existing course access; then check the enrolment landing policy.
        self::validate_context(context_system::instance());
        if (!isloggedin() || isguestuser() || \core\session\manager::is_loggedinas()) {
            throw new moodle_exception('appunavailable', 'enrol_gapply');
        }
        $instance = application::instance($instanceid);
        $course = get_course($instance->courseid);
        $context = context_course::instance($course->id);
        if (!application::can_view_landing($course, $context)) {
            throw new moodle_exception('appunavailable', 'enrol_gapply');
        }
        return [$instance, $course, $context];
    }

    /**
     * Get-state parameter schema.
     *
     * @return external_function_parameters
     */
    public static function get_state_parameters(): external_function_parameters {
        return new external_function_parameters(['instanceid' => new external_value(PARAM_INT, 'Enrolment instance ID')]);
    }

    /**
     * Read current settings and either the applicant's own outcome or the new-application prerequisites.
     *
     * @param int $instanceid Enrolment instance ID.
     * @return array
     */
    public static function get_state(int $instanceid): array {
        global $CFG, $USER;
        ['instanceid' => $instanceid] = self::validate_parameters(self::get_state_parameters(), compact('instanceid'));
        [$instance, $course, $context] = self::resolve($instanceid);
        require_once($CFG->libdir . '/filelib.php');
        $plugin = enrol_get_plugin('gapply');
        $state = [
            'instanceid' => $instanceid,
            'courseid' => $course->id,
            'title' => html_to_text($plugin->get_instance_name($instance), 0, false),
            'description' => self::display_html($instance->customtext1 ?? '', FORMAT_HTML, $context),
            'deadline' => (int) $instance->customint8,
            'state' => 'enrolled',
            'message' => get_string('appalreadyenrolled', 'enrol_gapply'),
            'missingfields' => [],
            'seats' => -1,
            'applicationid' => 0,
            'applytext' => '',
            'outcomemessage' => '',
            'appliedat' => 0,
            'attachments' => [],
            'canwithdraw' => false,
        ] + application::form_settings($instance, $course);
        $record = application::own_record($instance);
        if ($record) {
            $status = application::record_status($instance, $record);
            $state['state'] = $status['state'];
            $messages = [
                'new' => ['alreadyapplied', userdate($record->timecreated)],
                'approved' => ['enrollmentapproved', $status['enrolmentstart'] ?? ''],
                'expired' => ['enrolmentexpired', $status['enrolmentend'] ?? ''],
                'suspended' => ['enrolmentsuspended', null],
                'waitlisted' => ['youhavebeenwaitlisted', null],
                'rejected' => ['youhavebeenrejected', null],
                'noenrolment' => ['cannotenrol', null],
                'enrolled' => ['appalreadyenrolled', null],
            ];
            [$key, $arg] = $messages[$state['state']] ?? ['appunavailable', null];
            $state['message'] = get_string($key, 'enrol_gapply', $arg);
            $state['applicationid'] = $record->id;
            $state['applytext'] = self::display_html($record->applytext ?? '', (int) $record->format, $context);
            if ($record->outcomemessage) {
                $message = \enrol_gapply\external::replace_tags($record->outcomemessage, $USER, $course, $instance);
                $state['outcomemessage'] = trim($message);
            }
            $state['appliedat'] = $record->timecreated;
            $state['canwithdraw'] = application::can_withdraw($instance, $record);
            $files = get_file_storage()->get_area_files($context->id, 'enrol_gapply', 'applyfile', $record->id, 'filename', false);
            foreach ($files as $file) {
                $actions = application::app_attachment_actions($file);
                $fileurl = '';
                if ($actions['cansave']) {
                    // This is a token-free URL. The App adds its own authentication only to the explicit request.
                    $fileurl = moodle_url::make_webservice_pluginfile_url(
                        $context->id,
                        'enrol_gapply',
                        'applyfile',
                        $record->id,
                        $file->get_filepath(),
                        $file->get_filename()
                    )->out(false);
                }
                $state['attachments'][] = $actions + [
                    'filename' => $file->get_filename(),
                    'filesize' => $file->get_filesize(),
                    'mimetype' => (string) $file->get_mimetype(),
                    'fileurl' => $fileurl,
                ];
            }
        } else if (!is_enrolled($context, null, '', true)) {
            $state = array_replace($state, application::eligibility($instance, $context));
            $state['missingfields'] = array_map(static fn($field) => html_to_text($field, 0, false), $state['missingfields']);
        }
        $state['message'] = self::display_html($state['message'], FORMAT_HTML, $context);
        return $state;
    }

    /**
     * Provide formatting but omit links and remote/active media from the native screen.
     *
     * @param string $html Source text.
     * @param int $format Moodle text format.
     * @param context_course $context Course context.
     * @return string
     */
    private static function display_html(string $html, int $format, context_course $context): string {
        $html = format_text($html, $format, ['context' => $context, 'filter' => false, 'para' => false]);
        return strip_tags(clean_text($html, FORMAT_HTML), '<p><br><ul><ol><li><b><strong><em><i><u><blockquote><h3><h4><h5>');
    }

    /**
     * Get-state response schema.
     *
     * @return external_single_structure
     */
    public static function get_state_returns(): external_single_structure {
        return new external_single_structure([
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance ID'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'title' => new external_value(PARAM_TEXT, 'Application title'),
            'description' => new external_value(PARAM_RAW, 'Formatted instructions'),
            'deadline' => new external_value(PARAM_INT, 'Application deadline, 0 if unset'),
            'state' => new external_value(PARAM_ALPHA, 'Application state or eligibility result'),
            'message' => new external_value(PARAM_RAW, 'Localized and formatted reason or application status'),
            'missingfields' => new external_multiple_structure(new external_value(PARAM_TEXT, 'Required profile field name')),
            'seats' => new external_value(PARAM_INT, 'Available seats, -1 if unlimited or not applicable'),
            'showtext' => new external_value(PARAM_BOOL, 'Show the application editor'),
            'requiretext' => new external_value(PARAM_BOOL, 'Application text is required'),
            'showfiles' => new external_value(PARAM_BOOL, 'Show the attachment picker'),
            'requirefiles' => new external_value(PARAM_BOOL, 'An application attachment is required'),
            'maxfiles' => new external_value(PARAM_INT, 'Maximum number of files, -1 if unlimited'),
            'maxbytes' => new external_value(PARAM_INT, 'Maximum size per file'),
            'acceptedtypes' => new external_multiple_structure(new external_value(PARAM_RAW, 'Allowed file type specifier')),
            'applicationid' => new external_value(PARAM_INT, 'Owned application ID, 0 if none'),
            'applytext' => new external_value(PARAM_RAW, 'Formatted text of the owned application'),
            'outcomemessage' => new external_value(PARAM_RAW, 'Outcome message as plain text'),
            'appliedat' => new external_value(PARAM_INT, 'Timestamp when applied, 0 if none'),
            'attachments' => new external_multiple_structure(new external_single_structure([
                'filename' => new external_value(PARAM_FILE, 'Name of the submitted file'),
                'filesize' => new external_value(PARAM_INT, 'Size in bytes'),
                'mimetype' => new external_value(PARAM_RAW, 'Stored MIME type'),
                'fileurl' => new external_value(PARAM_URL, 'Token-free file endpoint for an explicit action, empty if unavailable'),
                'previewkind' => new external_value(PARAM_ALPHA, 'Supported preview kind, empty if not previewable'),
                'cansave' => new external_value(PARAM_BOOL, 'Eligible for explicit saving on a supported device'),
            ])),
            'canwithdraw' => new external_value(PARAM_BOOL, 'Can withdraw this application'),
        ]);
    }

    /**
     * Submit parameter schema.
     *
     * @return external_function_parameters
     */
    public static function submit_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance ID'),
            'applytext' => new external_value(PARAM_RAW_TRIMMED, 'Application editor HTML', VALUE_DEFAULT, ''),
            'draftitemid' => new external_value(PARAM_INT, 'Current user draft item ID', VALUE_DEFAULT, 0),
        ]);
    }

    /**
     * Submit the current user's application, not an actual course enrolment.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param string $applytext Editor HTML.
     * @param int $draftitemid Current user draft item ID, or zero without files.
     * @return array
     */
    public static function submit(int $instanceid, string $applytext = '', int $draftitemid = 0): array {
        $params = self::validate_parameters(self::submit_parameters(), compact('instanceid', 'applytext', 'draftitemid'));
        self::resolve($params['instanceid']);
        application::submit($params['instanceid'], $params['applytext'], $params['draftitemid'], true);
        return ['status' => true];
    }

    /**
     * Submit response schema.
     *
     * @return external_single_structure
     */
    public static function submit_returns(): external_single_structure {
        return new external_single_structure(['status' => new external_value(PARAM_BOOL, 'Application was accepted')]);
    }

    /**
     * Withdraw parameter schema.
     *
     * @return external_function_parameters
     */
    public static function withdraw_parameters(): external_function_parameters {
        return new external_function_parameters([
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance ID'),
            'applicationid' => new external_value(PARAM_INT, 'Application ID displayed to the current user'),
            'reason' => new external_value(PARAM_TEXT, 'Optional withdrawal reason', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Withdraw the exact owned application, if it is still pending and withdrawal is allowed.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param int $applicationid Application ID displayed to the current user.
     * @param string $reason Optional withdrawal reason.
     * @return array
     */
    public static function withdraw(int $instanceid, int $applicationid, string $reason = ''): array {
        $params = self::validate_parameters(self::withdraw_parameters(), compact('instanceid', 'applicationid', 'reason'));
        if ($params['applicationid'] <= 0 || \core_text::strlen($params['reason']) > 2000) {
            throw new \invalid_parameter_exception('Invalid application ID or withdrawal reason.');
        }
        self::resolve($params['instanceid']);
        application::withdraw($params['instanceid'], $params['applicationid'], $params['reason']);
        return ['status' => true];
    }

    /**
     * Withdraw response schema.
     *
     * @return external_single_structure
     */
    public static function withdraw_returns(): external_single_structure {
        return new external_single_structure(['status' => new external_value(PARAM_BOOL, 'Application was withdrawn')]);
    }
}
