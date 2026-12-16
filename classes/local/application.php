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

namespace enrol_gapply\local;

use context_course;
use context_user;
use core_course_category;
use core_form\filetypes_util;
use enrol_gapply\event\application_submitted;
use enrol_gapply\event\application_withdrawn;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * Shared applicant policy and mutations for web and the Moodle App.
 *
 * @package    enrol_gapply
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class application {
    /** @var int Limit for App editor content and its response size. */
    const MAX_TEXT_BYTES = 65536;

    /** @var int Upper bound for an explicit App save, which buffers the file in memory. */
    private const MAX_APP_FILE_BYTES = 16777216;

    /**
     * Resolve an enabled instance of this plugin only.
     *
     * @param int $instanceid Instance ID.
     * @return stdClass
     */
    public static function instance(int $instanceid): stdClass {
        global $DB;
        if ($instanceid > 0 && enrol_is_enabled('gapply')) {
            $instance = $DB->get_record('enrol', ['id' => $instanceid, 'enrol' => 'gapply', 'status' => ENROL_INSTANCE_ENABLED]);
            if ($instance) {
                return $instance;
            }
        }
        throw new moodle_exception('appunavailable', 'enrol_gapply');
    }

    /**
     * Match enrol/index.php visibility without requiring an existing enrolment.
     *
     * @param stdClass $course Course.
     * @param context_course $context Course context.
     * @return bool
     */
    public static function can_view_landing(stdClass $course, context_course $context): bool {
        return (int) $course->id !== SITEID
            && ($course->visible || has_capability('moodle/course:viewhiddencourses', $context))
            && (core_course_category::can_view_course_info($course) || is_enrolled($context, null, '', true));
    }

    /**
     * Only the application owner or a course application manager can access attachments.
     *
     * @param stdClass $course Course owning the attachment.
     * @param context_course $context Course context.
     * @param int $applicationid File area item ID.
     * @return bool
     */
    public static function can_read_files(stdClass $course, context_course $context, int $applicationid): bool {
        global $DB, $USER;
        if ($applicationid <= 0 || !isloggedin() || isguestuser() || (int) $course->id !== (int) $context->instanceid) {
            return false;
        }
        $record = $DB->get_record('enrol_gapply', ['id' => $applicationid, 'courseid' => $course->id], 'id,userid,instance');
        if (!$record || !$DB->record_exists('enrol', ['id' => $record->instance, 'courseid' => $course->id, 'enrol' => 'gapply'])) {
            return false;
        }
        return has_capability('enrol/gapply:manage', $context)
            || ((int) $record->userid === (int) $USER->id && self::can_view_landing($course, $context));
    }

    /**
     * Supported operations on a local attachment. Only previews use a renderer; a save never opens a file.
     *
     * @param \stored_file $file Application attachment.
     * @return array Allowed preview kind and whether an explicit save is permitted.
     */
    public static function app_attachment_actions(\stored_file $file): array {
        $actions = ['previewkind' => '', 'cansave' => false];
        $size = $file->get_filesize();
        if ($file->is_directory() || $file->is_external_file() || $size > self::MAX_APP_FILE_BYTES) {
            return $actions;
        }
        $mimetype = $file->get_mimetype();
        $extension = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        $raster = [
            'image/png' => ['png'], 'image/jpeg' => ['jpeg', 'jpg'], 'image/gif' => ['gif'], 'image/webp' => ['webp'],
        ];
        $text = ['text/plain' => ['txt', 'csv', 'tsv'], 'text/csv' => ['csv'], 'text/tab-separated-values' => ['tsv']];
        $saveonly = [
            'application/pdf' => ['pdf'],
            'application/msword' => ['doc'],
            'application/vnd.ms-excel' => ['xls'],
            'application/vnd.ms-powerpoint' => ['ppt'],
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['xlsx'],
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['pptx'],
            'application/vnd.oasis.opendocument.text' => ['odt'],
            'application/vnd.oasis.opendocument.spreadsheet' => ['ods'],
            'application/vnd.oasis.opendocument.presentation' => ['odp'],
            'audio/mpeg' => ['mp3'], 'audio/mp4' => ['m4a'], 'video/mp4' => ['mp4'], 'video/webm' => ['webm'],
        ];
        $actions['cansave'] = in_array($extension, ($raster + $text + $saveonly)[$mimetype] ?? [], true);
        if ($actions['cansave'] && isset($raster[$mimetype]) && $size > 0 && $size <= 8388608) {
            $actions['previewkind'] = 'image';
        } else if ($actions['cansave'] && isset($text[$mimetype]) && $size <= 262144) {
            $actions['previewkind'] = 'text';
        }
        return $actions;
    }

    /**
     * Revalidate the actual file when bytes are explicitly requested by the App.
     *
     * @param \stored_file $file Application attachment.
     * @param string $operation Either preview or save.
     * @return bool
     */
    public static function can_serve_app_attachment(\stored_file $file, string $operation): bool {
        $actions = self::app_attachment_actions($file);
        if ($operation === 'save') {
            return $actions['cansave'];
        }
        if ($operation !== 'preview' || $actions['previewkind'] === '') {
            return false;
        }
        if ($actions['previewkind'] === 'text') {
            return true;
        }
        // Check the image content and bound decoded size before any in-App image rendering.
        $image = $file->get_imageinfo();
        return $image && $image['mimetype'] === $file->get_mimetype()
            && $image['width'] > 0 && $image['height'] > 0 && $image['width'] * $image['height'] <= 16000000;
    }

    /**
     * Current user's latest application for the exact instance, if any.
     *
     * @param stdClass $instance Enrolment instance.
     * @return stdClass|null
     */
    public static function own_record(stdClass $instance): ?stdClass {
        global $DB, $USER;
        $records = $DB->get_records('enrol_gapply', [
            'instance' => $instance->id,
            'courseid' => $instance->courseid,
            'userid' => $USER->id,
        ], 'id DESC', '*', 0, 1);
        return reset($records) ?: null;
    }

    /**
     * Reasons that prevent a new application, in the same order as the web form.
     *
     * @param stdClass $instance Enrolment instance.
     * @param context_course $context Course context.
     * @return array
     */
    public static function eligibility(stdClass $instance, context_course $context): array {
        $capacity = (int) $instance->customchar1;
        $seats = $capacity > 0 ? max(0, $capacity - count_enrolled_users($context, 'mod/assign:submit')) : -1;
        $missing = [];
        $now = time();
        if ($seats === 0 && !$instance->customchar2) {
            $state = 'full';
            $message = get_string('fullseats', 'enrol_gapply', $capacity);
        } else if ($instance->customint7 > $now) {
            $state = 'notopen';
            $message = get_string('notavailableyet', 'enrol_gapply', userdate($instance->customint7));
        } else if ($instance->customint8 > 0 && $instance->customint8 < $now) {
            $state = 'closed';
            $message = get_string('notavailableanymore', 'enrol_gapply', userdate($instance->customint8));
        } else if ($missing = self::missing_profile_fields($instance)) {
            $state = 'profile';
            $message = get_string('profilefieldrequired', 'enrol_gapply');
        } else {
            $state = 'available';
            $message = '';
        }
        return ['state' => $state, 'message' => $message, 'missingfields' => $missing, 'seats' => $seats];
    }

    /**
     * Names, never values, of required profile fields which are incomplete.
     *
     * @param stdClass $instance Enrolment instance.
     * @return string[]
     */
    private static function missing_profile_fields(stdClass $instance): array {
        global $CFG, $USER;
        if (empty($instance->customtext3)) {
            return [];
        }
        require_once($CFG->dirroot . '/user/profile/lib.php');
        $profile = profile_user_record($USER->id);
        $customfields = array_column(profile_get_custom_fields(), null, 'shortname');
        $missing = [];
        foreach (explode(',', $instance->customtext3) as $field) {
            if (strpos($field, 'profile_field_') === 0) {
                $key = substr($field, strlen('profile_field_'));
                if (!isset($customfields[$key])) {
                    continue;
                }
                $value = $profile->$key ?? null;
                if (($customfields[$key]->datatype === 'checkbox' && $value != 1) || empty($value)) {
                    $missing[] = format_text($customfields[$key]->name, FORMAT_HTML);
                }
            } else if ($field !== '' && empty($USER->$field)) {
                $missing[] = get_string($field);
            }
        }
        return $missing;
    }

    /**
     * Resolve application/enrolment status for approved decisions and pending records.
     *
     * @param stdClass $instance Enrolment instance.
     * @param stdClass $record Owned application.
     * @return array Keys state and dates needed to render its message.
     */
    public static function record_status(stdClass $instance, stdClass $record): array {
        global $DB;
        if ($record->status !== 'approved') {
            return ['state' => $record->status];
        }
        $enrolment = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $record->userid]);
        $now = time();
        if (!$enrolment) {
            return ['state' => 'noenrolment'];
        } else if ($enrolment->status == ENROL_USER_SUSPENDED) {
            return ['state' => 'suspended'];
        } else if ($enrolment->timestart && $enrolment->timestart >= $now) {
            return ['state' => 'approved', 'enrolmentstart' => userdate($enrolment->timestart)];
        } else if ($enrolment->timeend && $enrolment->timeend < $now) {
            return ['state' => 'expired', 'enrolmentend' => userdate($enrolment->timeend)];
        }
        return ['state' => 'enrolled'];
    }

    /**
     * Whether an application can be withdrawn by its owner.
     *
     * @param stdClass $instance Enrolment instance.
     * @param stdClass $record Owned application.
     * @return bool
     */
    public static function can_withdraw(stdClass $instance, stdClass $record): bool {
        return $instance->customchar3 == 1 && in_array($record->status, ['new', 'waitlisted'], true);
    }

    /**
     * Acquire the shared instance lock for applicant and staff updates.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param callable $operation Operation protected by the lock.
     * @return mixed The result of the operation.
     */
    public static function locked(int $instanceid, callable $operation) {
        $factory = \core\lock\lock_config::get_lock_factory('enrol_gapply_application');
        $lock = $factory->get_lock((string) $instanceid, 10);
        if (!$lock) {
            throw new moodle_exception('appbusy', 'enrol_gapply');
        }
        try {
            return $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * Form settings, including the effective upload limit for this course.
     *
     * @param stdClass $instance Enrolment instance.
     * @param stdClass $course Course.
     * @return array
     */
    public static function form_settings(stdClass $instance, stdClass $course): array {
        global $CFG;
        $types = (new filetypes_util())->normalize_file_types($instance->customtext2);
        return [
            'showtext' => (bool) ($instance->customint1 || $instance->customint3),
            'requiretext' => (bool) $instance->customint1,
            'showfiles' => (bool) ($instance->customint2 || $instance->customint4),
            'requirefiles' => (bool) $instance->customint2,
            'maxfiles' => (int) $instance->customint5,
            'maxbytes' => (int) get_max_upload_file_size($CFG->maxbytes, $course->maxbytes, (int) $instance->customint6),
            'acceptedtypes' => $types,
        ];
    }

    /**
     * Get precisely the ordinary files uploaded to the current user's draft context.
     *
     * @param int $draftitemid App upload result, or 0 without files.
     * @param array $settings Current form settings.
     * @return \stored_file[]
     */
    private static function validate_draft(int $draftitemid, array $settings): array {
        global $USER;
        $files = [];
        if ($draftitemid < 0 || ($draftitemid && !$settings['showfiles'])) {
            throw new moodle_exception('appinvaliddraft', 'enrol_gapply');
        }
        if ($draftitemid) {
            $usercontext = context_user::instance($USER->id);
            $files = get_file_storage()->get_area_files($usercontext->id, 'user', 'draft', $draftitemid, 'id', false);
            if (!$files) {
                throw new moodle_exception('appinvaliddraft', 'enrol_gapply');
            }
        } else if ($settings['requirefiles']) {
            throw new moodle_exception('appfilemissing', 'enrol_gapply');
        }
        if ($files && $settings['maxfiles'] >= 0 && count($files) > $settings['maxfiles']) {
            throw new moodle_exception('err_maxfiles', 'form', '', $settings['maxfiles']);
        }
        $types = new filetypes_util();
        foreach ($files as $file) {
            if ((int) $file->get_userid() !== (int) $USER->id || $file->get_filepath() !== '/' || $file->is_external_file()) {
                throw new moodle_exception('appinvaliddraft', 'enrol_gapply');
            }
            if (
                ($settings['maxbytes'] > 0 && $file->get_filesize() > $settings['maxbytes'])
                || !$types->is_allowed_file_type($file->get_filename(), $settings['acceptedtypes'])
            ) {
                throw new moodle_exception('appfilelimits', 'enrol_gapply');
            }
        }
        return $files;
    }

    /**
     * Submit once for the current applicant. The caller has validated its login/WS or Moodle form.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param string $text Application editor HTML.
     * @param int $draftitemid Draft item ID.
     * @param bool $mobile Whether to validate and copy a mobile upload rather than the Moodle form's draft.
     */
    public static function submit(int $instanceid, string $text, int $draftitemid, bool $mobile): void {
        global $DB, $USER, $CFG;
        require_once($CFG->libdir . '/filelib.php');
        self::locked($instanceid, static function () use ($instanceid, $text, $draftitemid, $mobile, $DB, $USER) {
            $instance = self::instance($instanceid);
            $course = get_course($instance->courseid);
            $context = context_course::instance($course->id);
            if (
                !isloggedin() || isguestuser() || !self::can_view_landing($course, $context)
                || is_enrolled($context, null, '', true)
            ) {
                throw new moodle_exception('appunavailable', 'enrol_gapply');
            }
            // Retry of an already accepted submission does not send notifications or write a second time.
            if (self::own_record($instance)) {
                return;
            }
            if (self::eligibility($instance, $context)['state'] !== 'available') {
                throw new moodle_exception('appunavailable', 'enrol_gapply');
            }
            $settings = self::form_settings($instance, $course);
            if ($mobile) {
                if (strlen($text) > self::MAX_TEXT_BYTES) {
                    throw new moodle_exception('apptextlong', 'enrol_gapply');
                }
                $text = clean_text($text, FORMAT_HTML);
                if (
                    (!$settings['showtext'] && $text !== '')
                    || ($settings['requiretext'] && !preg_match('/[^\p{Z}\s\x{200B}\x{FEFF}]/u', html_to_text($text)))
                ) {
                    throw new moodle_exception('appinvalidtext', 'enrol_gapply');
                }
                $draftfiles = self::validate_draft($draftitemid, $settings);
            }

            $time = time();
            $transaction = $DB->start_delegated_transaction();
            try {
                $id = $DB->insert_record('enrol_gapply', (object) [
                    'userid' => $USER->id, 'courseid' => $course->id, 'instance' => $instance->id,
                    'applytext' => $text, 'format' => FORMAT_HTML, 'status' => 'new',
                    'usermodified' => $USER->id, 'timecreated' => $time, 'timemodified' => $time,
                    'applyfile' => $draftitemid ?: null,
                ]);
                if ($mobile) {
                    // Copy only the files validated above, rather than re-reading a mutable draft area.
                    $fs = get_file_storage();
                    foreach ($draftfiles as $file) {
                        $copy = $fs->create_file_from_storedfile([
                            'contextid' => $context->id, 'component' => 'enrol_gapply', 'filearea' => 'applyfile',
                            'itemid' => $id, 'filepath' => '/', 'source' => null, 'userid' => $USER->id,
                        ], $file);
                        if ($copy->is_external_file() || $copy->get_contenthash() !== $file->get_contenthash()) {
                            throw new moodle_exception('appinvaliddraft', 'enrol_gapply');
                        }
                    }
                } else if ($draftitemid) {
                    file_save_draft_area_files($draftitemid, $context->id, 'enrol_gapply', 'applyfile', $id, [
                        'subdirs' => 0, 'maxbytes' => $instance->customint6, 'maxfiles' => $instance->customint5,
                    ]);
                }
                $record = $DB->get_record('enrol_gapply', ['id' => $id], '*', MUST_EXIST);
                application_submitted::create_from_application($record, $context)->trigger();
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            self::notify($instance, $course, $context, $id);
        });
    }

    /**
     * Withdraw the exact owned application. The original web form has no application ID.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param int|null $applicationid Specific application ID; null on the legacy web form.
     * @param string $reason Optional withdrawal reason.
     */
    public static function withdraw(int $instanceid, ?int $applicationid, string $reason): void {
        global $DB, $USER;
        self::locked($instanceid, static function () use ($instanceid, $applicationid, $reason, $DB, $USER) {
            $instance = self::instance($instanceid);
            $course = get_course($instance->courseid);
            $context = context_course::instance($course->id);
            $record = self::own_record($instance);
            if (
                !isloggedin() || isguestuser() || !self::can_view_landing($course, $context) || !$record
                || ($applicationid !== null && (int) $record->id !== $applicationid)
                || !self::can_withdraw($instance, $record)
            ) {
                throw new moodle_exception('appwithdrawdenied', 'enrol_gapply');
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                get_file_storage()->delete_area_files($context->id, 'enrol_gapply', 'applyfile', $record->id);
                $DB->delete_records('enrol_gapply', ['id' => $record->id, 'userid' => $USER->id]);
                application_withdrawn::create_from_application($record, $context)->trigger();
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            self::notify($instance, $course, $context, (int) $record->id, trim($reason));
        });
    }

    /**
     * Notify the same eligible course contacts as the original web flow, after commit.
     *
     * @param stdClass $instance Enrolment instance.
     * @param stdClass $course Course.
     * @param context_course $context Course context.
     * @param int $applicationid Application ID.
     * @param string|null $reason Null for submission, otherwise withdrawal reason.
     */
    private static function notify(
        stdClass $instance,
        stdClass $course,
        context_course $context,
        int $applicationid,
        ?string $reason = null
    ): void {
        global $USER, $SESSION;
        $plugin = enrol_get_plugin('gapply');
        $lang = $SESSION->lang ?? null;
        $localize = get_config('enrol_gapply', 'sendnotificationinrecipientlang');
        try {
            foreach ($plugin->get_application_notification_recipients($instance, $context) as $contact) {
                if ($localize) {
                    $SESSION->lang = $contact->lang;
                }
                $name = format_string($course->fullname, true, ['context' => $context]);
                $params = ['id' => $instance->id];
                if ($reason === null) {
                    $params['aid'] = $applicationid;
                    $subject = get_string('newapplicationfor', 'enrol_gapply', $name);
                    $message = get_string('newapplicationtext', 'enrol_gapply', [
                        'coursefullname' => $name, 'username' => s(fullname($USER)),
                    ]);
                } else {
                    $subject = get_string('applicationwithdrawn', 'enrol_gapply');
                    $message = get_string('applicationwithdrawntext', 'enrol_gapply', [
                        'coursefullname' => $name, 'username' => s(fullname($USER)),
                        'reason' => $reason === '' ? get_string('notprovided', 'enrol_gapply') : s($reason),
                    ]);
                }
                $plugin->send_notification($contact, $USER, (object) [
                    'subject' => $subject,
                    'text' => $message,
                    'contexturl' => new moodle_url('/enrol/gapply/manage.php', $params),
                    'contexturlname' => get_string('manageapplications', 'enrol_gapply'),
                ]);
            }
        } finally {
            if ($lang === null) {
                unset($SESSION->lang);
            } else {
                $SESSION->lang = $lang;
            }
        }
    }
}
