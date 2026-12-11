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

/**
 * Event fired when an application is deleted, other than by the applicant withdrawing it.
 *
 * The application record is deleted; other['status'] is the status it had.
 * other['reason'] is one of: manual (deleted from the applications page),
 * unenrolled (the applicant was unenrolled) or instancedeleted (the enrolment instance was deleted).
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class application_deleted extends application_base {
    /** @var string Deleted from the applications page. */
    const REASON_MANUAL = 'manual';

    /** @var string Deleted because the applicant was unenrolled. */
    const REASON_UNENROLLED = 'unenrolled';

    /** @var string Deleted because the enrolment instance was deleted. */
    const REASON_INSTANCEDELETED = 'instancedeleted';

    /**
     * Validate the event data.
     *
     * @throws \coding_exception
     */
    protected function validate_data() {
        parent::validate_data();

        $reasons = [self::REASON_MANUAL, self::REASON_UNENROLLED, self::REASON_INSTANCEDELETED];
        if (!isset($this->other['reason']) || !in_array($this->other['reason'], $reasons, true)) {
            throw new \coding_exception('The \'reason\' value in other must be one of: ' . implode(', ', $reasons) . '.');
        }
    }

    /**
     * Init method.
     */
    protected function init() {
        parent::init();
        $this->data['crud'] = 'd';
    }

    /**
     * Returns localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string('eventapplicationdeleted', 'enrol_gapply');
    }

    /**
     * Returns a description of what happened.
     *
     * @return string
     */
    public function get_description() {
        return "The user with id '$this->userid' deleted the enrolment application with id '$this->objectid' " .
            "of the user with id '$this->relateduserid' for the enrolment instance with id '{$this->other['instanceid']}'.";
    }
}
