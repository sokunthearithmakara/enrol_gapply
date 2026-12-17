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
 * Enrolment method handler for the Moodle App. The app evaluates this file and uses its last value.
 *
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const handler = {
    /**
     * Open the application page when the user chooses this method.
     *
     * @param {Object} method Enrolment method, from get_enrol_info().
     * @returns {Promise<boolean>} Always false: applying doesn't enrol the user, so the app must not open the course.
     */
    enrol: (method) => this.CoreNavigatorService.navigateToSitePath(
        `siteplugins/content/enrol_gapply/application_view/${method.id}`,
        {
            params: {
                title: method.name,
                args: {instanceid: method.id},
                // Show the current status, and the last one seen only when offline.
                preSets: {getFromCache: false, emergencyCache: true},
            },
        },
    ).then(() => false),

    /**
     * Nothing is cached for the method itself.
     *
     * @returns {Promise<void>}
     */
    invalidate: () => Promise.resolve(),
};

handler;
