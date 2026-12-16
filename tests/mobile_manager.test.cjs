// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = name => fs.readFileSync(path.join(__dirname, '../js/mobileapp', name + '.js'), 'utf8');
const snapshot = data => JSON.parse(JSON.stringify(data));
const turn = () => new Promise(resolve => setImmediate(resolve));
const prefix = 'plugin.enrol_gapply.';
const fixtureOrigin = 'https://fixture.invalid';
const fixtureRoot = fixtureOrigin + '/moodle';
const relative = '/enrol/gapply/manage.php';
const courseid = 410;
const instanceid = 71;
const applicationid = 8020;
const siteId = 'manager-fixture';
const presets = {getFromCache: false, saveToCache: false, emergencyCache: false, skipQueue: true, filter: false};

function makeLinks() {
    const calls = [];
    const alerts = [];
    const site = {getId: () => siteId, getURL: () => fixtureRoot};
    let active = siteId;
    let activeRoot = fixtureRoot;
    let online = true;
    let link;
    let push;
    const context = {
        URL,
        CoreSitesProvider: {
            getCurrentSite: () => active ? {getId: () => active, getURL: () => activeRoot} : undefined,
            getCurrentSiteId: () => active,
            isLoggedIn: () => !!active,
            getSite: async() => site,
        },
        CoreNetwork: {isOnline: () => online},
        Md5: {hashAsciiStr: () => 'fixturehash'},
        CoreNavigatorService: {navigateToSitePath: async(...args) => (calls.push(snapshot(args)), true)},
        CoreContentLinksDelegate: {registerHandler: arg => { link = arg; }},
        CorePushNotificationsDelegate: {registerClickHandler: arg => { push = arg; }},
        TranslateService: {instant: key => key},
        AlertController: {create: async({message}) => ({present: async() => { alerts.push(message); }})},
    };
    vm.runInNewContext(source('manager_init'), context);
    return {link, push, calls, alerts, setSite: (id, root = fixtureRoot) => { active = id; activeRoot = root; },
        setOnline: value => { online = value; }};
}

test('stock notification action signatures open native detail, and id-only opens instance list', async() => {
    const {link, calls} = makeLinks();
    const bodyHref = `${relative}?id=${instanceid}&aid=${applicationid}`;
    const storedContext = bodyHref.replace('&', '&amp;');
    assert.ok(link.handles(bodyHref));
    assert.ok(link.handles(storedContext));
    const older = link.getActions([siteId], storedContext)[0];
    await older.action(); // v4.3.0 notification detail passes no siteId.
    const newer = link.getActions([siteId], bodyHref)[0];
    await newer.action(newer.sites[0]); // v5.2.1 passes sites[0].
    await link.getActions([siteId], `${relative}?id=${instanceid}`)[0].action(siteId);
    assert.equal(calls.length, 3);
    for (const [route, opts] of calls) {
        assert.equal(route, 'siteplugins/content/enrol_gapply/manager_page/fixturehash');
        assert.equal(opts.siteId, siteId);
        assert.equal(opts.params.jsData.gapplyManagerSite, siteId);
        assert.deepEqual(opts.params.preSets, {
            getFromCache: false, saveToCache: false, emergencyCache: false, skipQueue: true,
        });
    }
    assert.deepEqual(calls.map(call => call[1].params.args), [
        {instanceid, applicationid}, {instanceid, applicationid}, {instanceid},
    ]);
});

test('link matcher rejects foreign/base aliases, encoded routes and extra/invalid IDs, and never opens against a switched account', async() => {
    const {link, calls, alerts, setSite, setOnline} = makeLinks();
    for (const url of [
        `https://foreign.invalid${relative}?id=71`, `/${fixtureOrigin}${relative}?id=71`, `/other${relative}?id=71`,
        `${relative}x?id=71`, `${relative}?id=71#anchor`, `${relative}?id=71&aid=`, `${relative}?id=71&aid=1&aid=2`,
        `${relative}?id=071`, `${relative}?id=71&id=72`, `${relative}?id=9007199254740992`, `${relative}?id=-1`,
        `${relative}?id=71&tab=new`, `${relative}?id=71&amp;amp;aid=1`, `${relative}?id=71%26aid%3D8020`,
        encodeURIComponent(fixtureRoot + relative + '?id=71'), `${relative}?id=71&aid=2\n`, `${relative}?aid=2`,
    ]) {
        assert.equal(link.handles(url), false, url);
    }
    const valid = `${relative}?id=71&aid=8020`;
    assert.equal(link.getActions(['different-account'], valid).length, 0);
    const action = link.getActions([siteId], valid)[0];
    await action.action('different-account');
    setSite('different-account');
    await action.action();
    setSite('another-site', `${fixtureOrigin}/other`);
    assert.equal(link.getActions(['another-site'], valid).length, 0, 'Registration does not bleed to an unregistered base');
    setSite(siteId);
    setOnline(false);
    assert.equal(link.getActions([siteId], valid).length, 1, 'Do not cause stock browser fallback when offline');
    await action.action(siteId);
    assert.deepEqual(alerts, [prefix + 'appmanagersite', prefix + 'appmanagersite', prefix + 'appmanageroffline']);
    assert.equal(calls.length, 0);
});

test('push validates absolute origin/base and recipient site even when two accounts share the URL', async() => {
    const {push, calls, alerts, setSite} = makeLinks();
    const notification = {
        notif: '1', moodlecomponent: 'enrol_gapply', site: siteId,
        contexturl: `${fixtureRoot}${relative}?id=${instanceid}&amp;aid=${applicationid}`,
    };
    assert.equal(await push.handles(notification), true);
    for (const contexturl of [
        `http://fixture.invalid/moodle${relative}?id=71`, `https://foreign.invalid/moodle${relative}?id=71`,
        `${fixtureOrigin}/moodle-proxy${relative}?id=71`, `${fixtureRoot}/other/..${relative}?id=71`,
        `https://fixture.invalid@foreign.invalid/moodle${relative}?id=71`, `${fixtureRoot}${relative}?id=71&aid=0`,
        `${fixtureRoot}${relative}?id=71\n`,
    ]) {
        assert.equal(await push.handles({...notification, contexturl}), false, contexturl);
    }
    assert.equal(await push.handles({...notification, moodlecomponent: 'mod_forum'}), false);
    setSite('other-account');
    await push.handleClick(notification);
    assert.deepEqual(alerts, [prefix + 'appmanagersite']);
    assert.equal(calls.length, 0);
    setSite(siteId);
    await push.handleClick(notification);
    assert.deepEqual(calls[0][1].params.args, {instanceid, applicationid});
});

function makeScreen({detail = true, read, write, native} = {}) {
    const reads = [];
    const writes = [];
    const opens = [];
    const invalidated = [];
    const disconnects = new Set();
    let logout;
    let online = true;
    let active = siteId;
    let approved = false;
    const item = {courseid, instanceid, applicationid, status: 'new'};
    const getDetail = () => ({...item, status: approved ? 'approved' : 'new', canapprove: !approved,
        roleid: 5, rolename: 'Default role', roles: [{id: 23, name: 'Alternative role'}],
        timestart: 0, timeend: 2000000000, groups: [{id: 12, name: 'Group'}], attachments: [],
        fullname: 'Synthetic Applicant', applytext: '<b>literal</b>'});
    const getList = () => ({courseid, items: [item], total: 40, hasmore: true});
    const site = {
        getId: () => siteId,
        getURL: () => fixtureRoot,
        getToken: () => 'fixture-only',
        read: async(...args) => {
            reads.push(snapshot(args));
            const result = args[0].endsWith('_list') ? getList() : getDetail();
            return read ? read(result, ...args) : result;
        },
        write: async(...args) => {
            writes.push(snapshot(args));
            if (write) {
                return write(...args);
            }
            approved = true;
            return {approved: true};
        },
    };
    const screen = {
        URL, Blob, TextDecoder,
        CONTENT_OTHERDATA: detail ? {courseid: 0, instanceid, applicationid} : {courseid, instanceid: 0, applicationid: 0},
        CoreSitesProvider: {getCurrentSite: () => site, getCurrentSiteId: () => active, isLoggedIn: () => !!active},
        CoreNetwork: {
            isOnline: () => online,
            onDisconnect: () => ({subscribe: callback => {
                disconnects.add(callback);
                return {unsubscribe: () => disconnects.delete(callback)};
            }}),
        },
        CoreEventsProvider: {LOGOUT: 'logout', on: (event, callback, id) => {
            assert.deepEqual([event, id], ['logout', siteId]);
            logout = callback;
            return {off: () => { logout = null; }};
        }},
        CoreEnrolService: {invalidateCourseEnrolmentMethods: (...args) => invalidated.push(['methods', ...args])},
        CoreCoursesProvider: {invalidateCourse: (...args) => invalidated.push(['course', ...args])},
        CoreUserProvider: {invalidateParticipantsList: (...args) => invalidated.push(['participants', ...args])},
        AddonNotificationsProvider: {invalidateNotificationsList: (...args) => invalidated.push(['notifications', ...args])},
        openContent: (...args) => opens.push(snapshot(args)),
        ...native,
    };
    vm.runInNewContext(`${source('attachments')}\n${source('manager')}`, screen);
    return {screen, reads, writes, opens, invalidated, setSite: id => { active = id; }, disconnect: () => {
        online = false;
        disconnects.forEach(callback => callback());
    }, reconnect: () => { online = true; }, logout: () => logout(), disconnects};
}

test('manager list scopes and bounds every uncached page; leaving drops list and returning refetches', async() => {
    const {screen, reads, opens} = makeScreen({detail: false});
    await turn();
    const args = {courseid, instanceid: 0, offset: 0, limit: 20};
    assert.deepEqual(reads[0], ['enrol_gapply_manager_list', args, presets]);
    const item = screen.managerList.items[0];
    screen.openManagerApplication({...item});
    screen.openManagerApplication(item);
    assert.equal(opens.length, 1);
    assert.deepEqual(opens[0].slice(0, 5), [
        prefix + 'applicationdetails', {instanceid, applicationid}, 'enrol_gapply', 'manager_page', {gapplyManagerSite: siteId},
    ]);
    await screen.loadManagerPage(20);
    assert.deepEqual(reads[1][1], {...args, offset: 20});
    screen.ionViewWillLeave();
    assert.equal(screen.managerList, null);
    screen.ionViewWillEnter();
    await turn();
    assert.deepEqual(reads[2][1], {...args, offset: 20});
});

test('authorization denial remains native and never exposes server error details or enables a write', async() => {
    const {screen, writes, opens} = makeScreen({read: async() => { throw {errorcode: 'appmanagerdenied', message: 'private'}; }});
    await turn();
    assert.equal(screen.application, null);
    assert.equal(screen.errorKey, prefix + 'appmanagerdenied');
    screen.beginManagerApproval();
    await screen.approveManagerApplication();
    assert.equal(writes.length, 0);
    assert.equal(opens.length, 0);
});

test('manager discards detail for a mismatched instance or application before displaying or approving it', async() => {
    for (const mismatch of [{instanceid: 812}, {applicationid: 811}]) {
        const {screen, writes} = makeScreen({read: async result => ({...result, ...mismatch})});
        await turn();
        assert.equal(screen.application, null);
        assert.equal(screen.errorKey, prefix + 'appmanagerinvalid');
        screen.beginManagerApproval();
        await screen.approveManagerApplication();
        assert.equal(writes.length, 0);
    }
});

test('two clicks issue exactly one bound approval after a fresh network read, then invalidate and reread', async() => {
    const {screen, reads, writes, invalidated} = makeScreen();
    await turn();
    assert.equal(screen.application.fullname, 'Synthetic Applicant');
    await screen.approveManagerApplication();
    assert.equal(writes.length, 0);
    screen.approvalGroups = [12];
    screen.approvalMessage = 'Synthetic plain outcome';
    screen.beginManagerApproval();
    await Promise.all([screen.approveManagerApplication(), screen.approveManagerApplication()]);
    assert.deepEqual(writes, [[
        'enrol_gapply_manager_approve', {instanceid, applicationid, roleid: 0, timestart: -1, timeend: -1,
            groups: [12], message: 'Synthetic plain outcome'}, presets,
    ]]);
    for (const read of reads) {
        assert.deepEqual(read, ['enrol_gapply_manager_get_application', {instanceid, applicationid}, presets]);
    }
    assert.equal(reads.length, 3);
    assert.deepEqual(invalidated, [
        ['methods', courseid, siteId], ['course', courseid, siteId], ['participants', courseid, siteId], ['notifications', siteId],
    ]);
    assert.equal(screen.application.status, 'approved');
    assert.ok(screen.approvalSucceeded);
    assert.equal(screen.approvalMessage, '');
});

test('a concurrent outcome or changed defaults cannot be approved from a stale confirmation', async() => {
    for (const [change, error] of [
        [{status: 'approved', canapprove: false}, 'appmanagerprocessed'], [{roleid: 8}, 'appmanagerchanged'],
    ]) {
        let count = 0;
        const {screen, writes} = makeScreen({read: async(result, method, args, settings) => {
            assert.deepEqual(snapshot(settings), presets);
            return count++ ? {...result, ...change} : result;
        }});
        await turn();
        screen.beginManagerApproval();
        await screen.approveManagerApplication();
        assert.equal(writes.length, 0);
        assert.equal(screen.confirmApprove, false);
        assert.equal(screen.errorKey, prefix + error);
    }
});

test('when default role is unavailable, an offered assignable role is required', async() => {
    const {screen, writes} = makeScreen({read: async result => ({...result, rolename: ''})});
    await turn();
    screen.beginManagerApproval();
    assert.equal(screen.confirmApprove, false);
    screen.approvalRoleId = 9999;
    screen.beginManagerApproval();
    assert.equal(screen.confirmApprove, false);
    screen.approvalRoleId = 23;
    screen.beginManagerApproval();
    await screen.approveManagerApplication();
    assert.equal(writes.length, 1);
    assert.equal(writes[0][1].roleid, 23);
});

test('offline or switched account after confirmation prevents a write and clears private state', async() => {
    const manager = makeScreen();
    await turn();
    manager.screen.beginManagerApproval();
    manager.screen.approvalMessage = 'Private';
    manager.disconnect();
    await manager.screen.approveManagerApplication();
    assert.equal(manager.writes.length, 0);
    assert.equal(manager.reads.length, 1);
    assert.equal(manager.screen.application, null);
    assert.equal(manager.screen.approvalMessage, '');
    assert.equal(manager.screen.errorKey, prefix + 'appmanageroffline');
    manager.reconnect();
    await manager.screen.loadManagerPage();
    manager.screen.beginManagerApproval();
    manager.setSite('different-account');
    await manager.screen.approveManagerApplication();
    assert.equal(manager.writes.length, 0);
    assert.equal(manager.screen.application, null);
    assert.equal(manager.screen.errorKey, prefix + 'appmanagersite');
    manager.screen.ngOnDestroy();
    assert.equal(manager.disconnects.size, 0);
});

test('a failed approval response clears the snapshot and cannot repeat without refresh', async() => {
    const {screen, writes, reads, invalidated} = makeScreen({write: async() => { throw {errorcode: 'appmanagerprocessed'}; }});
    await turn();
    screen.beginManagerApproval();
    await screen.approveManagerApplication();
    assert.equal(screen.errorKey, prefix + 'appmanagerprocessed');
    assert.equal(screen.application, null);
    assert.equal(screen.confirmApprove, false);
    assert.equal(invalidated.length, 0);
    await screen.approveManagerApplication();
    assert.equal(writes.length, 1);
    assert.equal(reads.length, 2);
    await screen.loadManagerPage();
    assert.equal(reads.length, 3);
});

test('late response after logout/site switch cannot reveal a manager application', async() => {
    let respond;
    const manager = makeScreen({read: result => new Promise(resolve => { respond = () => resolve(result); })});
    assert.equal(manager.screen.loadingApplication, true);
    manager.setSite('other');
    manager.logout();
    respond();
    await turn();
    assert.equal(manager.screen.application, null);
    assert.equal(manager.screen.errorKey, prefix + 'appmanagersite');
});

test('manager attachment is click-only, token-authenticated, rejects wrong item and redirect, and disconnect clears preview', async() => {
    const bytes = new TextEncoder().encode('<p>literal manager text</p>');
    const file = {filename: 'synthetic.txt', filesize: bytes.length, mimetype: 'text/plain', previewkind: 'text', cansave: true,
        fileurl: `${fixtureRoot}/webservice/pluginfile.php/100/enrol_gapply/applyfile/${applicationid}/synthetic.txt`};
    const calls = [];
    let defaultRedirect = true;
    let status = 200;
    const manager = makeScreen({read: async result => ({...result, attachments: [file]}), native: {
        CorePlatform: {isMobile: () => true, isIOS: () => false},
        HTTP: {
            getFollowRedirect: () => defaultRedirect,
            setFollowRedirect: value => { defaultRedirect = value; },
            sendRequestSync: (url, opts, done) => {
                assert.equal(opts.followRedirect || defaultRedirect, false);
                assert.equal(opts.params.token, 'fixture-only');
                assert.equal(opts.headers['cache-control'], 'no-store');
                calls.push(url);
                done({status, headers: {'Content-Disposition': 'attachment'}, data: bytes.buffer});
            },
        },
    }});
    await turn();
    assert.equal(calls.length, 0);
    await manager.screen.retrieveAttachment({...file}, 'preview');
    assert.equal(calls.length, 0);
    const url = file.fileurl;
    file.fileurl = url.replace(`/${applicationid}/`, '/123/');
    await manager.screen.retrieveAttachment(file, 'preview');
    assert.equal(calls.length, 0);
    file.fileurl = url;
    status = 302;
    await manager.screen.retrieveAttachment(file, 'preview');
    assert.equal(manager.screen.attachmentPreview, null);
    assert.match(manager.screen.errorKey, /appattachmenterror$/);
    status = 200;
    await manager.screen.retrieveAttachment(file, 'preview');
    assert.equal(defaultRedirect, true);
    assert.equal(manager.screen.attachmentPreview.text, '<p>literal manager text</p>');
    manager.disconnect();
    assert.equal(manager.screen.attachmentPreview, null);
    assert.equal(manager.screen.application, null);
});

test('manager iOS save is explicit and writes the shared Documents path without calling an opener', async() => {
    const bytes = new TextEncoder().encode('%PDF-fixture');
    const file = {filename: 'synthetic.pdf', filesize: bytes.length, mimetype: 'application/pdf', previewkind: '', cansave: true,
        fileurl: `${fixtureRoot}/webservice/pluginfile.php/100/enrol_gapply/applyfile/${applicationid}/synthetic.pdf`};
    const saves = [];
    const requests = [];
    let defaultRedirect = true;
    const manager = makeScreen({read: async result => ({...result, attachments: [file]}), native: {
        CorePlatform: {isMobile: () => true, isIOS: () => true},
        CoreFileProvider: {
            getUniqueNameInFolder: async(folder, name) => (assert.equal(folder, 'Application attachments'), name),
            writeFile: async(filePath, data) => saves.push([filePath, data.size]),
        },
        HTTP: {
            getFollowRedirect: () => defaultRedirect,
            setFollowRedirect: value => { defaultRedirect = value; },
            sendRequestSync: (url, opts, done) => {
                assert.equal(opts.followRedirect || defaultRedirect, false);
                requests.push([url, opts.params.gapplynative]);
                done({status: 200, headers: {'Content-Disposition': 'attachment'}, data: bytes.buffer});
            },
        },
    }});
    await turn();
    await manager.screen.retrieveAttachment(file, 'preview');
    assert.deepEqual(requests, []);
    assert.deepEqual(saves, []);
    await manager.screen.retrieveAttachment(file, 'save');
    assert.deepEqual(requests, [[file.fileurl, 'save']]);
    assert.deepEqual(saves, [['Application attachments/synthetic.pdf', bytes.length]]);
    assert.ok(manager.screen.attachmentSaved);
});
