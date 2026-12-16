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
use enrol_gapply\event\application_approved;
use enrol_gapply\external;
use invalid_parameter_exception;
use moodle_exception;
use moodle_url;
use stdClass;

/**
 * Shared Web and App approval policy and transaction.
 *
 * @package    enrol_gapply
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class approval {
    /** @var string[] States offered for action in the App. */
    const PENDING = ['new', 'waitlisted'];

    /** @var string[] The Web offers approval on the rejected tab as well. */
    private const WEB_APPROVABLE = ['new', 'waitlisted', 'rejected'];

    /**
     * Resolve this plugin's exact instance, independently of enablement for historical review.
     *
     * @param int $instanceid Enrolment instance ID.
     * @return stdClass
     */
    public static function instance(int $instanceid): stdClass {
        global $DB;
        $instance = $instanceid > 0 ? $DB->get_record('enrol', ['id' => $instanceid, 'enrol' => 'gapply']) : false;
        if (!$instance || (int) $instance->courseid === SITEID) {
            throw new invalid_parameter_exception('Invalid application enrolment instance.');
        }
        return $instance;
    }

    /**
     * Look up only a record in this exact course and instance, never using a user ID supplied by the caller.
     *
     * @param stdClass $instance Enrolment instance.
     * @param int $applicationid Application ID.
     * @return stdClass
     */
    public static function record(stdClass $instance, int $applicationid): stdClass {
        global $DB;
        $record = $applicationid > 0 ? $DB->get_record('enrol_gapply', [
            'id' => $applicationid,
            'instance' => $instance->id,
            'courseid' => $instance->courseid,
        ]) : false;
        if (!$record) {
            throw new invalid_parameter_exception('Application unavailable for this instance.');
        }
        return $record;
    }

    /**
     * Check the target's active account state without returning account fields to the client.
     *
     * @param stdClass $user Applicant account.
     * @return bool
     */
    private static function active_target(stdClass $user): bool {
        return (int) $user->id > 0 && !$user->deleted && !$user->suspended && $user->confirmed && $user->auth !== 'nologin'
            && !isguestuser($user);
    }

    /**
     * An applicant may not approve their record, including via a Moodle login-as session.
     *
     * @param int $userid Applicant user ID.
     * @return bool
     */
    private static function is_own_application(int $userid): bool {
        global $USER;
        return $userid === (int) $USER->id || (
            \core\session\manager::is_loggedinas() && $userid === (int) \core\session\manager::get_realuser()->id
        );
    }

    /**
     * Whether the App should offer approval. All mutable rules are checked again under the lock.
     *
     * @param stdClass $instance Enrolment instance.
     * @param stdClass $record Scoped application.
     * @param stdClass $user Applicant account.
     * @param array $roles Assignable roles in the course.
     * @return bool
     */
    public static function can_approve(stdClass $instance, stdClass $record, stdClass $user, array $roles): bool {
        global $DB;
        return $roles && enrol_is_enabled('gapply') && $instance->status == ENROL_INSTANCE_ENABLED
            && in_array($record->status, self::PENDING, true) && self::active_target($user)
            && !self::is_own_application((int) $user->id)
            && !$DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $user->id]);
    }

    /**
     * Commit a Web batch or one App approval. Reject a bad batch before enrolling anyone.
     *
     * @param int $instanceid Enrolment instance ID.
     * @param int[] $ids Application IDs.
     * @param int $roleid Course role; zero resolves the current instance role for the App only.
     * @param int $start Start time; -1 resolves the instance date for the App only.
     * @param int $end End time; -1 resolves the instance date for the App only.
     * @param int[] $groupids Existing groups in this course.
     * @param string $message Optional outcome message.
     * @param bool $mobile True for the App's narrower state transitions and defaults.
     * @param callable $authorize Validate the course context and management capability under the lock.
     */
    public static function approve(
        int $instanceid,
        array $ids,
        int $roleid,
        int $start,
        int $end,
        array $groupids,
        string $message,
        bool $mobile,
        callable $authorize
    ): void {
        if (!$ids || ($mobile && count($ids) !== 1)) {
            throw new invalid_parameter_exception('Select an application to approve.');
        }
        application::locked($instanceid, static function () use (
            $instanceid,
            $ids,
            $roleid,
            $start,
            $end,
            $groupids,
            $message,
            $mobile,
            $authorize
        ): void {
            $instance = self::instance($instanceid);
            $context = context_course::instance($instance->courseid);
            $authorize($context);
            if (!enrol_is_enabled('gapply') || $instance->status != ENROL_INSTANCE_ENABLED) {
                throw new invalid_parameter_exception('The application enrolment instance is disabled.');
            }
            if ($mobile) {
                $roleid = $roleid === 0 ? (int) $instance->roleid : $roleid;
                $start = $start === -1 ? (int) $instance->enrolstartdate : $start;
                $end = $end === -1 ? (int) $instance->enrolenddate : $end;
            }
            self::apply_approval($instance, $context, $ids, $roleid, $start, $end, $groupids, trim($message), $mobile);
        });
    }

    /**
     * Validate selections and write the approval, only while holding the instance lock.
     *
     * @param stdClass $instance Enrolment instance.
     * @param context_course $context Course context.
     * @param int[] $ids Application IDs.
     * @param int $roleid Assignable course role.
     * @param int $start Effective enrolment start.
     * @param int $end Effective enrolment end.
     * @param int[] $groupids Existing groups in this course.
     * @param string $message Outcome message.
     * @param bool $mobile Use App state restrictions.
     */
    private static function apply_approval(
        stdClass $instance,
        context_course $context,
        array $ids,
        int $roleid,
        int $start,
        int $end,
        array $groupids,
        string $message,
        bool $mobile
    ): void {
        global $DB, $USER, $CFG;
        require_once($CFG->dirroot . '/group/lib.php');

        $approvable = $mobile ? self::PENDING : self::WEB_APPROVABLE;
        $targets = [];
        foreach (array_unique($ids) as $id) {
            $record = self::record($instance, (int) $id);
            if (self::is_own_application((int) $record->userid)) {
                throw new invalid_parameter_exception('You cannot approve your own application.');
            }
            if (
                !in_array($record->status, $approvable, true) || isset($targets[$record->userid])
                || $DB->record_exists('user_enrolments', ['enrolid' => $instance->id, 'userid' => $record->userid])
            ) {
                throw new moodle_exception('appmanagerprocessed', 'enrol_gapply');
            }
            $user = \core_user::get_user($record->userid);
            if (!$user || !self::active_target($user)) {
                throw new invalid_parameter_exception('The applicant account is not active.');
            }
            $targets[$record->userid] = [$record, $user];
        }
        if ($roleid <= 0 || !array_key_exists($roleid, get_assignable_roles($context))) {
            throw new invalid_parameter_exception('Select a role you can assign in this course.');
        }
        $now = time();
        if ($start < 0 || $end < 0 || ($end && ($end <= $start || $end <= $now))) {
            throw new invalid_parameter_exception('The enrolment end must be after its start and must not have passed.');
        }
        $groups = [];
        if ($groupids) {
            require_capability('moodle/course:managegroups', $context);
            foreach (array_unique($groupids) as $id) {
                $group = $DB->get_record('groups', ['id' => $id, 'courseid' => $instance->courseid]);
                if (!$group) {
                    throw new invalid_parameter_exception('Select groups in this course only.');
                }
                $groups[] = $group;
            }
        }

        $course = get_course($instance->courseid);
        $enrol = enrol_get_plugin('gapply');
        $transaction = $DB->start_delegated_transaction();
        try {
            foreach ($targets as [$record, $user]) {
                $enrol->enrol_user($instance, $user->id, $roleid, $start, $end);
                foreach ($groups as $group) {
                    if (!groups_add_member((int) $group->id, $user)) {
                        throw new invalid_parameter_exception('The applicant could not be added to the selected group.');
                    }
                }
                $previous = $record->status;
                $record->status = 'approved';
                $record->outcomemessage = $message;
                $record->timemodified = $now;
                $record->usermodified = $USER->id;
                $DB->update_record('enrol_gapply', $record);
                application_approved::create_from_application($record, $context, [
                    'previousstatus' => $previous,
                    'roleid' => $roleid,
                    'timestart' => $start,
                    'timeend' => $end,
                    'groupids' => array_map('intval', array_column($groups, 'id')),
                ])->trigger();
                self::notify_approved($enrol, $instance, $course, $user, $message);
            }
        } catch (\Throwable $e) {
            $transaction->rollback($e);
        }
        // Moodle dispatches queued events and external message processing after its database commit.
        $transaction->allow_commit();
    }

    /**
     * Send the existing gapply approval notification in the configured recipient language.
     *
     * @param \enrol_gapply_plugin $enrol Plugin instance.
     * @param stdClass $instance Enrolment instance.
     * @param stdClass $course Course.
     * @param stdClass $user Applicant.
     * @param string $outcome Optional recorded outcome message.
     */
    private static function notify_approved(
        \enrol_gapply_plugin $enrol,
        stdClass $instance,
        stdClass $course,
        stdClass $user,
        string $outcome
    ): void {
        global $USER, $SESSION;
        $lang = $SESSION->lang ?? null;
        try {
            if (get_config('enrol_gapply', 'sendnotificationinrecipientlang')) {
                $SESSION->lang = $user->lang;
            }
            $subject = get_string('applicationapproved', 'enrol_gapply', format_text($course->fullname, FORMAT_HTML));
            $text = $subject;
            if ($outcome !== '') {
                $text .= "\n\n" . clean_text(trim(external::replace_tags($outcome, $user, $course, $instance)), FORMAT_HTML);
            }
            $enrol->send_notification($user, $USER, (object) [
                'subject' => $subject,
                'text' => $text,
                'contexturl' => new moodle_url('/course/view.php', ['id' => $course->id]),
                'contexturlname' => get_string('viewcourse', 'enrol_gapply'),
            ]);
        } finally {
            if ($lang === null) {
                unset($SESSION->lang);
            } else {
                $SESSION->lang = $lang;
            }
        }
    }
}
