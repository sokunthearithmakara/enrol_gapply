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

namespace enrol_gapply\privacy;

use context;
use context_course;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Privacy Subsystem implementation for enrol_gapply.
 *
 * Applications are stored per course, so all data lives in the course context. Deletions here
 * remove data directly and trigger no application events, following core convention.
 *
 * @package    enrol_gapply
 * @copyright  2023 Sokunthearith Makara
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {
    /**
     * Describe the data this plugin stores.
     *
     * @param collection $collection The collection to add to.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('enrol_gapply', [
            'userid' => 'privacy:metadata:enrol_gapply:userid',
            'courseid' => 'privacy:metadata:enrol_gapply:courseid',
            'applytext' => 'privacy:metadata:enrol_gapply:applytext',
            'status' => 'privacy:metadata:enrol_gapply:status',
            'outcomemessage' => 'privacy:metadata:enrol_gapply:outcomemessage',
            'usermodified' => 'privacy:metadata:enrol_gapply:usermodified',
            'timecreated' => 'privacy:metadata:enrol_gapply:timecreated',
            'timemodified' => 'privacy:metadata:enrol_gapply:timemodified',
        ], 'privacy:metadata:enrol_gapply');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:core_files');
        $collection->add_subsystem_link('core_message', [], 'privacy:metadata:core_message');
        return $collection;
    }

    /**
     * Get the course contexts where the user has applied.
     *
     * @param int $userid The user.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        $sql = "SELECT ctx.id
                  FROM {context} ctx
                  JOIN {enrol_gapply} g ON g.courseid = ctx.instanceid AND ctx.contextlevel = :contextlevel
                 WHERE g.userid = :userid";
        $contextlist = new contextlist();
        $contextlist->add_from_sql($sql, ['contextlevel' => CONTEXT_COURSE, 'userid' => $userid]);
        return $contextlist;
    }

    /**
     * Get the users who have applied in a course context.
     *
     * @param userlist $userlist The userlist to add to.
     */
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof context_course) {
            return;
        }
        $userlist->add_from_sql(
            'userid',
            'SELECT userid FROM {enrol_gapply} WHERE courseid = :courseid',
            ['courseid' => $context->instanceid]
        );
    }

    /**
     * Export the user's applications and their attachments.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;

        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof context_course) {
                continue;
            }
            $records = $DB->get_recordset(
                'enrol_gapply',
                ['userid' => $userid, 'courseid' => $context->instanceid],
                'id'
            );
            foreach ($records as $record) {
                $subcontext = [get_string('enrolmentapplications', 'enrol_gapply'), $record->id];
                $data = (object) [
                    'status' => get_string($record->status, 'enrol_gapply'),
                    'applicationtext' => format_text($record->applytext, $record->format, ['context' => $context]),
                    'outcomemessage' => format_text($record->outcomemessage ?? '', FORMAT_MOODLE, ['context' => $context]),
                    'timecreated' => transform::datetime($record->timecreated),
                    'timemodified' => transform::datetime($record->timemodified),
                ];
                writer::with_context($context)
                    ->export_data($subcontext, $data)
                    ->export_area_files($subcontext, 'enrol_gapply', 'applyfile', $record->id);
            }
            $records->close();
        }
    }

    /**
     * Delete all applications in a course context.
     *
     * @param context $context The context.
     */
    public static function delete_data_for_all_users_in_context(context $context) {
        global $DB;

        if (!$context instanceof context_course) {
            return;
        }
        get_file_storage()->delete_area_files($context->id, 'enrol_gapply', 'applyfile');
        $DB->delete_records('enrol_gapply', ['courseid' => $context->instanceid]);
    }

    /**
     * Delete the user's applications in the approved contexts.
     *
     * @param approved_contextlist $contextlist The approved contexts.
     */
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        $userid = $contextlist->get_user()->id;
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof context_course) {
                self::delete_applications($context, [$userid]);
            }
        }
    }

    /**
     * Delete the applications of several users in one course context.
     *
     * @param approved_userlist $userlist The approved users.
     */
    public static function delete_data_for_users(approved_userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof context_course && $userlist->get_userids()) {
            self::delete_applications($context, $userlist->get_userids());
        }
    }

    /**
     * Delete the applications of some users in a course, with their attachments.
     *
     * @param context_course $context The course context.
     * @param int[] $userids The users.
     */
    protected static function delete_applications(context_course $context, array $userids): void {
        global $DB;

        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['courseid'] = $context->instanceid;
        $select = "courseid = :courseid AND userid $insql";

        get_file_storage()->delete_area_files_select(
            $context->id,
            'enrol_gapply',
            'applyfile',
            "IN (SELECT id FROM {enrol_gapply} WHERE $select)",
            $params
        );
        $DB->delete_records_select('enrol_gapply', $select, $params);
    }
}
