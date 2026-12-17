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
use core_form\filetypes_util;
use enrol_gapply\event\application_submitted;
use enrol_gapply\event\application_withdrawn;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * What the current user can do as an applicant: apply, see their application and withdraw it.
 *
 * Shared by the enrolment page and the Moodle App, so both follow the same rules.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class applicant {
    /** @var int Seconds to wait for another request of the same applicant to finish. */
    private const LOCK_TIMEOUT = 10;

    /**
     * Get an instance the current user may apply through, under the same conditions as the enrolment page.
     *
     * @param int $instanceid Enrol instance id.
     * @return stdClass Enrol instance.
     * @throws moodle_exception If the user can't see the course, or the instance is not in use.
     */
    public static function get_instance(int $instanceid): stdClass {
        global $DB;

        if (!isloggedin() || isguestuser()) {
            throw new moodle_exception('noguestaccess', 'enrol');
        }

        $instance = enrol_is_enabled('gapply') ? $DB->get_record('enrol', [
            'id' => $instanceid,
            'enrol' => 'gapply',
            'status' => ENROL_INSTANCE_ENABLED,
        ]) : false;
        if (!$instance) {
            throw new moodle_exception('cannotenrol', 'enrol_gapply');
        }

        $course = get_course($instance->courseid);
        $context = context_course::instance($course->id);
        if (
            (!$course->visible && !has_capability('moodle/course:viewhiddencourses', $context))
            || (!\core_course_category::can_view_course_info($course) && !is_enrolled($context, null, '', true))
        ) {
            throw new moodle_exception('coursehidden');
        }

        return $instance;
    }

    /**
     * Get the current user's application.
     *
     * @param stdClass $instance Enrol instance.
     * @return stdClass|null The latest application, or null if there is none.
     */
    public static function get_application(stdClass $instance): ?stdClass {
        global $DB, $USER;

        $records = $DB->get_records(
            'enrol_gapply',
            ['instance' => $instance->id, 'userid' => $USER->id],
            'id DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Find out why the current user can't submit a new application.
     *
     * @param stdClass $instance Enrol instance.
     * @return array|null Null if they can apply. Otherwise the reason (full, notavailableyet, notavailableanymore
     *      or notready), its message, and the names of the missing profile fields.
     */
    public static function get_block_reason(stdClass $instance): ?array {
        $seats = self::get_available_seats($instance);
        if ($seats === 0 && !$instance->customchar2) {
            return [
                'reason' => 'full',
                'message' => get_string('fullseats', 'enrol_gapply', $instance->customchar1),
                'fields' => [],
            ];
        }

        if ($instance->customint7 > time()) {
            return [
                'reason' => 'notavailableyet',
                'message' => get_string('notavailableyet', 'enrol_gapply', userdate($instance->customint7)),
                'fields' => [],
            ];
        }

        if ($instance->customint8 > 0 && $instance->customint8 < time()) {
            return [
                'reason' => 'notavailableanymore',
                'message' => get_string('notavailableanymore', 'enrol_gapply', userdate($instance->customint8)),
                'fields' => [],
            ];
        }

        $fields = self::get_missing_profile_fields($instance);
        if ($fields) {
            return [
                'reason' => 'notready',
                'message' => get_string('profilefieldrequired', 'enrol_gapply'),
                'fields' => $fields,
            ];
        }

        return null;
    }

    /**
     * Get the number of seats left.
     *
     * @param stdClass $instance Enrol instance.
     * @return int|null Null if the seats are unlimited.
     */
    public static function get_available_seats(stdClass $instance): ?int {
        $seats = (int) $instance->customchar1;
        if ($seats <= 0) {
            return null;
        }
        $enrolled = count_enrolled_users(context_course::instance($instance->courseid), 'mod/assign:submit');
        return max(0, $seats - $enrolled);
    }

    /**
     * Get the names of the required profile fields the current user has not filled in.
     *
     * @param stdClass $instance Enrol instance.
     * @return string[]
     */
    private static function get_missing_profile_fields(stdClass $instance): array {
        global $CFG, $USER;

        if (empty($instance->customtext3)) {
            return [];
        }
        require_once($CFG->dirroot . '/user/profile/lib.php');

        $customfields = array_column(profile_get_custom_fields(), null, 'shortname');
        $profile = profile_user_record($USER->id);
        $missing = [];
        foreach (explode(',', $instance->customtext3) as $name) {
            if (strpos($name, 'profile_field_') === 0) {
                $shortname = substr($name, strlen('profile_field_'));
                // Ignore fields deleted from the site since.
                if (isset($customfields[$shortname]) && empty($profile->$shortname)) {
                    $missing[] = format_text($customfields[$shortname]->name, FORMAT_HTML);
                }
            } else if (empty($USER->$name)) {
                $missing[] = get_string($name);
            }
        }
        return $missing;
    }

    /**
     * Get the status of an application, taking the actual enrolment of an approved applicant into account.
     *
     * @param stdClass $instance Enrol instance.
     * @param stdClass $application Application record.
     * @return array The status (new, waitlisted, rejected, approved, active, expired, suspended or noenrolment) and the
     *      related time: when the enrolment starts if approved, when it ended if expired, otherwise when they applied.
     */
    public static function get_status(stdClass $instance, stdClass $application): array {
        global $DB;

        if ($application->status !== 'approved') {
            return [$application->status, (int) $application->timecreated];
        }

        $enrolment = $DB->get_record('user_enrolments', ['enrolid' => $instance->id, 'userid' => $application->userid]);
        if (!$enrolment) {
            return ['noenrolment', (int) $application->timecreated];
        }
        if ($enrolment->status == ENROL_USER_SUSPENDED) {
            return ['suspended', (int) $application->timecreated];
        }
        if ($enrolment->timestart != 0 && $enrolment->timestart >= time()) {
            return ['approved', (int) $enrolment->timestart];
        }
        if ($enrolment->timeend != 0 && $enrolment->timeend < time()) {
            return ['expired', (int) $enrolment->timeend];
        }
        return ['active', (int) $application->timecreated];
    }

    /**
     * Whether the applicant may withdraw an application.
     *
     * @param stdClass $instance Enrol instance.
     * @param stdClass $application Application record.
     * @return bool
     */
    public static function can_withdraw(stdClass $instance, stdClass $application): bool {
        return $instance->customchar3 == 1 && in_array($application->status, ['new', 'waitlisted'], true);
    }

    /**
     * Get what the instance asks for in an application.
     *
     * @param stdClass $instance Enrol instance.
     * @return array showtext, requiretext, showfiles and requirefiles as booleans; maxfiles and maxbytes, -1 for no
     *      limit; and filetypes as set by the teacher, empty for any.
     */
    public static function get_requirements(stdClass $instance): array {
        global $CFG;

        $context = context_course::instance($instance->courseid);
        return [
            'showtext' => $instance->customint1 == 1 || $instance->customint3 == 1,
            'requiretext' => $instance->customint1 == 1,
            'showfiles' => $instance->customint2 == 1 || $instance->customint4 == 1,
            'requirefiles' => $instance->customint2 == 1,
            'maxfiles' => (int) $instance->customint5 ?: -1,
            'maxbytes' => (int) get_user_max_upload_file_size($context, $CFG->maxbytes, (int) $instance->customint6),
            'filetypes' => trim($instance->customtext2 ?? ''),
        ];
    }

    /**
     * Check an application against what the instance asks for, when it doesn't come from the enrolment form.
     *
     * @param stdClass $instance Enrol instance.
     * @param string $text Application text, in HTML.
     * @param int $draftitemid Draft area with the attachments, 0 for none.
     * @throws moodle_exception If something is missing or not allowed.
     */
    public static function validate(stdClass $instance, string $text, int $draftitemid): void {
        global $USER;

        $requirements = self::get_requirements($instance);
        if ($requirements['requiretext'] && html_is_blank(str_replace(['&nbsp;', "\xc2\xa0"], ' ', $text))) {
            throw new moodle_exception('missingapplicationtext', 'enrol_gapply');
        }
        if (!$requirements['showfiles']) {
            return;
        }

        $files = $draftitemid ? get_file_storage()->get_area_files(
            context_user::instance($USER->id)->id,
            'user',
            'draft',
            $draftitemid,
            'id',
            false
        ) : [];
        if (!$files && ($requirements['requirefiles'] || $draftitemid)) {
            throw new moodle_exception('missingapplicationfile', 'enrol_gapply');
        }
        if ($requirements['maxfiles'] !== -1 && count($files) > $requirements['maxfiles']) {
            throw new moodle_exception('err_maxfiles', 'form', '', $requirements['maxfiles']);
        }

        $util = new filetypes_util();
        foreach ($files as $file) {
            if ($requirements['maxbytes'] > 0 && $file->get_filesize() > $requirements['maxbytes']) {
                throw new moodle_exception('maxbytesfile', 'error', '', (object) [
                    'file' => $file->get_filename(),
                    'size' => display_size($requirements['maxbytes']),
                ]);
            }
            if (!$util->is_allowed_file_type($file->get_filename(), $requirements['filetypes'])) {
                throw new moodle_exception('err_wrongfileextension', 'form', '', (object) [
                    'wrongfiles' => $file->get_filename(),
                    'allowlist' => $requirements['filetypes'],
                ]);
            }
        }
    }

    /**
     * Save a new application of the current user, and notify the people who manage applications.
     *
     * The caller checks that the user can apply, and that the text and files meet the requirements. Nothing happens if
     * the user already has an application, so a repeated request is harmless.
     *
     * @param stdClass $instance Enrol instance.
     * @param string $text Application text, in HTML.
     * @param int $draftitemid Draft area with the attachments, 0 for none.
     */
    public static function submit(stdClass $instance, string $text, int $draftitemid): void {
        global $DB, $USER;

        $lock = self::lock($instance);
        try {
            if (self::get_application($instance)) {
                return;
            }

            $context = context_course::instance($instance->courseid);
            $now = time();
            $transaction = $DB->start_delegated_transaction();
            $id = $DB->insert_record('enrol_gapply', (object) [
                'userid' => $USER->id,
                'instance' => $instance->id,
                'courseid' => $instance->courseid,
                'applytext' => $text,
                'format' => FORMAT_HTML,
                'applyfile' => $draftitemid ?: null,
                'status' => 'new',
                'usermodified' => $USER->id,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
            if ($draftitemid) {
                file_save_draft_area_files($draftitemid, $context->id, 'enrol_gapply', 'applyfile', $id, [
                    'subdirs' => 0,
                    'maxbytes' => $instance->customint6,
                    'maxfiles' => $instance->customint5,
                ]);
            }
            $application = $DB->get_record('enrol_gapply', ['id' => $id], '*', MUST_EXIST);
            application_submitted::create_from_application($application, $context)->trigger();
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }

        $course = get_course($instance->courseid);
        self::notify_managers(
            $instance,
            new moodle_url('/enrol/gapply/manage.php', ['id' => $instance->id, 'aid' => $id]),
            function () use ($course): array {
                global $USER;
                $coursename = format_text($course->fullname, FORMAT_HTML);
                return [
                    get_string('newapplicationfor', 'enrol_gapply', $coursename),
                    get_string('newapplicationtext', 'enrol_gapply', [
                        'coursefullname' => $coursename,
                        'username' => fullname($USER),
                    ]),
                ];
            }
        );
    }

    /**
     * Withdraw the current user's application, and notify the people who manage applications.
     *
     * Nothing happens if the user has no application, so a repeated request is harmless.
     *
     * @param stdClass $instance Enrol instance.
     * @param string $reason Why they withdraw, in plain text.
     * @throws moodle_exception If the course doesn't allow it, or the application has been processed.
     */
    public static function withdraw(stdClass $instance, string $reason): void {
        global $DB, $USER;

        $lock = self::lock($instance);
        try {
            $application = self::get_application($instance);
            if (!$application) {
                return;
            }
            if (!self::can_withdraw($instance, $application)) {
                throw new moodle_exception('cannotwithdraw', 'enrol_gapply');
            }

            $context = context_course::instance($instance->courseid);
            $transaction = $DB->start_delegated_transaction();
            $records = $DB->get_records('enrol_gapply', ['instance' => $instance->id, 'userid' => $USER->id]);
            $DB->delete_records('enrol_gapply', ['instance' => $instance->id, 'userid' => $USER->id]);
            foreach ($records as $record) {
                get_file_storage()->delete_area_files($context->id, 'enrol_gapply', 'applyfile', $record->id);
                application_withdrawn::create_from_application($record, $context)->trigger();
            }
            $transaction->allow_commit();
        } finally {
            $lock->release();
        }

        $course = get_course($instance->courseid);
        $reason = trim($reason);
        self::notify_managers(
            $instance,
            new moodle_url('/enrol/gapply/manage.php', ['id' => $instance->id]),
            function () use ($course, $reason): array {
                global $USER;
                return [
                    get_string('applicationwithdrawn', 'enrol_gapply'),
                    get_string('applicationwithdrawntext', 'enrol_gapply', (object) [
                        'coursefullname' => format_string($course->fullname),
                        'username' => fullname($USER),
                        'reason' => $reason === '' ? get_string('notprovided', 'enrol_gapply') : s($reason),
                    ]),
                ];
            }
        );
    }

    /**
     * Keep other requests of the same applicant out, as nothing in the database prevents two applications.
     *
     * @param stdClass $instance Enrol instance.
     * @return \core\lock\lock
     */
    private static function lock(stdClass $instance): \core\lock\lock {
        global $USER;

        $factory = \core\lock\lock_config::get_lock_factory('enrol_gapply');
        $lock = $factory->get_lock("applicant_{$instance->id}_{$USER->id}", self::LOCK_TIMEOUT);
        if (!$lock) {
            throw new moodle_exception('locktimeout');
        }
        return $lock;
    }

    /**
     * Notify the people who receive application notifications, from the current user.
     *
     * @param stdClass $instance Enrol instance.
     * @param moodle_url $url Where the notification leads.
     * @param callable $getcontent Returns the subject and text in the current language.
     */
    private static function notify_managers(stdClass $instance, moodle_url $url, callable $getcontent): void {
        global $USER;

        $enrol = enrol_get_plugin('gapply');
        $recipients = $enrol->get_application_notification_recipients(
            $instance,
            context_course::instance($instance->courseid)
        );
        $userecipientlang = get_config('enrol_gapply', 'sendnotificationinrecipientlang');

        foreach ($recipients as $recipient) {
            $previouslang = $userecipientlang ? force_current_language($recipient->lang) : null;
            try {
                [$subject, $text] = $getcontent();
                $enrol->send_notification($recipient, $USER, (object) [
                    'subject' => $subject,
                    'text' => $text,
                    'contexturl' => $url,
                    'contexturlname' => get_string('manageapplications', 'enrol_gapply'),
                ]);
            } finally {
                if ($userecipientlang) {
                    force_current_language($previouslang);
                }
            }
        }
    }
}
