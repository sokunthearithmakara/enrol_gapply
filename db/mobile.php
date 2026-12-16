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
 * Moodle App enrolment and application management handlers.
 *
 * @package    enrol_gapply
 * @copyright  2026 Digitech
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$addons = [
    'enrol_gapply' => [
        'handlers' => [
            'application' => [
                'delegate' => 'CoreEnrolDelegate',
                'enrolmentAction' => 'self',
                'method' => 'enrol_handler',
                'infoIcons' => [
                    [
                        'icon' => 'fas-file-lines',
                        'label' => 'plugin.enrol_gapply.pluginname',
                    ],
                ],
            ],
            'management' => [
                'delegate' => 'CoreCourseOptionsDelegate',
                'init' => 'manager_init',
                'method' => 'manager_page',
                'ismenuhandler' => true,
                'restricttoenrolledcourses' => false,
                'ptrenabled' => false,
                'displaydata' => [
                    'title' => 'manageapplications',
                    'icon' => 'fas-clipboard-list',
                ],
            ],
        ],
        'lang' => [
            ['acceptedfiletypes', 'enrol_gapply'],
            ['anerroroccurred', 'enrol_gapply'],
            ['appattachmenterror', 'enrol_gapply'],
            ['appattachmentpreview', 'enrol_gapply'],
            ['appattachmentsave', 'enrol_gapply'],
            ['appattachmentsaved', 'enrol_gapply'],
            ['appattachmentunavailable', 'enrol_gapply'],
            ['appbusy', 'enrol_gapply'],
            ['appfilelimits', 'enrol_gapply'],
            ['appfilemissing', 'enrol_gapply'],
            ['appinvaliddraft', 'enrol_gapply'],
            ['appinvalidtext', 'enrol_gapply'],
            ['applicationattachment', 'enrol_gapply'],
            ['applicationdetails', 'enrol_gapply'],
            ['applicationenddate', 'enrol_gapply'],
            ['applicationid', 'enrol_gapply'],
            ['applicationtext', 'enrol_gapply'],
            ['appmanagerchanged', 'enrol_gapply'],
            ['appmanagerdefaultroleunavailable', 'enrol_gapply'],
            ['appmanagerdenied', 'enrol_gapply'],
            ['appmanagerinvalid', 'enrol_gapply'],
            ['appmanagerlist', 'enrol_gapply'],
            ['appmanagernodate', 'enrol_gapply'],
            ['appmanageroffline', 'enrol_gapply'],
            ['appmanagerprocessed', 'enrol_gapply'],
            ['appmanagersite', 'enrol_gapply'],
            ['appmanagerstatus', 'enrol_gapply'],
            ['appliedon', 'enrol_gapply'],
            ['apply', 'enrol_gapply'],
            ['appoffline', 'enrol_gapply'],
            ['appprofilehelp', 'enrol_gapply'],
            ['approveapplication', 'enrol_gapply'],
            ['approved', 'enrol_gapply'],
            ['approvesuccess', 'enrol_gapply'],
            ['apptextlong', 'enrol_gapply'],
            ['appunavailable', 'enrol_gapply'],
            ['appwithdrawdenied', 'enrol_gapply'],
            ['areyousureyouwanttoapprove', 'enrol_gapply'],
            ['assigngroups', 'enrol_gapply'],
            ['assignrole', 'enrol_gapply'],
            ['availableseats', 'enrol_gapply'],
            ['defaultrole', 'enrol_gapply'],
            ['enrolenddate', 'enrol_gapply'],
            ['enrolstartdate', 'enrol_gapply'],
            ['manageapplications', 'enrol_gapply'],
            ['maxattachmentnum', 'enrol_gapply'],
            ['maxattachmentsize', 'enrol_gapply'],
            ['new', 'enrol_gapply'],
            ['next', 'enrol_gapply'],
            ['noapplications', 'enrol_gapply'],
            ['noapplicationtext', 'enrol_gapply'],
            ['noattachments', 'enrol_gapply'],
            ['outcomemessage', 'enrol_gapply'],
            ['pluginname', 'enrol_gapply'],
            ['previous', 'enrol_gapply'],
            ['rejected', 'enrol_gapply'],
            ['unlimitedseats', 'enrol_gapply'],
            ['waitlisted', 'enrol_gapply'],
            ['withdraw', 'enrol_gapply'],
            ['withdrawalreason', 'enrol_gapply'],
            ['withdrawapplicationconfirm', 'enrol_gapply'],
            ['withdrawmyapplication', 'enrol_gapply'],
        ],
    ],
];
