import './repository-editor';

const MAX_MARKDOWN_DEPTH = 4;

function escapeMarkdownHtml(text) {
    return text
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function isSafeMarkdownUrl(escapedUrl) {
    if (!/^https?:\/\/[^\/\s<>"'`][^\s<>"'`]*$/i.test(escapedUrl)) {
        return false;
    }
    return !/(?:&quot;|&#0?39;|&lt;|&gt;)/i.test(escapedUrl);
}

function formatMarkdownEmphasis(text) {
    return text
        .replace(/\*\*(?=\S)(.+?)(?<=\S)\*\*/gu, '<strong>$1</strong>')
        .replace(/(?<![A-Za-z0-9_])__(?=\S)(.+?)(?<=\S)__(?![A-Za-z0-9_])/gu, '<strong>$1</strong>')
        .replace(/(?<!\*)\*(?=\S)(?!\*)(.+?)(?<=\S)(?<!\*)\*(?!\*)/gu, '<em>$1</em>')
        .replace(/(?<![A-Za-z0-9_])_(?=\S)(?!_)(.+?)(?<=\S)(?<!_)_(?![A-Za-z0-9_])/gu, '<em>$1</em>');
}

function renderMarkdownInline(text) {
    const codePlaceholders = [];
    const protectedText = text.replace(
        /(?<!`)(``)(?!`)(.+?)(?<!`)\1(?!`)|(?<!`)(`)(?!`)([^`\n]+?)(?<!`)\3(?!`)/g,
        (_, _g1, dblCode, _g3, sglCode) => {
            const rawCode = dblCode !== undefined ? dblCode : (sglCode ?? '');
            const idx = codePlaceholders.length;
            codePlaceholders.push(`<code>${escapeMarkdownHtml(rawCode)}</code>`);
            return `\x02CODE${idx}\x03`;
        },
    );

    let escaped = escapeMarkdownHtml(protectedText);
    const linkPlaceholders = [];
    escaped = escaped.replace(
        /\[([^\[\]\n]+)\]\(([^()\s\n]+)\)/g,
        (fullMatch, label, url) => {
            if (!isSafeMarkdownUrl(url)) {
                return fullMatch;
            }
            const idx = linkPlaceholders.length;
            linkPlaceholders.push(`<a href="${url}" target="_blank" rel="noopener noreferrer">${formatMarkdownEmphasis(label)}</a>`);
            return `\x02LINK${idx}\x03`;
        },
    );

    let formatted = formatMarkdownEmphasis(escaped);
    if (linkPlaceholders.length > 0) {
        formatted = formatted.replace(/\x02LINK(\d+)\x03/g, (_, idx) => linkPlaceholders[Number(idx)] ?? '');
    }
    if (codePlaceholders.length > 0) {
        formatted = formatted.replace(/\x02CODE(\d+)\x03/g, (_, idx) => codePlaceholders[Number(idx)] ?? '');
    }
    return formatted;
}

function renderMarkdownBlocks(lines, depth) {
    const blocks = [];
    let paragraph = [];

    const flushParagraph = () => {
        if (paragraph.length === 0) {
            return;
        }
        blocks.push(`<p>${paragraph.map((line) => renderMarkdownInline(line)).join('<br>')}</p>`);
        paragraph = [];
    };

    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];

        if (/^[ \t]{0,3}```[^`\n]*$/.test(line)) {
            flushParagraph();
            const codeLines = [];
            for (i++; i < lines.length; i++) {
                if (/^[ \t]{0,3}```[ \t]*$/.test(lines[i])) {
                    break;
                }
                codeLines.push(lines[i]);
            }
            blocks.push(`<pre><code>${escapeMarkdownHtml(codeLines.join('\n'))}</code></pre>`);
            continue;
        }

        if (line.trim() === '') {
            flushParagraph();
            continue;
        }

        const headingMatch = line.match(/^[ \t]{0,3}#{1,6}[ \t]+(.+?)[ \t]*$/);
        if (headingMatch) {
            flushParagraph();
            const headingText = headingMatch[1].replace(/[ \t]+#+$/, '');
            blocks.push(`<h4 class="agent-md-h">${renderMarkdownInline(headingText)}</h4>`);
            continue;
        }

        if (/^[ \t]{0,3}> ?(.*)$/.test(line)) {
            flushParagraph();
            const quoteLines = [];
            while (i < lines.length) {
                const quoteMatch = lines[i].match(/^[ \t]{0,3}> ?(.*)$/);
                if (!quoteMatch) {
                    break;
                }
                quoteLines.push(quoteMatch[1]);
                i++;
            }
            i--;
            const inner = depth < MAX_MARKDOWN_DEPTH
                ? renderMarkdownBlocks(quoteLines, depth + 1)
                : `<p>${quoteLines.map((qLine) => renderMarkdownInline(qLine)).join('<br>')}</p>`;
            if (inner !== '') {
                blocks.push(`<blockquote>${inner}</blockquote>`);
            }
            continue;
        }

        if (/^[ \t]*[-*][ \t]+(\S.*)$/.test(line)) {
            flushParagraph();
            const items = [];
            while (i < lines.length) {
                const itemMatch = lines[i].match(/^[ \t]*[-*][ \t]+(\S.*)$/);
                if (!itemMatch) {
                    break;
                }
                items.push(`<li>${renderMarkdownInline(itemMatch[1])}</li>`);
                i++;
            }
            i--;
            blocks.push(`<ul>${items.join('')}</ul>`);
            continue;
        }

        if (/^[ \t]*\d+\.[ \t]+(\S.*)$/.test(line)) {
            flushParagraph();
            const items = [];
            while (i < lines.length) {
                const itemMatch = lines[i].match(/^[ \t]*\d+\.[ \t]+(\S.*)$/);
                if (!itemMatch) {
                    break;
                }
                items.push(`<li>${renderMarkdownInline(itemMatch[1])}</li>`);
                i++;
            }
            i--;
            blocks.push(`<ol>${items.join('')}</ol>`);
            continue;
        }

        paragraph.push(line);
    }

    flushParagraph();
    return blocks.join('\n');
}

export function renderSafeMarkdown(markdown) {
    if (typeof markdown !== 'string' || markdown.trim() === '') {
        return '';
    }
    const normalized = markdown
        .replace(/\r\n?/g, '\n')
        .replace(/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/g, '');
    if (normalized.trim() === '') {
        return '';
    }
    return renderMarkdownBlocks(normalized.split('\n'), 0);
}

window.addEventListener('pageshow', (event) => {
    if (event.persisted) window.location.reload();
});

document.addEventListener('alpine:init', () => {
    Alpine.data('traceWorkspace', () => ({
        stateObserver: null,

        init() {
            this.stateObserver = new MutationObserver((entries) => {
                if (matchMedia('(prefers-reduced-motion: reduce)').matches) return;
                for (const { target, oldValue } of entries) {
                    if (target.dataset.runState === oldValue) continue;
                    target.animate([{ opacity: .55 }, { opacity: 1 }],
                        { duration: 180, easing: 'cubic-bezier(.16, 1, .3, 1)' });
                }
            });
            this.stateObserver.observe(this.$root, { subtree: true, attributes: true,
                attributeFilter: ['data-run-state'], attributeOldValue: true });
        },

        destroy() {
            this.stateObserver?.disconnect();
        },

        useRunUrl(url) {
            if (url) history.replaceState(history.state, '', url);
        },
    }));

    Alpine.data('traceElapsedTimer', (startedAt) => ({
        formatted: '00:00',
        timerId: null,

        init() {
            this.update();
            this.timerId = setInterval(() => this.update(), 1000);
        },

        destroy() {
            if (this.timerId !== null) {
                clearInterval(this.timerId);
                this.timerId = null;
            }
        },

        update() {
            const parsed = startedAt ? Date.parse(startedAt) : NaN;
            const origin = Number.isFinite(parsed) ? parsed : Date.now();
            const total = Math.max(0, Math.floor((Date.now() - origin) / 1000));
            const hours = Math.floor(total / 3600);
            const minutes = Math.floor((total % 3600) / 60);
            const seconds = total % 60;
            const pad = (value) => String(value).padStart(2, '0');
            this.formatted = hours > 0
                ? `${hours}:${pad(minutes)}:${pad(seconds)}`
                : `${pad(minutes)}:${pad(seconds)}`;
        },
    }));

    Alpine.data('traceAgentStream', ({ endpoint, initialProgress, active, labels }) => ({
        progress: initialProgress || {},
        active: Boolean(active),
        labels: labels || {},
        nowMs: Date.now(),
        manualToggles: {},
        pinnedToBottom: true,
        pollTimer: null,
        tickTimer: null,
        inFlight: false,
        visibilityHandler: null,

        init() {
            if (this.active && endpoint) {
                this.tickTimer = setInterval(() => {
                    this.nowMs = Date.now();
                }, 1000);
                this.visibilityHandler = () => {
                    if (!document.hidden && this.active) {
                        this.poll();
                    }
                };
                document.addEventListener('visibilitychange', this.visibilityHandler);
                this.scheduleNextPoll(900);
            }
            this.$nextTick(() => this.scrollToLatest());
        },

        destroy() {
            if (this.pollTimer !== null) {
                clearTimeout(this.pollTimer);
                this.pollTimer = null;
            }
            if (this.tickTimer !== null) {
                clearInterval(this.tickTimer);
                this.tickTimer = null;
            }
            if (this.visibilityHandler) {
                document.removeEventListener('visibilitychange', this.visibilityHandler);
                this.visibilityHandler = null;
            }
        },

        scheduleNextPoll(delay = 1200) {
            if (this.pollTimer !== null) {
                clearTimeout(this.pollTimer);
            }
            if (!this.active || !endpoint) {
                return;
            }
            this.pollTimer = setTimeout(() => this.poll(), delay);
        },

        async poll() {
            if (!this.active || !endpoint || this.inFlight) {
                return;
            }
            if (document.hidden) {
                this.scheduleNextPoll(1500);
                return;
            }
            this.inFlight = true;
            try {
                const response = await fetch(endpoint, {
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                    credentials: 'same-origin',
                    cache: 'no-store',
                });
                if (response.ok) {
                    const data = await response.json();
                    if (data?.progress && typeof data.progress === 'object') {
                        this.progress = data.progress;
                        this.nowMs = Date.now();
                        this.$nextTick(() => this.scrollToLatest());
                    }
                    if (data?.finished) {
                        this.active = false;
                        this.$wire?.refreshRunStatus();
                        return;
                    }
                }
            } catch {
                // Retry on next cadence without disrupting the UI.
            } finally {
                this.inFlight = false;
                if (this.active) {
                    this.scheduleNextPoll(1200);
                }
            }
        },

        feed() {
            return Array.isArray(this.progress?.feed) ? this.progress.feed : [];
        },

        activeModel() {
            const items = this.feed();
            for (let i = items.length - 1; i >= 0; i--) {
                if (items[i]?.status === 'running' && items[i]?.model) {
                    return items[i].model;
                }
            }
            for (let i = items.length - 1; i >= 0; i--) {
                if (items[i]?.model) {
                    return items[i].model;
                }
            }
            return null;
        },

        isExpanded(item) {
            if (!item || item.kind !== 'thinking') {
                return false;
            }
            if (Object.hasOwn(this.manualToggles, item.id)) {
                return Boolean(this.manualToggles[item.id]);
            }
            return Boolean(item.thought || item.response);
        },

        renderMarkdown(text) {
            return renderSafeMarkdown(text);
        },

        toggleThought(item) {
            if (!item || item.kind !== 'thinking') {
                return;
            }
            this.manualToggles = {
                ...this.manualToggles,
                [item.id]: !this.isExpanded(item),
            };
        },

        detailClass(item) {
            if (!item?.detail) {
                return 'agent-item-detail';
            }
            if (item.status === 'error') {
                return 'agent-item-detail agent-item-detail-error';
            }
            if (/\b(?:503|busy|rate limit|daily limit|quota|switching|retrying|trying next|loop|limit reached|fallback)\b/i.test(String(item.detail))) {
                return 'agent-item-detail agent-item-detail-warning';
            }
            return 'agent-item-detail';
        },

        thoughtHeading(item) {
            if (!item) {
                return '';
            }
            if (item.status === 'running') {
                return item.title || this.labels.thinking || 'Thinking';
            }
            const duration = this.formatDuration(item);
            if (!duration) {
                return item.title || this.labels.thinking || 'Thinking';
            }
            return (this.labels.thoughtFor || 'Thought for :duration').replace(':duration', duration);
        },

        formatDuration(item) {
            if (!item) {
                return '';
            }
            let ms = typeof item.duration_ms === 'number' ? item.duration_ms : null;
            if (ms === null && item.status === 'running' && item.started_at) {
                const parsed = Date.parse(item.started_at);
                if (Number.isFinite(parsed)) {
                    ms = Math.max(0, this.nowMs - parsed);
                }
            }
            if (ms === null) {
                return '';
            }
            if (ms < 1000 && item.status !== 'running') {
                return `${(ms / 1000).toFixed(1)}s`;
            }
            const totalSeconds = Math.max(0, Math.floor(ms / 1000));
            const minutes = Math.floor(totalSeconds / 60);
            const seconds = totalSeconds % 60;
            if (minutes > 0) {
                return `${minutes}m ${String(seconds).padStart(2, '0')}s`;
            }
            return `${totalSeconds}s`;
        },

        metricLabel(type, count) {
            if (!count || count <= 0) {
                return '';
            }
            const pair = this.labels[type] || '';
            const parts = pair.split('|');
            const template = count === 1 ? parts[0] : (parts[1] || parts[0]);
            return template.replace(':count', String(count));
        },

        onListScroll(event) {
            const el = event?.target;
            if (!el) {
                return;
            }
            this.pinnedToBottom = (el.scrollHeight - el.scrollTop - el.clientHeight) < 32;
        },

        scrollToLatest() {
            const el = this.$refs.streamList;
            if (!el || !this.pinnedToBottom) {
                return;
            }
            el.scrollTop = el.scrollHeight;
        },
    }));

    Alpine.data('traceRunSections', (runId) => ({
        storageKey: `trace:run-sections:${runId}`,
        collapsed: {},
        allCollapsed: false,

        init() {
            let storedMap = {};
            try {
                const stored = sessionStorage.getItem(this.storageKey);
                if (stored) {
                    const parsed = JSON.parse(stored);
                    if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                        storedMap = parsed;
                    }
                }
            } catch {}

            const seeded = {};
            for (const entry of this.sectionEntries()) {
                seeded[entry.key] = storedMap[entry.key] === undefined
                    ? entry.defaultCollapsed
                    : Boolean(storedMap[entry.key]);
            }
            this.collapsed = { ...storedMap, ...seeded };

            if (window.location.hash && window.location.hash.length > 1) {
                this.expandForHash(window.location.hash);
            }

            this.$nextTick(() => this.syncDetails());
        },

        sectionEntries() {
            return Array.from(this.$root.querySelectorAll('[data-run-section]'))
                .map((el) => ({
                    key: el.getAttribute('data-run-section'),
                    defaultCollapsed: el.getAttribute('data-default-collapsed') === 'true',
                }))
                .filter((entry) => Boolean(entry.key));
        },

        resultDetails() {
            return Array.from(this.$root.querySelectorAll('details.result-details'));
        },

        isCollapsed(key, defaultCollapsed = false) {
            const value = this.collapsed[key];
            return value === undefined ? Boolean(defaultCollapsed) : Boolean(value);
        },

        persist() {
            try {
                sessionStorage.setItem(this.storageKey, JSON.stringify(this.collapsed));
            } catch {}
        },

        toggle(key, defaultCollapsed = false) {
            this.collapsed[key] = !this.isCollapsed(key, defaultCollapsed);
            this.persist();
            this.syncDetails();
        },

        expand(key) {
            const entry = this.sectionEntries().find((item) => item.key === key);
            if (!this.isCollapsed(key, entry?.defaultCollapsed ?? false)) {
                return;
            }
            this.collapsed[key] = false;
            this.persist();
            this.syncDetails();
        },

        syncDetails() {
            const entries = this.sectionEntries();
            const details = this.resultDetails();
            const sectionsCollapsed = entries.length === 0 || entries.every((entry) => this.isCollapsed(entry.key, entry.defaultCollapsed));
            const detailsClosed = details.every((el) => !el.open);
            this.allCollapsed = (entries.length > 0 || details.length > 0) && sectionsCollapsed && detailsClosed;
        },

        toggleAllSections() {
            const collapse = !this.allCollapsed;
            for (const entry of this.sectionEntries()) {
                this.collapsed[entry.key] = collapse;
            }
            for (const el of this.resultDetails()) {
                el.open = !collapse;
            }
            this.persist();
            this.allCollapsed = collapse;
        },

        expandForHash(hash) {
            const id = decodeURIComponent(hash.slice(1));
            if (!id) {
                return;
            }
            const target = document.getElementById(id);
            if (!target || !this.$root.contains(target)) {
                return;
            }
            let node = target;
            while (node && node !== this.$root) {
                const sectionKey = node.getAttribute?.('data-run-section');
                if (sectionKey) {
                    this.expand(sectionKey);
                }
                if (node instanceof HTMLDetailsElement) {
                    node.open = true;
                }
                node = node.parentElement;
            }
        },

        handleAnchorClick(event) {
            const link = event.target.closest?.('a[href^="#"]');
            if (!link) {
                return;
            }
            const href = link.getAttribute('href');
            if (href && href.length > 1) {
                this.expandForHash(href);
            }
        },
    }));

    Alpine.data('traceStaticActivity', () => ({
        allExpanded: false,

        init() {
            this.sync();
        },

        detailsList() {
            return Array.from(this.$root.querySelectorAll('details.agent-thought-static'));
        },

        sync() {
            const items = this.detailsList();
            this.allExpanded = items.length > 0 && items.every((el) => el.open);
        },

        toggleAll() {
            const nextOpen = !this.allExpanded;
            for (const el of this.detailsList()) {
                el.open = nextOpen;
            }
            this.allExpanded = nextOpen;
        },
    }));

    Alpine.data('traceRunSetup', (operator, project, version) => ({
        fields: [],
        nextFieldId: 0,
        submitting: false,
        accountMode: 'temporary',
        accountUsername: '',
        accountEmail: '',
        accountPassword: '',
        hasSavedPassword: false,
        replacePassword: false,
        removePassword: false,
        accountSaved: false,
        savingAccount: false,
        temporaryDraft: null,
        dirty: false,
        saved: false,
        saving: null,
        timer: null,

        init() {
            this.$nextTick(() => {
                if (this.savedAccount()) this.setAccountMode('saved');
            });
            const key = `trace:workspace:${operator}:${project}`;
            try {
                const previous = JSON.parse(localStorage.getItem(key) || 'null');
                if (version === 0 && previous && typeof previous === 'object') {
                    const { runMode, publicationMode, reviewDepth } = previous;
                    this.$wire.importRunSetup({ runMode, publicationMode, reviewDepth });
                }
                localStorage.removeItem(key);
            } catch { /* The server preference remains available. */ }
        },

        edited(event) {
            if (!event.target.matches('[data-run-preference]')) return;
            if (event.target === this.$refs.guidance) {
                this.$wire.$set('runGuidance', this.scrubGuidance(event.target.value), false);
            }
            this.dirty = true;
            this.saved = false;
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.save(), 350);
        },

        async save() {
            clearTimeout(this.timer);
            if (this.saving) await this.saving;
            if (!this.dirty) return;
            this.dirty = false;
            this.saving = this.$wire.saveRunSetup();
            try {
                await this.saving;
            } finally {
                this.saving = null;
            }
        },

        async beforeNavigation(event) {
            if ((!this.dirty && !this.saving) || event.defaultPrevented || event.button !== 0
                || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            const link = event.target.closest('a[href]');
            if (!link || link.target || link.origin !== location.origin || link.hasAttribute('download')) return;
            event.preventDefault();
            await this.save();
            window.location.assign(link.href);
        },

        async launch() {
            if (this.submitting) return;
            this.submitting = true;
            clearTimeout(this.timer);
            try {
                await this.save();
                const temporary = this.accountMode === 'temporary';
                await this.$wire.startRun(temporary ? this.accountEmail : '', temporary ? this.accountPassword : '',
                    temporary ? this.submittedFields() : [], !temporary, temporary ? this.accountUsername : '');
            } finally {
                this.submitting = false;
            }
        },

        queued() {
            if (this.accountMode === 'temporary') {
                this.accountPassword = '';
                for (const field of this.fields) {
                    if (field.type === 'secret') field.value = '';
                }
            }
            this.dirty = false;
        },

        savedAccount() {
            return JSON.parse(this.$refs.accountData?.dataset.account || 'null');
        },

        setAccountMode(mode) {
            if (this.accountMode === 'temporary' && mode !== 'temporary') {
                this.temporaryDraft = { username: this.accountUsername, email: this.accountEmail, password: this.accountPassword, fields: this.fields };
            }
            const account = mode === 'edit' ? this.savedAccount() : (mode === 'temporary' ? this.temporaryDraft : null);
            this.accountMode = mode;
            this.accountUsername = account?.username || '';
            this.accountEmail = account?.email || '';
            this.accountPassword = account?.password || '';
            this.hasSavedPassword = mode === 'edit' && Boolean(account?.passwordSaved);
            this.replacePassword = false;
            this.removePassword = false;
            this.fields = (account?.fields || []).map(field => ({
                ...field, id: this.nextFieldId++, original: mode === 'edit' ? field.label : null,
            }));
            if (mode === 'edit') this.$nextTick(() => (this.accountEmail ? this.$refs.testEmail : this.$refs.testUsername)?.focus());
        },

        addField() {
            const id = this.nextFieldId++;
            this.fields.push({ id, label: '', type: 'secret', value: '' });
            this.$nextTick(() => document.getElementById('qa-test-field-label-' + id)?.focus());
        },

        forcedSecret(label) {
            return /password|passphrase|passcode|token|api[ _-]?key|secret|kata[ _-]?sandi/i.test(label);
        },

        submittedFields() {
            return this.fields.filter(field => field.label.trim() || field.value)
                .map(({ label, value, type, original }) => ({ label, value, type, original }));
        },

        scrubGuidance(value) {
            const credentials = [this.accountUsername, this.accountEmail, this.accountPassword, ...this.fields.map(field => field.value)].filter(Boolean);
            for (const credential of credentials) {
                const escaped = credential.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                const pattern = credential.length < 4 ? `(?<![\\p{L}\\p{N}])${escaped}(?![\\p{L}\\p{N}])` : escaped;
                value = value.replace(new RegExp(pattern, 'giu'), '[redacted]');
            }
            return value;
        },

        async saveAccount() {
            if (this.savingAccount) return;
            this.savingAccount = true;
            this.accountSaved = false;
            try {
                const saved = await this.$wire.saveWebsiteTestAccount(this.accountEmail, this.accountPassword,
                    this.submittedFields(), this.accountMode === 'edit', this.removePassword, this.accountUsername);
                if (saved) {
                    this.setAccountMode('saved');
                    this.temporaryDraft = null;
                    this.accountSaved = true;
                    this.$nextTick(() => this.$refs.accountSummary.focus());
                }
            } finally {
                this.savingAccount = false;
            }
        },

        async removeAccount(message) {
            if (!window.confirm(message)) return;
            if (await this.$wire.removeWebsiteTestAccount()) {
                this.accountSaved = false;
                this.temporaryDraft = null;
                this.setAccountMode('temporary');
                this.$nextTick(() => this.$refs.accountSummary.focus());
            }
        },

        destroy() {
            clearTimeout(this.timer);
        },
    }));

    Alpine.data('traceClipboard', (url) => ({
        copied: false,
        timer: null,
        async copy() {
            try {
                await navigator.clipboard.writeText(url);
                this.copied = true;
                clearTimeout(this.timer);
                this.timer = setTimeout(() => { this.copied = false; }, 2000);
            } catch {
                window.prompt('', url);
            }
        },
        destroy() {
            clearTimeout(this.timer);
        },
    }));
});
