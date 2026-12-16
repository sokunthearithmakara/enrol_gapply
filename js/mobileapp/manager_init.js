// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

const sites = this.CoreSitesProvider;
const managePath = '/enrol/gapply/manage.php';
const prefix = 'plugin.enrol_gapply.';
const siteBase = site => {
    try {
        const url = new URL(site.getURL());
        return url.origin + url.pathname.replace(/\/+$/, '');
    } catch (error) {
        return '';
    }
};
// Delegate registrations outlive a site session. Bind each to the base that installed this script.
const registeredBase = siteBase(sites.getCurrentSite());
const registration = this.Md5.hashAsciiStr(registeredBase);

const alert = async(key) => {
    const dialog = await this.AlertController.create({
        message: this.TranslateService.instant(prefix + key),
        buttons: [this.TranslateService.instant('core.ok')],
    });
    await dialog.present();
};

const parseRoute = (relativeUrl) => {
    // Both stock delegates supply a site-relative URL. Moodle also stores HTML-escaped separators in contexturl.
    if (typeof relativeUrl !== 'string' || !relativeUrl.startsWith(managePath + '?')) {
        return null;
    }
    const parts = relativeUrl.slice(managePath.length + 1).replace(/&amp;/g, '&').split('&');
    if (parts.length > 2) {
        return null;
    }
    const args = {};
    for (const part of parts) {
        const match = /^(id|aid)=([1-9][0-9]{0,15})$/.exec(part);
        if (!match || part !== match[0]) {
            return null;
        }
        const key = match[1] === 'id' ? 'instanceid' : 'applicationid';
        const id = Number(match[2]);
        if (args[key] || !Number.isSafeInteger(id)) {
            return null;
        }
        args[key] = id;
    }
    return args.instanceid ? args : null;
};

const parsePushRoute = (url, site) => {
    try {
        const root = new URL(site.getURL());
        const target = new URL(url);
        const basePath = root.pathname.replace(/\/+$/, '');
        const path = /^https?:\/\/[^/?#]+(\/[^?#]*)\?/i.exec(url);
        if (target.origin !== root.origin || target.username || target.password || target.hash ||
                target.pathname !== basePath + managePath || path?.[1] !== target.pathname) {
            return null;
        }
        return parseRoute(managePath + '?' + url.slice(path[0].length));
    } catch (error) {
        return null;
    }
};

const open = async(args, siteId) => {
    if (!siteId || !sites.isLoggedIn() || sites.getCurrentSiteId() !== siteId) {
        await alert('appmanagersite');
        return;
    }
    if (!this.CoreNetwork.isOnline()) {
        await alert('appmanageroffline');
        return;
    }
    try {
        const hash = this.Md5.hashAsciiStr(JSON.stringify(args));
        const opened = await this.CoreNavigatorService.navigateToSitePath(`siteplugins/content/enrol_gapply/manager_page/${hash}`, {
            siteId,
            params: {
                title: prefix + (args.applicationid ? 'applicationdetails' : 'manageapplications'),
                args,
                jsData: {gapplyManagerSite: siteId},
                preSets: {getFromCache: false, saveToCache: false, emergencyCache: false, skipQueue: true},
                ptrEnabled: false,
            },
        });
        if (!opened) {
            await alert('anerroroccurred');
        }
    } catch (error) {
        await alert('anerroroccurred');
    }
};

this.CoreContentLinksDelegate.registerHandler({
    name: 'enrol_gapply_manager_link_' + registration,
    priority: 1,
    handles: url => !!parseRoute(url),
    getActions: (siteIds, url) => {
        const args = parseRoute(url);
        const current = sites.getCurrentSite();
        const siteId = current?.getId();
        if (!args || !siteId || !siteIds.includes(siteId) || !registeredBase || siteBase(current) !== registeredBase) {
            return [];
        }
        return [{
            icon: 'fas-clipboard-list',
            message: prefix + (args.applicationid ? 'applicationdetails' : 'manageapplications'),
            sites: [siteId],
            // The 4.3 notification detail invokes the action without an ID. The 5.2 detail supplies sites[0].
            action: selected => open(args, selected === undefined || selected === siteId ? siteId : ''),
        }];
    },
});

const pushArgs = async(notification) => {
    if (notification.moodlecomponent !== 'enrol_gapply' || ![true, 1, '1'].includes(notification.notif) ||
            !notification.site || typeof notification.contexturl !== 'string') {
        return null;
    }
    try {
        const site = await sites.getSite(notification.site);
        return registeredBase && siteBase(site) === registeredBase ? parsePushRoute(notification.contexturl, site) : null;
    } catch (error) {
        return null;
    }
};

// The stock push handler calls handleLink(contexturl) without passing notification.site. With two accounts on the
// same Moodle base both releases prioritize the active account. Preserve the push's recipient identity instead.
this.CorePushNotificationsDelegate.registerClickHandler({
    name: 'enrol_gapply_manager_push_' + registration,
    priority: 1,
    featureName: 'CoreMainMenuDelegate_AddonNotifications',
    handles: async(notification) => !!await pushArgs(notification),
    handleClick: async(notification) => {
        const args = await pushArgs(notification);
        if (!args) {
            return;
        }
        // The delegate still invokes the stock handler's handles(), which performs its normal read marking.
        await open(args, notification.site);
    },
});

({});
