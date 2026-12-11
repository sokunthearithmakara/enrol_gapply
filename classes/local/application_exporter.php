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

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/external_compat.php');

use context;
use external_files;
use external_format_value;
use external_multiple_structure;
use external_single_structure;
use external_value;
use external_util as util;
use core_user\fields;
use stdClass;

/**
 * Builds the JSON shape of an application for the web service API.
 *
 * The list and get functions share this class, so the two can't drift apart.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class application_exporter {
    /** @var string[] Valid application statuses. */
    const STATUSES = ['new', 'approved', 'waitlisted', 'rejected'];

    /** @var string Prefix for user columns in the query. */
    const USER_PREFIX = 'u_';

    /**
     * Get the SQL to select an application with its user and enrolment, in one query.
     *
     * Select from {enrol_gapply} g; the parts join {user} u and {user_enrolments} ue.
     * Only the identity fields the current user may see in $context are selected.
     *
     * @param context $context The context identity fields are checked in.
     * @return array [string $select, string $joins, array $params, string[] $identityfields]
     */
    public static function get_sql(context $context): array {
        $identityfields = fields::get_identity_fields($context);
        $userfields = fields::for_identity($context)->with_name()->get_sql('u', true, self::USER_PREFIX, '', true);

        $select = "g.*, ue.status AS uestatus, ue.timestart AS uetimestart, ue.timeend AS uetimeend
                   {$userfields->selects}";
        $joins = "JOIN {user} u ON u.id = g.userid AND u.deleted = 0
                  {$userfields->joins}
             LEFT JOIN {user_enrolments} ue ON ue.enrolid = g.instance AND ue.userid = g.userid";
        return [$select, $joins, $userfields->params, $identityfields];
    }

    /**
     * Structure of one application.
     *
     * @param bool $details Include the application text, outcome message and files.
     * @return external_single_structure
     */
    public static function get_structure(bool $details = false): external_single_structure {
        $fields = [
            'id' => new external_value(PARAM_INT, 'Application id'),
            'instanceid' => new external_value(PARAM_INT, 'Enrolment instance id'),
            'courseid' => new external_value(PARAM_INT, 'Course id'),
            'status' => new external_value(PARAM_ALPHA, 'Status: ' . implode(', ', self::STATUSES)),
            'timecreated' => new external_value(PARAM_INT, 'Time the application was submitted'),
            'timemodified' => new external_value(PARAM_INT, 'Time the application was last changed'),
            'usermodified' => new external_value(PARAM_INT, 'Id of the user who last changed the application'),
            'attachmentcount' => new external_value(PARAM_INT, 'Number of attached files'),
            'enrolment' => new external_single_structure([
                'status' => new external_value(PARAM_ALPHA, 'Enrolment through this instance: active, suspended or none'),
                'timestart' => new external_value(PARAM_INT, 'Enrolment start time, 0 for none'),
                'timeend' => new external_value(PARAM_INT, 'Enrolment end time, 0 for none'),
            ], 'The applicant\'s actual enrolment, which can differ from the application status'),
            'user' => new external_single_structure([
                'id' => new external_value(PARAM_INT, 'User id'),
                'fullname' => new external_value(PARAM_NOTAGS, 'Full name'),
                'identity' => new external_multiple_structure(
                    new external_single_structure([
                        'name' => new external_value(PARAM_ALPHANUMEXT, 'Field name, e.g. email or profile_field_shortname'),
                        'label' => new external_value(PARAM_TEXT, 'Field label'),
                        'value' => new external_value(PARAM_RAW, 'Field value'),
                    ]),
                    'Identity fields the caller is allowed to see'
                ),
            ], 'The applicant'),
        ];
        if ($details) {
            $fields['applytext'] = new external_value(PARAM_RAW, 'Application text');
            $fields['applytextformat'] = new external_format_value('applytext');
            $fields['outcomemessage'] = new external_value(
                PARAM_RAW,
                'Message sent to the applicant with the outcome, with its tags filled in'
            );
            $fields['outcomemessageformat'] = new external_format_value('outcomemessage');
            $fields['files'] = new external_files('Attached files');
        }
        return new external_single_structure($fields);
    }

    /**
     * Export application records fetched with the SQL from get_sql().
     *
     * @param stdClass[] $records The records.
     * @param string[] $identityfields Identity fields from get_sql().
     * @param bool $details Include the application text, outcome message and files.
     * @return array[]
     */
    public static function export_records(array $records, array $identityfields, bool $details = false): array {
        global $DB;

        if (!$records) {
            return [];
        }

        // Count attachments for the whole page in one query.
        [$insql, $params] = $DB->get_in_or_equal(array_keys($records), SQL_PARAMS_NAMED);
        $params['component'] = 'enrol_gapply';
        $params['filearea'] = 'applyfile';
        $params['dot'] = '.';
        $counts = $DB->get_records_sql_menu(
            "SELECT itemid, COUNT(1)
               FROM {files}
              WHERE component = :component AND filearea = :filearea AND filename <> :dot AND itemid $insql
           GROUP BY itemid",
            $params
        );

        $labels = [];
        foreach ($identityfields as $field) {
            $labels[$field] = fields::get_display_name($field);
        }
        $namefields = fields::get_name_fields();

        $result = [];
        foreach ($records as $record) {
            $context = \context_course::instance($record->courseid);

            $user = (object) ['id' => $record->userid];
            foreach ($namefields as $field) {
                $user->$field = $record->{self::USER_PREFIX . $field} ?? '';
            }
            $identity = [];
            foreach ($identityfields as $field) {
                $value = $record->{self::USER_PREFIX . $field} ?? null;
                if ($value !== null && $value !== '') {
                    $identity[] = ['name' => $field, 'label' => $labels[$field], 'value' => (string) $value];
                }
            }

            if ($record->uestatus === null) {
                $enrolment = ['status' => 'none', 'timestart' => 0, 'timeend' => 0];
            } else {
                $enrolment = [
                    'status' => (int) $record->uestatus === ENROL_USER_ACTIVE ? 'active' : 'suspended',
                    'timestart' => (int) $record->uetimestart,
                    'timeend' => (int) $record->uetimeend,
                ];
            }

            $item = [
                'id' => (int) $record->id,
                'instanceid' => (int) $record->instance,
                'courseid' => (int) $record->courseid,
                'status' => $record->status,
                'timecreated' => (int) $record->timecreated,
                'timemodified' => (int) $record->timemodified,
                'usermodified' => (int) $record->usermodified,
                'attachmentcount' => (int) ($counts[$record->id] ?? 0),
                'enrolment' => $enrolment,
                'user' => [
                    'id' => (int) $record->userid,
                    'fullname' => fullname($user, has_capability('moodle/site:viewfullnames', $context)),
                    'identity' => $identity,
                ],
            ];

            if ($details) {
                [$item['applytext'], $item['applytextformat']] = self::format_text(
                    $record->applytext ?? '',
                    $record->format ?? FORMAT_HTML,
                    $context
                );
                // Stored as a template; fill in the tags and format it as plain text, as the applicant sees it.
                $outcomemessage = trim(\enrol_gapply\external::replace_tags(
                    $record->outcomemessage ?? '',
                    $user,
                    get_course($record->courseid),
                    null
                ));
                [$item['outcomemessage'], $item['outcomemessageformat']] = self::format_text(
                    $outcomemessage,
                    FORMAT_PLAIN,
                    $context
                );
                $item['files'] = util::get_area_files($context->id, 'enrol_gapply', 'applyfile', $record->id);
            }
            $result[] = $item;
        }
        return $result;
    }

    /**
     * Format text for an external API response across supported Moodle versions.
     *
     * @param string $text Text to format.
     * @param int $format Moodle text format.
     * @param context $context Context for the text.
     * @return array Formatted text and its format.
     */
    private static function format_text(string $text, int $format, context $context): array {
        if (method_exists(util::class, 'format_text')) {
            return util::format_text($text, $format, $context);
        }

        return \external_format_text($text, $format, $context);
    }
}
