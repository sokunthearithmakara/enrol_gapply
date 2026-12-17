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

/**
 * Data generator for enrol_gapply.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class enrol_gapply_generator extends component_generator_base {
    /**
     * Create an application enrolment instance in a course.
     *
     * @param stdClass $course The course.
     * @param array $fields Instance fields that override the defaults.
     * @return stdClass The enrol instance record.
     */
    public function create_instance(stdClass $course, array $fields = []): stdClass {
        global $DB;

        $plugin = enrol_get_plugin('gapply');
        $fields = array_merge($plugin->get_instance_defaults(), ['status' => ENROL_INSTANCE_ENABLED], $fields);
        $id = $plugin->add_instance($course, $fields);
        return $DB->get_record('enrol', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Create an application.
     *
     * @param array $record Must contain instance and userid; status defaults to new.
     * @return stdClass The application record.
     */
    public function create_application(array $record): stdClass {
        global $DB;

        if (empty($record['instance']) || empty($record['userid'])) {
            throw new coding_exception('An application needs instance and userid.');
        }
        $instance = $DB->get_record('enrol', ['id' => $record['instance'], 'enrol' => 'gapply'], '*', MUST_EXIST);
        $now = time();
        $record = array_merge([
            'courseid' => $instance->courseid,
            'applytext' => '',
            'format' => FORMAT_HTML,
            'status' => 'new',
            'outcomemessage' => '',
            'usermodified' => $record['userid'],
            'timecreated' => $now,
            'timemodified' => $now,
        ], $record);
        $id = $DB->insert_record('enrol_gapply', (object) $record);
        return $DB->get_record('enrol_gapply', ['id' => $id], '*', MUST_EXIST);
    }

    /**
     * Create a draft area with one file, as an upload does.
     *
     * @param stdClass $user Who uploads it.
     * @param string $filename File name.
     * @param string $content File content.
     * @param int|null $draftitemid Draft area to add the file to, null for a new one.
     * @return int The draft item id.
     */
    public function create_draft_file(
        stdClass $user,
        string $filename,
        string $content = 'content',
        ?int $draftitemid = null
    ): int {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        $draftitemid = $draftitemid ?? file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => context_user::instance($user->id)->id,
            'component' => 'user',
            'filearea' => 'draft',
            'itemid' => $draftitemid,
            'filepath' => '/',
            'filename' => $filename,
            'userid' => $user->id,
        ], $content);
        return $draftitemid;
    }
}
