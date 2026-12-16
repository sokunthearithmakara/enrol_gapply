// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const read = name => fs.readFileSync(path.join(__dirname, '../js/mobileapp', name), 'utf8');
const evaluate = (name, context) => vm.runInNewContext(
    name === 'application.js' ? `${read('attachments.js')}\n${read(name)}` : read(name), context,
);
const snapshot = data => JSON.parse(JSON.stringify(data));
const waitForRead = () => new Promise(resolve => setImmediate(resolve));

test('native delegate opens the stock site-plugin route but never returns enrolment success', async() => {
    let opened = null;
    let invalidated = null;
    const handler = evaluate('enrol.js', {
        Md5: {hashAsciiStr: data => (assert.equal(data, '{"instanceid":9}'), 'deterministic')},
        CoreNavigatorService: {navigateToSitePath: async(...args) => (opened = args, true)},
        CoreEnrolService: {invalidateCourseEnrolmentMethods: async(courseid) => (invalidated = courseid)},
    });
    assert.equal(await handler.enrol({type: 'self', id: 8}), false);
    assert.equal(opened, null);
    assert.equal(await handler.enrol({type: 'gapply', id: 9}), false);
    assert.equal(opened[0], 'siteplugins/content/enrol_gapply/application_page/deterministic');
    assert.equal(opened[1].params.args.instanceid, 9);
    assert.deepEqual(snapshot(opened[1].params.preSets), {getFromCache: false, saveToCache: false, emergencyCache: false});
    await handler.invalidate({courseid: 3});
    assert.equal(invalidated, 3);
});

function makeScreen({online = true, state = 'available'} = {}) {
    const writes = [];
    const reads = [];
    const removals = [];
    const invalidations = [];
    const uploads = [];
    const entry = {name: 'synthetic.txt', remove: done => (removals.push('synthetic.txt'), done())};
    const data = () => ({
        state, courseid: 3, applicationid: state === 'new' ? 42 : 0,
        showtext: true, showfiles: true, requirefiles: true, maxfiles: 1, maxbytes: 1000, canwithdraw: state === 'new',
    });
    const site = {
        read: async(...args) => (reads.push(snapshot(args)), data()),
        write: async(method, form, presets) => {
            writes.push(snapshot([method, form, presets]));
            state = method === 'enrol_gapply_submit_application' ? 'new' : 'available';
            return {status: true};
        },
    };
    const screen = {
        CONTENT_OTHERDATA: {instanceid: '9'},
        CoreSitesProvider: {getRequiredCurrentSite: () => site, getCurrentSiteId: () => 'synthetic-site'},
        CoreNetwork: {isOnline: () => online},
        FormBuilder: {control: initial => ({value: initial, reset(value) { this.value = value; }})},
        CoreFileUploaderHelperProvider: {selectFile: async(maxbytes, allowOffline) => {
            assert.equal(maxbytes, 1000);
            assert.equal(allowOffline, false);
            return entry;
        }},
        CoreFileUploaderProvider: {uploadOrReuploadFiles: async(files, component, componentId, siteId) => {
            assert.equal(siteId, 'synthetic-site');
            uploads.push(files.length);
            return 77;
        }},
        CoreEnrolService: {invalidateCourseEnrolmentMethods: async(...args) => invalidations.push(args)},
    };
    evaluate('application.js', screen);
    return {screen, writes, reads, removals, uploads, invalidations, setOnline: enabled => (online = enabled)};
}

test('native submit and withdraw use uncached calls, upload the expected draft and refresh pending state', async() => {
    const {screen, writes, reads, removals, uploads, invalidations} = makeScreen();
    await waitForRead();
    assert.equal(screen.application.state, 'available');
    await screen.submitApplication();
    assert.match(screen.errorKey, /appfilemissing$/);
    assert.equal(writes.length, 0);
    await screen.chooseAttachment();
    screen.appText.value = '<p>synthetic</p>';
    await screen.submitApplication();
    assert.deepEqual(uploads, [1]);
    assert.deepEqual(removals, ['synthetic.txt']);
    assert.equal(screen.appText.value, '');
    assert.deepEqual(writes[0].slice(0, 2), ['enrol_gapply_submit_application', {
        instanceid: 9, applytext: '<p>synthetic</p>', draftitemid: 77,
    }]);
    assert.equal(screen.application.state, 'new');
    await screen.withdrawApplication();
    assert.equal(writes.length, 1);
    screen.confirmWithdraw = true;
    screen.withdrawReason = 'synthetic reason';
    await screen.withdrawApplication();
    assert.deepEqual(writes[1].slice(0, 2), ['enrol_gapply_withdraw_application', {
        instanceid: 9, applicationid: 42, reason: 'synthetic reason',
    }]);
    assert.equal(screen.application.state, 'available');
    assert.deepEqual(invalidations, [[3, 'synthetic-site'], [3, 'synthetic-site']]);
    for (const [, , presets] of [...reads, ...writes]) {
        assert.deepEqual(presets, {getFromCache: false, saveToCache: false, emergencyCache: false, skipQueue: true, filter: false});
    }
});

test('no disconnected reads or writes; leaving clears personal memory and temp attachments', async() => {
    const {screen, reads, writes, removals, setOnline} = makeScreen({online: false});
    await waitForRead();
    assert.equal(reads.length, 0);
    assert.match(screen.errorKey, /appoffline$/);
    setOnline(true);
    await screen.reloadApplication();
    await screen.chooseAttachment();
    screen.appText.value = 'synthetic';
    setOnline(false);
    await screen.submitApplication();
    assert.equal(writes.length, 0);
    screen.ionViewWillLeave();
    assert.equal(screen.application, null);
    assert.equal(screen.appText.value, '');
    assert.deepEqual(removals, ['synthetic.txt']);
});

const attachmentBase = 'https://fixture.invalid/moodle';
const attachmentPath = '/14/enrol_gapply/applyfile/42/synthetic.txt';
const attachmentFile = (mimetype, previewkind, size) => ({
    filename: 'synthetic.txt', filesize: size, mimetype, previewkind, cansave: true,
    fileurl: `${attachmentBase}/webservice/pluginfile.php${attachmentPath}`,
});

function makeAttachmentScreen({file, bytes, ios = false, responseStatus = 200}) {
    let online = true;
    let followRedirect = true;
    let disconnect;
    let removed = false;
    const calls = [];
    const saves = [];
    const previews = [];
    const closed = [];
    const site = {
        getURL: () => attachmentBase,
        getToken: () => 'fixture-only',
        read: async() => ({state: 'new', courseid: 3, applicationid: 42, attachments: [file]}),
    };
    const screen = {
        URL: class extends URL {
            static createObjectURL(blob) { previews.push(blob); return 'blob:fixture'; }
            static revokeObjectURL(url) { closed.push(url); }
        },
        Blob, TextDecoder,
        CONTENT_OTHERDATA: {instanceid: '9'},
        CoreSitesProvider: {getRequiredCurrentSite: () => site, getCurrentSiteId: () => 'fixture-site'},
        CorePlatform: {isMobile: () => true, isIOS: () => ios},
        CoreNetwork: {
            isOnline: () => online,
            onDisconnect: () => ({subscribe: callback => (disconnect = callback, {unsubscribe: () => { removed = true; }})}),
        },
        FormBuilder: {control: initial => ({value: initial, reset(value) { this.value = value; }})},
        DomSanitizer: {bypassSecurityTrustUrl: url => url},
        HTTP: {
            getFollowRedirect: () => followRedirect,
            setFollowRedirect: enabled => { followRedirect = enabled; },
            sendRequestSync: (url, options, done) => {
                // Stock Cordova merge uses ||, so false in the request alone is not enough.
                assert.equal(options.followRedirect || followRedirect, false);
                calls.push([url, snapshot(options)]);
                queueMicrotask(() => done({
                    status: responseStatus, headers: {'Content-Disposition': 'attachment; filename="synthetic.txt"'}, data: bytes.buffer,
                }));
            },
        },
        CoreFileProvider: {
            getUniqueNameInFolder: async(folder, name) => (assert.equal(folder, 'Application attachments'), name),
            writeFile: async(file, data) => saves.push([file, data.size]),
        },
    };
    evaluate('application.js', screen);
    return {screen, calls, saves, previews, closed, goesOffline: () => { online = false; disconnect(); },
        removed: () => removed, redirectDefault: () => followRedirect};
}

test('only an explicit preview retrieves token-authenticated bytes; text remains plain and disconnect clears it', async() => {
    const bytes = new TextEncoder().encode('<b>literal text</b>');
    const file = attachmentFile('text/plain', 'text', bytes.length);
    file.fileurl = `${attachmentBase}/webservice/pluginfile.php?file=${encodeURIComponent(attachmentPath)}`;
    const {screen, calls, goesOffline, removed, redirectDefault} = makeAttachmentScreen({file, bytes});
    await waitForRead();
    assert.equal(calls.length, 0);
    const retrieval = screen.retrieveAttachment(file, 'preview');
    assert.equal(redirectDefault(), true);
    await retrieval;
    assert.equal(screen.attachmentPreview.text, '<b>literal text</b>');
    assert.deepEqual(calls, [[file.fileurl, {
        method: 'get', responseType: 'arraybuffer', followRedirect: false, timeout: 20,
        params: {token: 'fixture-only', gapplynative: 'preview'}, headers: {'cache-control': 'no-store'},
    }]]);
    assert.ok(!file.fileurl.includes('token'));
    goesOffline();
    assert.equal(screen.attachmentPreview, null);
    await screen.retrieveAttachment(file, 'preview');
    assert.equal(calls.length, 1);
    screen.ngOnDestroy();
    assert.ok(removed());
});

test('raster preview uses only validated local bytes, releases object URLs, rejects wrong site and redirects', async() => {
    const bytes = new Uint8Array([137, 80, 78, 71, 13, 10, 26, 10]);
    const file = attachmentFile('image/png', 'image', bytes.length);
    const {screen, calls, previews, closed} = makeAttachmentScreen({file, bytes});
    await waitForRead();
    await screen.retrieveAttachment(file, 'preview');
    assert.equal(screen.attachmentPreview.image, 'blob:fixture');
    assert.equal(previews[0].type, 'image/png');
    screen.closeAttachmentPreview();
    assert.deepEqual(closed, ['blob:fixture']);
    file.fileurl = file.fileurl.replace('fixture.invalid', 'foreign.invalid');
    await screen.retrieveAttachment(file, 'preview');
    assert.equal(calls.length, 1);
    assert.equal(screen.attachmentPreview, null);
    const rejected = makeAttachmentScreen({file: attachmentFile('image/png', 'image', bytes.length), bytes, responseStatus: 302});
    await waitForRead();
    await rejected.screen.retrieveAttachment(rejected.screen.application.attachments[0], 'preview');
    assert.equal(rejected.previews.length, 0);
    assert.match(rejected.screen.errorKey, /appattachmenterror$/);
});

test('explicit iOS saving writes a copy without an opener; Android does not offer a faux save', async() => {
    const bytes = new TextEncoder().encode('%PDF-fixture');
    const file = attachmentFile('application/pdf', '', bytes.length);
    file.filename = 'synthetic.pdf';
    const apple = makeAttachmentScreen({file, bytes, ios: true});
    const android = makeAttachmentScreen({file, bytes});
    await waitForRead();
    await apple.screen.retrieveAttachment(file, 'preview');
    assert.equal(apple.calls.length, 0);
    await apple.screen.retrieveAttachment(file, 'save');
    assert.deepEqual(apple.saves, [['Application attachments/synthetic.pdf', bytes.length]]);
    assert.ok(apple.screen.attachmentSaved);
    await android.screen.retrieveAttachment(file, 'save');
    assert.equal(android.calls.length, 0);
});
