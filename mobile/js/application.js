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
 * Application page for the Moodle App. The app runs this file with the page as "this".
 *
 * It uses then() rather than await, because the app doesn't notice changes made after a native await.
 *
 * @copyright  2026 Sokunthearith Makara <sokunthearithmakara@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

this.textControl = this.FormBuilder.control('');
this.files = [];
this.reason = '';
this.sending = false;
this.error = '';

const translate = (name) => this.TranslateService.instant('plugin.enrol_gapply.' + name);

/**
 * Whether the editor has no text, image or other media.
 *
 * @param {string} html Editor content.
 * @returns {boolean}
 */
const isBlank = (html) => {
    const body = new DOMParser().parseFromString(html, 'text/html').body;
    return !body.textContent.trim() && !body.querySelector('img, video, audio, iframe, object, embed');
};

/**
 * Upload the files and submit the application. What the user entered stays there if it fails.
 */
this.apply = () => {
    const form = this.CONTENT_OTHERDATA.data.form;
    const applytext = form.showtext ? this.textControl.value || '' : '';
    const files = form.showfiles ? this.files : [];

    this.error = '';
    if (form.requiretext && isBlank(applytext)) {
        this.error = translate('missingapplicationtext');
    } else if (form.requirefiles && !files.length) {
        this.error = translate('missingapplicationfile');
    }
    if (this.error || this.sending) {
        return;
    }

    this.sending = true;
    const upload = files.length ? this.CoreFileUploaderProvider.uploadOrReuploadFiles(files) : Promise.resolve(0);
    upload.then((draftitemid) => this.CoreSitesProvider.getCurrentSite().write('enrol_gapply_apply', {
        instanceid: this.CONTENT_OTHERDATA.data.instanceid,
        applytext,
        draftitemid,
    })).then(() => {
        this.CoreFileUploaderProvider.clearTmpFiles(files);
        this.files = [];
        this.textControl.setValue('');
        return this.refreshContent();
    }).catch((error) => {
        this.error = error?.message || translate('anerroroccurred');
    }).then(() => {
        this.sending = false;
    });
};
