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
 * Moodle App support for applicants.
 *
 * @package    enrol_gapply
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$addons = [
    'enrol_gapply' => [
        'handlers' => [
            'application' => [
                'delegate' => 'CoreEnrolDelegate',
                'method' => 'enrol_handler',
                'enrolmentAction' => 'self',
                'infoIcons' => [
                    [
                        'icon' => 'fas-file-signature',
                        'label' => 'plugin.enrol_gapply.pluginname',
                    ],
                ],
            ],
        ],
        'lang' => [
            ['anerroroccurred', 'enrol_gapply'],
            ['applicationdetails', 'enrol_gapply'],
            ['applicationid', 'enrol_gapply'],
            ['applicationtext', 'enrol_gapply'],
            ['apply', 'enrol_gapply'],
            ['availableseats', 'enrol_gapply'],
            ['editmyprofile', 'enrol_gapply'],
            ['missingapplicationfile', 'enrol_gapply'],
            ['missingapplicationtext', 'enrol_gapply'],
            ['outcomemessage', 'enrol_gapply'],
            ['pluginname', 'enrol_gapply'],
            ['unlimitedseats', 'enrol_gapply'],
            ['viewcourse', 'enrol_gapply'],
            ['withdrawalreason', 'enrol_gapply'],
            ['withdrawalsuccess', 'enrol_gapply'],
            ['withdrawapplicationconfirm', 'enrol_gapply'],
            ['withdrawmyapplication', 'enrol_gapply'],
        ],
    ],
];
