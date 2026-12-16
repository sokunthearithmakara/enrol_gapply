// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

const prefix = 'plugin.enrol_gapply.';
const sites = this.CoreSitesProvider;
const site = sites.getCurrentSite();
const siteId = this.gapplyManagerSite || site?.getId();
const current = () => !!siteId && site?.getId() === siteId && sites.getCurrentSiteId() === siteId && sites.isLoggedIn();
const online = () => current() && this.CoreNetwork.isOnline();
const presets = () => ({getFromCache: false, saveToCache: false, emergencyCache: false, skipQueue: true, filter: false});
const offlineKey = prefix + 'appmanageroffline';
const instanceid = Number(this.CONTENT_OTHERDATA.instanceid);
const applicationid = Number(this.CONTENT_OTHERDATA.applicationid);
const courseid = Number(this.CONTENT_OTHERDATA.courseid);
const pageSize = 20;
let generation = 0;
let visible = true;

this.managerList = null;
this.managerOffset = 0;
this.managerPageSize = pageSize;
this.managerDetail = !!applicationid;
this.application = null;
this.loadingApplication = false;
this.savingApplication = false;
this.errorKey = '';
this.approvalSucceeded = false;
this.confirmApprove = false;
this.approvalRoleId = 0;
this.approvalGroups = [];
this.approvalMessage = '';
const destroyAttachments = setupGapplyAttachments.call(this, {site, online, getGeneration: () => generation, offlineKey});

const resetDetails = () => {
    this.application = null;
    this.confirmApprove = false;
    this.approvalRoleId = 0;
    this.approvalGroups = [];
    this.approvalMessage = '';
    this.closeAttachmentPreview();
    this.attachmentSaved = false;
};

const clear = (errorKey = '') => {
    generation++;
    resetDetails();
    this.managerList = null;
    this.errorKey = errorKey;
    this.loadingApplication = false;
    this.savingApplication = false;
};

const live = epoch => visible && generation === epoch && online();
const showError = error => {
    const key = error?.errorcode;
    const known = ['appbusy', 'appmanagerdenied', 'appmanagerinvalid', 'appmanagerprocessed', 'appmanagerchanged'];
    const denied = ['nopermissions', 'requireloginerror', 'requirelogin', 'invalidtoken', 'accessexception'];
    this.errorKey = !current() ? prefix + 'appmanagersite' : !online() ? offlineKey :
        prefix + (known.includes(key) ? key : denied.includes(key) ? 'appmanagerdenied' :
            key === 'invalidparameter' ? 'appmanagerinvalid' : 'anerroroccurred');
};

const positive = value => Number.isSafeInteger(value) && value > 0;
const pending = status => status === 'new' || status === 'waitlisted';
this.managerStatus = status => prefix + (['new', 'waitlisted', 'approved', 'rejected'].includes(status) ? status : 'appmanagerstatus');

const readDetail = async() => {
    const detail = await site.read('enrol_gapply_manager_get_application', {instanceid, applicationid}, presets());
    if (detail.instanceid !== instanceid || detail.applicationid !== applicationid || !positive(detail.courseid)) {
        throw {errorcode: 'appmanagerinvalid'};
    }
    return detail;
};

const readPage = async(offset) => {
    const list = await site.read('enrol_gapply_manager_list', {courseid, instanceid, offset, limit: pageSize}, presets());
    if (!positive(list.courseid) || (courseid && list.courseid !== courseid) || !Array.isArray(list.items) ||
            list.items.length > pageSize || list.items.some(item => !positive(item.instanceid) || !positive(item.applicationid) ||
                (instanceid && item.instanceid !== instanceid) || !pending(item.status))) {
        throw {errorcode: 'appmanagerinvalid'};
    }
    return list;
};

this.loadManagerPage = async(offset = this.managerOffset) => {
    if (!visible || this.loadingApplication || this.savingApplication) {
        return;
    }
    if (!online()) {
        clear(current() ? offlineKey : prefix + 'appmanagersite');
        return;
    }
    if (!Number.isSafeInteger(offset) || offset < 0 || offset % pageSize !== 0 ||
            (applicationid ? !positive(instanceid) || !positive(applicationid) : !positive(courseid) && !positive(instanceid))) {
        clear(prefix + 'appmanagerinvalid');
        return;
    }

    const epoch = ++generation;
    this.errorKey = '';
    resetDetails();
    this.managerList = null;
    this.loadingApplication = true;
    try {
        if (applicationid) {
            const detail = await readDetail();
            if (live(epoch)) {
                this.application = detail;
            }
        } else {
            let list = await readPage(offset);
            // A previously visited last page can disappear while processing an application.
            if (live(epoch) && offset && !list.items.length) {
                offset = 0;
                list = await readPage(offset);
            }
            if (live(epoch)) {
                this.managerList = list;
                this.managerOffset = offset;
            }
        }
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

const openManagerPage = (args, title) => {
    if (!online()) {
        clear(current() ? offlineKey : prefix + 'appmanagersite');
        return;
    }
    this.openContent(prefix + title, args, 'enrol_gapply', 'manager_page', {gapplyManagerSite: siteId}, presets(), false);
};

this.openManagerApplication = item => {
    if (this.managerList?.items.includes(item) && !this.loadingApplication) {
        openManagerPage({instanceid: item.instanceid, applicationid: item.applicationid}, 'applicationdetails');
    }
};

this.openManagerQueue = () => {
    if (positive(instanceid) && !this.savingApplication) {
        openManagerPage({instanceid}, 'manageapplications');
    }
};

this.managerCanApprove = detail => !!detail?.canapprove && pending(detail.status);
const roleAllowed = (detail, roleid) => roleid === 0 ? !!detail?.rolename :
    positive(roleid) && !!detail?.roles?.some(role => role.id === roleid);
this.managerRoleSelected = detail => roleAllowed(detail, this.approvalRoleId);
this.beginManagerApproval = () => {
    if (!online()) {
        clear(current() ? offlineKey : prefix + 'appmanagersite');
    } else if (this.managerCanApprove(this.application) && this.managerRoleSelected(this.application) &&
            !this.loadingApplication && !this.savingApplication) {
        this.closeAttachmentPreview();
        this.confirmApprove = true;
    }
};

const invalidateAfterApproval = id => {
    // These are current-account caches. Other accounts/devices will see new data on their own refresh.
    const tasks = [
        () => this.CoreEnrolService.invalidateCourseEnrolmentMethods(id, siteId),
        () => this.CoreCoursesProvider.invalidateCourse(id, siteId),
        () => this.CoreUserProvider.invalidateParticipantsList(id, siteId),
        () => this.AddonNotificationsProvider.invalidateNotificationsList(siteId),
    ];
    tasks.forEach(task => void Promise.resolve().then(task).catch(() => undefined));
};

this.approveManagerApplication = async() => {
    const reviewed = this.application;
    if (!visible || !this.confirmApprove || !this.managerCanApprove(reviewed) || !this.managerRoleSelected(reviewed) ||
            this.savingApplication || this.loadingApplication) {
        return;
    }
    if (!online()) {
        clear(current() ? offlineKey : prefix + 'appmanagersite');
        return;
    }

    const epoch = ++generation;
    this.savingApplication = true;
    this.errorKey = '';
    this.approvalSucceeded = false;
    const roleid = this.approvalRoleId;
    const groups = Array.isArray(this.approvalGroups) ? [...new Set(this.approvalGroups)] : [];
    const message = this.approvalMessage;
    // Discard the UI snapshot before mutating; ambiguous failures require a new uncached read before another attempt.
    resetDetails();
    try {
        const fresh = await readDetail();
        if (!live(epoch)) {
            return;
        }
        if (!this.managerCanApprove(fresh)) {
            this.application = fresh;
            this.errorKey = prefix + 'appmanagerprocessed';
            return;
        }
        if (!roleAllowed(fresh, roleid) || fresh.courseid !== reviewed.courseid || fresh.roleid !== reviewed.roleid ||
                fresh.timestart !== reviewed.timestart ||
                fresh.timeend !== reviewed.timeend || groups.some(id => !fresh.groups.some(group => group.id === id))) {
            this.application = fresh;
            this.errorKey = prefix + 'appmanagerchanged';
            return;
        }
        const result = await site.write('enrol_gapply_manager_approve', {
            instanceid, applicationid, roleid, timestart: -1, timeend: -1, groups, message,
        }, presets());
        if (!result.approved) {
            throw {errorcode: 'appmanagerinvalid'};
        }
        invalidateAfterApproval(fresh.courseid);
        if (live(epoch)) {
            this.approvalSucceeded = true;
            const detail = await readDetail();
            if (live(epoch) && !pending(detail.status)) {
                this.application = detail;
            }
        }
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

const disconnect = this.CoreNetwork.onDisconnect().subscribe(() => clear(offlineKey));
const logout = this.CoreEventsProvider.on(this.CoreEventsProvider.LOGOUT, () => {
    this.approvalSucceeded = false;
    this.managerOffset = 0;
    clear(prefix + 'appmanagersite');
}, siteId);
this.canLeave = () => !this.savingApplication;
this.ionViewWillEnter = () => {
    visible = true;
    if (!this.application && !this.managerList && !this.loadingApplication) {
        void this.loadManagerPage();
    }
};
this.ionViewWillLeave = () => {
    visible = false;
    this.approvalSucceeded = false;
    clear();
};
this.ngOnDestroy = () => {
    this.ionViewWillLeave();
    destroyAttachments();
    disconnect.unsubscribe();
    logout.off();
};
void this.loadManagerPage();
