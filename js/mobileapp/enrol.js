// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

// A CoreEnrolDelegate method is evaluated with injected libraries, not in a content component; there is no openContent yet.
// Use the same site-plugin page route and arguments as the stock core-site-plugins-new-content directive.
({
    enrol: async(method) => {
        const instanceid = Number(method.id);
        if (!Number.isSafeInteger(instanceid) || instanceid <= 0 || method.type !== 'gapply') {
            return false;
        }
        const args = {instanceid};
        const hash = this.Md5.hashAsciiStr(JSON.stringify(args));
        try {
            const opened = await this.CoreNavigatorService.navigateToSitePath(`siteplugins/content/enrol_gapply/application_page/${hash}`, {
                params: {
                    title: 'plugin.enrol_gapply.pluginname',
                    args,
                    preSets: {getFromCache: false, saveToCache: false, emergencyCache: false},
                    ptrEnabled: false,
                },
            });
            if (!opened) {
                throw new Error('Navigation cancelled');
            }
        } catch (error) {
            const alert = await this.AlertController.create({
                message: this.TranslateService.instant('plugin.enrol_gapply.appunavailable'),
                buttons: [this.TranslateService.instant('core.ok')],
            });
            await alert.present();
        }
        // Opening or submitting an application is not enrolment. True would make core try to open the course.
        return false;
    },
    invalidate: (method) => this.CoreEnrolService.invalidateCourseEnrolmentMethods(method.courseid),
});
