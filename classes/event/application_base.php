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

namespace enrol_gapply\event;

use core\event\base;
use moodle_url;
use stdClass;

/**
 * Base class for events about an enrolment application.
 *
 * Every application event has:
 * - objectid: the application id (enrol_gapply.id)
 * - context: the course context
 * - userid: who performed the action
 * - relateduserid: the applicant
 * - other['instanceid']: the enrolment instance id
 * - other['status']: the application status after the action; for removals, the status it had when removed
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class application_base extends base {
    /**
     * Create the event from an application record.
     *
     * @param stdClass $application The application record, as it is after the action.
     * @param \context_course $context The course context.
     * @param array $other Extra data for the event's other field.
     * @return static
     */
    public static function create_from_application(stdClass $application, \context_course $context, array $other = []) {
        $event = static::create([
            'objectid' => $application->id,
            'context' => $context,
            'relateduserid' => $application->userid,
            'other' => array_merge([
                'instanceid' => (int) $application->instance,
                'status' => $application->status,
            ], $other),
        ]);
        $event->add_record_snapshot('enrol_gapply', $application);
        return $event;
    }

    /**
     * Init method.
     */
    protected function init() {
        $this->data['objecttable'] = 'enrol_gapply';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    /**
     * Get the URL of the applications page.
     *
     * @return moodle_url
     */
    public function get_url() {
        return new moodle_url('/enrol/gapply/manage.php', ['id' => $this->other['instanceid']]);
    }

    /**
     * Validate the event data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();

        if (!isset($this->relateduserid)) {
            throw new \coding_exception('The \'relateduserid\' must be set.');
        }
        if (!isset($this->other['instanceid'])) {
            throw new \coding_exception('The \'instanceid\' value must be set in other.');
        }
        if (!isset($this->other['status'])) {
            throw new \coding_exception('The \'status\' value must be set in other.');
        }
    }

    /**
     * Mapping of the object id for restore.
     *
     * @return array
     */
    public static function get_objectid_mapping() {
        return ['db' => 'enrol_gapply', 'restore' => base::NOT_MAPPED];
    }

    /**
     * Mapping of the other fields for restore.
     *
     * @return array
     */
    public static function get_other_mapping() {
        return ['instanceid' => ['db' => 'enrol', 'restore' => 'enrol']];
    }
}
