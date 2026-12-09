import './repository-editor';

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

    Alpine.data('traceRunSetup', (operator, project, version) => ({
        fields: [],
        nextFieldId: 0,
        submitting: false,
        accountMode: 'temporary',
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
                    temporary ? this.submittedFields() : [], !temporary);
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
                this.temporaryDraft = { email: this.accountEmail, password: this.accountPassword, fields: this.fields };
            }
            const account = mode === 'edit' ? this.savedAccount() : (mode === 'temporary' ? this.temporaryDraft : null);
            this.accountMode = mode;
            this.accountEmail = account?.email || '';
            this.accountPassword = account?.password || '';
            this.hasSavedPassword = mode === 'edit' && Boolean(account?.passwordSaved);
            this.replacePassword = false;
            this.removePassword = false;
            this.fields = (account?.fields || []).map(field => ({
                ...field, id: this.nextFieldId++, original: mode === 'edit' ? field.label : null,
            }));
            if (mode === 'edit') this.$nextTick(() => this.$refs.testEmail.focus());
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
            const credentials = [this.accountEmail, this.accountPassword, ...this.fields.map(field => field.value)].filter(Boolean);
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
                    this.submittedFields(), this.accountMode === 'edit', this.removePassword);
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
