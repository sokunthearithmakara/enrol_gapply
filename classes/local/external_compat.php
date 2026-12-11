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
 * Compatibility aliases for the external API classes.
 *
 * Moodle 4.1 exposes these classes in the global namespace, while Moodle 5
 * uses the core_external namespace.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if (!class_exists('core_external\\external_api') && !class_exists('external_api')) {
    require_once($CFG->libdir . '/externallib.php');
}

foreach (
    [
    'external_api' => 'core_external\\external_api',
    'external_files' => 'core_external\\external_files',
    'external_format_value' => 'core_external\\external_format_value',
    'external_function_parameters' => 'core_external\\external_function_parameters',
    'external_multiple_structure' => 'core_external\\external_multiple_structure',
    'external_single_structure' => 'core_external\\external_single_structure',
    'external_util' => 'core_external\\util',
    'external_value' => 'core_external\\external_value',
    'external_warnings' => 'core_external\\external_warnings',
    ] as $legacyclass => $namespacedclass
) {
    if (!class_exists($legacyclass) && class_exists($namespacedclass)) {
        class_alias($namespacedclass, $legacyclass);
    }
}
