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

namespace enrol_gapply\output;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../local/external_compat.php');

use context_course;
use context_system;
use enrol_gapply\external;
use enrol_gapply\local\applicant;
use external_util;
use moodle_url;
use stdClass;

/**
 * Content for the Moodle App.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class mobile {
    /**
     * Get the script that tells the app what to do when the user chooses this enrolment method.
     *
     * @return array
     */
    public static function enrol_handler(): array {
        return ['javascript' => self::get_script('enrol')];
    }

    /**
     * Get the page where the user applies, or sees the application they already have.
     *
     * The app compiles the template as code, so nothing a user or teacher wrote may go into it. All of that is in
     * otherdata instead. It is a single JSON object because the app also tries to decode separate values that happen
     * to start with a bracket.
     *
     * @param array $args Must contain instanceid.
     * @return array
     */
    public static function application_view(array $args): array {
        global $OUTPUT, $PAGE;

        require_login(null, false, null, false, true);
        $PAGE->set_context(context_system::instance());
        $instance = applicant::get_instance((int) ($args['instanceid'] ?? 0));

        return [
            'templates' => [
                [
                    'id' => 'main',
                    'html' => $OUTPUT->render_from_template('enrol_gapply/mobile_application', []),
                ],
            ],
            'javascript' => self::get_script('application'),
            'otherdata' => [
                'data' => json_encode(self::export_data($instance)),
            ],
        ];
    }

    /**
     * Get everything the page shows.
     *
     * @param stdClass $instance Enrol instance.
     * @return array
     */
    private static function export_data(stdClass $instance): array {
        $data = [
            'instanceid' => (int) $instance->id,
            'courseurl' => (new moodle_url('/course/view.php', ['id' => $instance->courseid]))->out(false),
            'message' => '',
            'color' => 'info',
            'enrolled' => is_enrolled(context_course::instance($instance->courseid), null, '', true),
            'missingfields' => [],
            'profileurl' => '',
            'application' => null,
            'form' => null,
        ];

        $application = applicant::get_application($instance);
        if ($application) {
            [$status, $time] = applicant::get_status($instance, $application);
            [$data['message'], $data['color']] = self::get_status_message($status, $time);
            $data['application'] = self::export_application($instance, $application);
            return $data;
        }

        if ($data['enrolled']) {
            $data['message'] = get_string('alreadyenrolled', 'enrol_gapply');
            $data['color'] = 'success';
            return $data;
        }

        $block = applicant::get_block_reason($instance);
        if ($block) {
            $data['message'] = $block['message'];
            $data['color'] = 'warning';
            if ($block['fields']) {
                $data['missingfields'] = array_map(fn($name) => html_to_text($name, 0, false), $block['fields']);
                $data['profileurl'] = (new moodle_url('/user/edit.php'))->out(false);
            }
            return $data;
        }

        $context = context_course::instance($instance->courseid);
        $data['form'] = applicant::get_requirements($instance) + [
            'instructions' => format_text($instance->customtext1 ?? '', FORMAT_HTML, ['context' => $context]),
            'deadline' => $instance->customint8 > 0
                ? get_string('applicationends', 'enrol_gapply', userdate($instance->customint8)) : '',
            'seats' => applicant::get_available_seats($instance),
        ];
        return $data;
    }

    /**
     * Get what the page shows of an application.
     *
     * @param stdClass $instance Enrol instance.
     * @param stdClass $application Application record.
     * @return array
     */
    private static function export_application(stdClass $instance, stdClass $application): array {
        global $USER;

        $context = context_course::instance($instance->courseid);
        $outcome = trim(external::replace_tags(
            $application->outcomemessage ?? '',
            $USER,
            get_course($instance->courseid),
            $instance
        ));
        return [
            'id' => (int) $application->id,
            'text' => format_text($application->applytext ?? '', $application->format, ['context' => $context]),
            'files' => external_util::get_area_files($context->id, 'enrol_gapply', 'applyfile', $application->id),
            'outcomemessage' => $outcome === '' ? '' : '<p>' . nl2br(s($outcome)) . '</p>',
            'canwithdraw' => applicant::can_withdraw($instance, $application),
        ];
    }

    /**
     * Get the message for the status of an application, and the color of the card it is in.
     *
     * @param string $status Status from applicant::get_status().
     * @param int $time Time from applicant::get_status().
     * @return string[]
     */
    private static function get_status_message(string $status, int $time): array {
        $messages = [
            'new' => ['alreadyapplied', 'info'],
            'waitlisted' => ['youhavebeenwaitlisted', 'warning'],
            'rejected' => ['youhavebeenrejected', 'danger'],
            'approved' => ['enrollmentapproved', 'success'],
            'active' => ['alreadyenrolled', 'success'],
            'expired' => ['enrolmentexpired', 'danger'],
            'suspended' => ['enrolmentsuspended', 'danger'],
            'noenrolment' => ['cannotenrol', 'danger'],
        ];
        [$string, $color] = $messages[$status];
        return [get_string($string, 'enrol_gapply', userdate($time)), $color];
    }

    /**
     * Read a script for the app.
     *
     * @param string $name File name without extension.
     * @return string
     */
    private static function get_script(string $name): string {
        global $CFG;
        return file_get_contents("$CFG->dirroot/enrol/gapply/mobile/js/$name.js");
    }
}
