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

/**
 * Moodle App handler and native screen shell. No applicant data is returned here.
 *
 * @package    enrol_gapply
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
final class mobile {
    /**
     * Return the JavaScript mapping for CoreEnrolDelegate.
     *
     * @return array
     */
    public static function enrol_handler(): array {
        require_login(null, false, null, false, true);
        return ['javascript' => file_get_contents(__DIR__ . '/../../js/mobileapp/enrol.js')];
    }

    /**
     * Return a non-personal native page shell. The page reads user state from the non-cached applicant WS.
     *
     * @param array $args Route arguments from tool_mobile_get_content.
     * @return array
     */
    public static function application_page(array $args): array {
        global $OUTPUT;
        require_login(null, false, null, false, true);
        $id = clean_param($args['instanceid'] ?? 0, PARAM_INT);
        if ($id <= 0 || isguestuser()) {
            throw new \moodle_exception('appunavailable', 'enrol_gapply');
        }
        return [
            'templates' => [[
                'id' => 'main',
                'html' => $OUTPUT->render_from_template('enrol_gapply/mobileapp/application', []),
            ]],
            'javascript' => self::script('attachments') . "\n" . self::script('application'),
            'otherdata' => ['instanceid' => $id],
        ];
    }

    /**
     * Initialise management links and restrict the course entry to this user's eligible courses.
     *
     * @return array
     */
    public static function manager_init(): array {
        global $DB;

        require_login(null, false, null, false, true);
        $allowed = [];
        if (!isguestuser()) {
            $courses = get_user_capability_course('enrol/gapply:manage', null, true, 'visible,category') ?: [];
            foreach (array_chunk($courses, 500) as $chunk) {
                [$candidatesql, $params] = $DB->get_in_or_equal(array_column($chunk, 'id'));
                $configured = $DB->get_fieldset_select(
                    'enrol',
                    'DISTINCT courseid',
                    "enrol = ? AND courseid $candidatesql",
                    array_merge(['gapply'], $params)
                );
                $configured = array_fill_keys($configured, true);
                foreach ($chunk as $course) {
                    if (
                        $course->id != SITEID && isset($configured[$course->id])
                        && can_access_course($course, null, 'enrol/gapply:manage', true)
                    ) {
                        $allowed[] = (int) $course->id;
                    }
                }
            }
        }

        // Even when there are no eligible courses, keep the link handler for native authorization errors.
        return ['restrict' => ['courses' => $allowed], 'javascript' => self::script('manager_init')];
    }

    /**
     * Return a non-personal native shell. All management data is fetched from the scoped, uncached APIs.
     *
     * @param array $args Route arguments from tool_mobile_get_content.
     * @return array
     */
    public static function manager_page(array $args): array {
        global $OUTPUT;

        require_login(null, false, null, false, true);
        if (isguestuser()) {
            throw new \moodle_exception('appmanagerdenied', 'enrol_gapply');
        }
        $route = [];
        foreach (['courseid', 'instanceid', 'applicationid'] as $name) {
            $value = $args[$name] ?? '0';
            if (!is_scalar($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/', (string) $value)) {
                throw new \moodle_exception('appmanagerinvalid', 'enrol_gapply');
            }
            $route[$name] = (int) $value;
        }
        if (
            (!$route['courseid'] && !$route['instanceid'])
            || ($route['applicationid'] && (!$route['instanceid'] || $route['courseid']))
        ) {
            throw new \moodle_exception('appmanagerinvalid', 'enrol_gapply');
        }

        return [
            'templates' => [[
                'id' => 'main',
                'html' => $OUTPUT->render_from_template('enrol_gapply/mobileapp/manager', []),
            ]],
            'javascript' => self::script('attachments') . "\n" . self::script('manager'),
            'otherdata' => $route,
        ];
    }

    /**
     * Read a plugin-owned site-plugin script.
     *
     * @param string $name Internal script name.
     * @return string
     */
    private static function script(string $name): string {
        return file_get_contents(__DIR__ . '/../../js/mobileapp/' . $name . '.js');
    }
}
