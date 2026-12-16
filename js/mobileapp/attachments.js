// This file is part of Moodle - https://moodle.org/
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Install in-memory native attachment actions for one applicant or manager screen.
 *
 * @param {Object} options Site, screen lifecycle guards and application error keys.
 * @returns {Function} Unsubscribes the screen from attachment lifecycle callbacks.
 */
function setupGapplyAttachments({site, online, getGeneration, offlineKey}) {
    this.attachmentPreview = null;
    this.attachmentSaved = false;
    this.nativeAttachments = !!(this.CorePlatform && this.CorePlatform.isMobile() && this.HTTP &&
        this.HTTP.getFollowRedirect && this.HTTP.setFollowRedirect && this.HTTP.sendRequestSync);
    this.canSaveAttachments = this.nativeAttachments && this.CorePlatform.isIOS() && !!this.CoreFileProvider;

    let attachmentURL = '';
    let attachmentEpoch = 0;
    this.closeAttachmentPreview = () => {
        attachmentEpoch++;
        if (attachmentURL) {
            URL.revokeObjectURL(attachmentURL);
            attachmentURL = '';
        }
        this.attachmentPreview = null;
    };

    const disconnect = this.nativeAttachments && this.CoreNetwork.onDisconnect().subscribe(this.closeAttachmentPreview);

    const attachmentEndpoint = (url, applicationid) => {
        const endpoint = new URL(site.getURL().replace(/\/+$/, '') + '/webservice/pluginfile.php');
        const target = new URL(url);
        const filepath = target.pathname === endpoint.pathname ? target.searchParams.get('file') :
            target.pathname.startsWith(endpoint.pathname + '/') ? target.pathname.slice(endpoint.pathname.length) : '';
        const id = Number(applicationid);
        const pathPattern = new RegExp('^/\\d+/enrol_gapply/applyfile/' + id + '/[^/].*$');
        if (!Number.isSafeInteger(id) || id <= 0 || target.origin !== endpoint.origin || target.username || target.password ||
                target.hash || target.searchParams.has('token') || !filepath || !pathPattern.test(filepath)) {
            throw new Error('Invalid attachment URL');
        }
        return target.href;
    };

    const rasterSignatureMatches = (bytes, mime) => {
        const sign = (...magic) => magic.every((byte, index) => bytes[index] === byte);
        const text = (offset, length) => String.fromCharCode(...bytes.slice(offset, offset + length));
        return (mime === 'image/png' && sign(137, 80, 78, 71, 13, 10, 26, 10)) ||
            (mime === 'image/jpeg' && sign(255, 216, 255)) ||
            (mime === 'image/gif' && ['GIF87a', 'GIF89a'].includes(text(0, 6))) ||
            (mime === 'image/webp' && text(0, 4) === 'RIFF' && text(8, 4) === 'WEBP');
    };

    const requestAttachment = (url, action) => new Promise((resolve, reject) => {
        // Both App tags ship a Cordova fork that merges false with its global redirect default using ||.
        // The wrapper dispatches synchronously; restore the default before awaiting any network result.
        const previous = this.HTTP.getFollowRedirect();
        this.HTTP.setFollowRedirect(false);
        try {
            this.HTTP.sendRequestSync(url, {
                method: 'get', responseType: 'arraybuffer', followRedirect: false, timeout: 20,
                params: {token: site.getToken(), gapplynative: action}, headers: {'cache-control': 'no-store'},
            }, resolve, reject);
        } finally {
            this.HTTP.setFollowRedirect(previous);
        }
    });

    this.retrieveAttachment = async(file, action) => {
        if (this.loadingApplication || this.savingApplication || !this.nativeAttachments || !this.application ||
                !this.application.attachments.includes(file) || !file.fileurl || !['preview', 'save'].includes(action) ||
                (action === 'preview' && !file.previewkind) || (action === 'save' && (!this.canSaveAttachments || !file.cansave))) {
            return;
        }
        if (!online()) {
            this.errorKey = offlineKey;
            return;
        }

        this.errorKey = '';
        this.attachmentSaved = false;
        this.closeAttachmentPreview();
        const epoch = getGeneration();
        const ticket = attachmentEpoch;
        const isCurrent = () => getGeneration() === epoch;
        this.savingApplication = true;
        try {
            const url = attachmentEndpoint(file.fileurl, this.application.applicationid);
            // Do not use the stock file pool or opener, or follow redirects.
            const response = await requestAttachment(url, action);
            if (!isCurrent() || ticket !== attachmentEpoch || !online()) {
                return;
            }
            const disposition = Object.entries(response.headers || {}).find(([name]) => name.toLowerCase() === 'content-disposition');
            // The native plugin returns null instead of an ArrayBuffer for an empty response body.
            const body = response.data === null && file.filesize === 0 ? new ArrayBuffer(0) : response.data;
            if (response.status !== 200 || !disposition || !/^attachment\b/i.test(disposition[1]) ||
                    Object.prototype.toString.call(body) !== '[object ArrayBuffer]' || body.byteLength !== file.filesize) {
                throw new Error('Invalid attachment response');
            }
            const bytes = new Uint8Array(body);
            if (action === 'save') {
                // Stock iOS Moodle exposes its Documents folder in Files. Android's app directory is not a public save destination.
                const folder = 'Application attachments';
                const name = await this.CoreFileProvider.getUniqueNameInFolder(folder, file.filename);
                if (!isCurrent() || ticket !== attachmentEpoch || !online()) {
                    return;
                }
                if (!name || name === '.' || name === '..' || /[/\\]/.test(name)) {
                    throw new Error('Invalid attachment filename');
                }
                await this.CoreFileProvider.writeFile(folder + '/' + name, new Blob([bytes]));
                if (isCurrent()) {
                    this.attachmentSaved = true;
                }
            } else if (file.previewkind === 'image' && rasterSignatureMatches(bytes, file.mimetype)) {
                attachmentURL = URL.createObjectURL(new Blob([bytes], {type: file.mimetype}));
                // Trust only this process's object URL for previously validated raster bytes, never a server URL.
                this.attachmentPreview = {name: file.filename, image: this.DomSanitizer.bypassSecurityTrustUrl(attachmentURL)};
            } else if (file.previewkind === 'text') {
                this.attachmentPreview = {name: file.filename, text: new TextDecoder('utf-8', {fatal: true}).decode(bytes)};
            } else {
                throw new Error('Unsupported attachment preview');
            }
        } catch (error) {
            // Native errors may carry an authenticated URL. Do not display or log them.
            if (isCurrent()) {
                this.errorKey = online() ? 'plugin.enrol_gapply.appattachmenterror' : offlineKey;
            }
        } finally {
            if (isCurrent()) {
                this.savingApplication = false;
            }
        }
    };

    return () => {
        if (disconnect) {
            disconnect.unsubscribe();
        }
    };
}
