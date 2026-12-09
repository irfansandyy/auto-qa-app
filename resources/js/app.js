import './repository-editor';

document.addEventListener('alpine:init', () => {
    Alpine.data('traceWorkspace', (account, project, options) => ({
        init() {
            if (!project) return;

            const key = `trace:workspace:${account}:${project}`;
            const read = () => {
                try { return JSON.parse(localStorage.getItem(key)) ?? {}; }
                catch { return {}; }
            };
            const saved = read();
            for (const [name, accepted] of Object.entries(options)) {
                if (accepted.includes(saved[name])) this.$wire.$set(name, saved[name], false);
                this.$watch(`$wire.${name}`, (value) => {
                    if (!accepted.includes(value)) return;
                    try { localStorage.setItem(key, JSON.stringify({ ...read(), [name]: value })); }
                    catch { /* Storage can be disabled by the browser. */ }
                });
            }
        },

        useRunUrl(url) {
            if (url) history.replaceState(history.state, '', url);
        },
    }));
});
