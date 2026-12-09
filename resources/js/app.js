import './repository-editor';

window.addEventListener('pageshow', (event) => {
    if (event.persisted) window.location.reload();
});

document.addEventListener('alpine:init', () => {
    Alpine.data('traceWorkspace', () => ({
        useRunUrl(url) {
            if (url) history.replaceState(history.state, '', url);
        },
    }));

    Alpine.data('traceRunSetup', (operator, project, version) => ({
        fields: [],
        nextFieldId: 0,
        submitting: false,
        dirty: false,
        saved: false,
        saving: null,
        timer: null,

        init() {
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
            const redact = [this.$refs.testEmail?.value, this.$refs.testPassword?.value, ...this.fields.map((field) => field.value)].filter(Boolean);
            this.saving = this.$wire.saveRunSetup(redact);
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
                const submitted = this.fields.filter((field) => field.label.trim() || field.value)
                    .map(({ label, value }) => ({ label, value }));
                await this.$wire.startRun(this.$refs.testEmail.value, this.$refs.testPassword.value, submitted);
            } finally {
                this.submitting = false;
            }
        },

        queued() {
            this.fields = [];
            this.$refs.testEmail.value = '';
            this.$refs.testPassword.value = '';
            this.dirty = false;
        },

        destroy() {
            clearTimeout(this.timer);
        },
    }));

    Alpine.data('traceClipboard', () => ({
        copied: false,
        async copy() {
            this.$refs.reference.select();
            try {
                await navigator.clipboard.writeText(this.$refs.reference.value);
                this.copied = true;
            } catch { /* Selection provides a keyboard copy fallback. */ }
        },
    }));
});
