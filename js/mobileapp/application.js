// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

const instanceid = Number(this.CONTENT_OTHERDATA.instanceid);
const site = this.CoreSitesProvider.getRequiredCurrentSite();
const siteId = this.CoreSitesProvider.getCurrentSiteId();
const online = () => this.CoreNetwork.isOnline() && this.CoreSitesProvider.getCurrentSiteId() === siteId;
const presets = () => ({getFromCache: false, saveToCache: false, emergencyCache: false, skipQueue: true, filter: false});
const prefix = 'plugin.enrol_gapply.';
let generation = 0;
let draftitemid = 0;

this.appText = this.FormBuilder.control('');
this.pendingFiles = [];
this.application = null;
this.loadingApplication = false;
this.savingApplication = false;
this.errorKey = '';
this.confirmWithdraw = false;
this.withdrawReason = '';
const destroyAttachments = setupGapplyAttachments.call(this, {
    site, online, getGeneration: () => generation, offlineKey: prefix + 'appoffline',
});

const removeTempFile = (entry) => new Promise(resolve => entry.remove(resolve, resolve));
const clearForm = () => {
    this.appText.reset('');
    const files = this.pendingFiles;
    this.pendingFiles = [];
    draftitemid = 0;
    this.withdrawReason = '';
    this.confirmWithdraw = false;
    files.forEach(file => void removeTempFile(file));
};

const showError = (error) => {
    const errorCode = error && error.errorcode;
    const code = errorCode === 'err_maxfiles' ? 'appfilelimits' : errorCode;
    const known = ['appbusy', 'appfilelimits', 'appfilemissing', 'appinvaliddraft', 'appinvalidtext',
        'apptextlong', 'appunavailable', 'appwithdrawdenied'];
    this.errorKey = prefix + (!online() ? 'appoffline' : known.includes(code) ? code : 'anerroroccurred');
};

const readApplication = async(epoch) => {
    const result = await site.read('enrol_gapply_get_application_state', {instanceid}, presets());
    if (generation !== epoch) {
        return;
    }
    this.application = result;
    if (result.state !== 'available') {
        clearForm();
    }
};

this.reloadApplication = async() => {
    if (this.loadingApplication || this.savingApplication) {
        return;
    }
    const epoch = generation;
    this.errorKey = '';
    this.loadingApplication = true;
    this.closeAttachmentPreview();
    this.attachmentSaved = false;
    this.application = null;
    try {
        if (!online()) {
            this.errorKey = prefix + 'appoffline';
            return;
        }
        await readApplication(epoch);
    } catch (error) {
        if (generation === epoch) {
            showError(error);
        }
    } finally {
        if (generation === epoch) {
            this.loadingApplication = false;
        }
    }
};

this.chooseAttachment = async() => {
    if (this.savingApplication || !this.application || !this.application.showfiles) {
        return;
    }
    if (!online()) {
        this.errorKey = prefix + 'appoffline';
        return;
    }
    if (this.application.maxfiles >= 0 && this.pendingFiles.length >= this.application.maxfiles) {
        this.errorKey = prefix + 'appfilelimits';
        return;
    }
    const epoch = generation;
    this.errorKey = '';
    this.savingApplication = true;
    try {
        // The stock picker explicitly returns a temporary copy. It requires the network here and does not upload yet.
        const file = await this.CoreFileUploaderHelperProvider.selectFile(this.application.maxbytes, false);
        if (generation !== epoch) {
            await removeTempFile(file);
            return;
        }
        this.pendingFiles = [...this.pendingFiles, file];
        draftitemid = 0;
    } catch (error) {
        // Picker cancellation normally has no application error to display.
        if (generation === epoch && error && error.message) {
            showError(error);
        }
    } finally {
        if (generation === epoch) {
            this.savingApplication = false;
        }
    }
};

this.removeAttachment = (index) => {
    if (this.savingApplication || !this.pendingFiles[index]) {
        return;
    }
    void removeTempFile(this.pendingFiles[index]);
    this.pendingFiles = this.pendingFiles.filter((file, i) => i !== index);
    draftitemid = 0;
};

const mutate = async(operation) => {
    const epoch = generation;
    this.errorKey = '';
    this.closeAttachmentPreview();
    this.attachmentSaved = false;
    this.savingApplication = true;
    try {
        await operation();
        if (generation !== epoch) {
            return;
        }
        clearForm();
        // Drop the pre-write state even if the follow-up read errors; allow the user to reconcile by retrying the read.
        const courseid = this.application.courseid;
        this.application = null;
        void this.CoreEnrolService.invalidateCourseEnrolmentMethods(courseid, siteId).catch(() => undefined);
        await readApplication(epoch);
    } catch (error) {
        if (generation === epoch) {
            showError(error);
        }
    } finally {
        if (generation === epoch) {
            this.savingApplication = false;
        }
    }
};

this.submitApplication = async() => {
    if (this.loadingApplication || this.savingApplication || !this.application || this.application.state !== 'available') {
        return;
    }
    if (!online()) {
        this.errorKey = prefix + 'appoffline';
        return;
    }
    if (this.application.requirefiles && !this.pendingFiles.length) {
        this.errorKey = prefix + 'appfilemissing';
        return;
    }
    const applytext = this.application.showtext ? (this.appText.value || '') : '';
    const epoch = generation;
    await mutate(async() => {
        if (this.pendingFiles.length && !draftitemid) {
            const uploaded = await this.CoreFileUploaderProvider.uploadOrReuploadFiles(this.pendingFiles, undefined, undefined, siteId);
            if (generation === epoch) {
                draftitemid = uploaded;
            }
        }
        if (generation !== epoch || !online()) {
            throw new Error('Application screen no longer active');
        }
        const result = await site.write('enrol_gapply_submit_application', {instanceid, applytext, draftitemid}, presets());
        if (!result.status) {
            throw new Error('Application not accepted');
        }
    });
};

this.withdrawApplication = async() => {
    if (this.loadingApplication || this.savingApplication || !this.application || !this.application.canwithdraw || !this.confirmWithdraw) {
        return;
    }
    if (!online()) {
        this.errorKey = prefix + 'appoffline';
        return;
    }
    const applicationid = this.application.applicationid;
    const reason = this.withdrawReason;
    await mutate(async() => {
        const result = await site.write('enrol_gapply_withdraw_application', {instanceid, applicationid, reason}, presets());
        if (!result.status) {
            throw new Error('Application not withdrawn');
        }
    });
};

const clearScreen = () => {
    generation++;
    this.application = null;
    this.errorKey = '';
    this.loadingApplication = false;
    this.savingApplication = false;
    this.closeAttachmentPreview();
    this.attachmentSaved = false;
    clearForm();
};

this.canLeave = () => !this.savingApplication;
this.ionViewWillEnter = () => {
    if (!this.application && !this.loadingApplication) {
        void this.reloadApplication();
    }
};
this.ionViewWillLeave = clearScreen;
this.ngOnDestroy = () => {
    clearScreen();
    destroyAttachments();
};
void this.reloadApplication();
