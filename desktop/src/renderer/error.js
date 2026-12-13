(async function initErrorPage() {
    const titleEl = document.getElementById('error-title');
    const reasonEl = document.getElementById('error-reason');
    const urlEl = document.getElementById('error-url');
    const codeRowEl = document.getElementById('error-code-row');
    const codeEl = document.getElementById('error-code');
    const retryBtn = document.getElementById('btn-retry');

    try {
        const state = await window.traceDesktop.getErrorState();
        if (state) {
            if (state.title) titleEl.textContent = state.title;
            if (state.reason) reasonEl.textContent = state.reason;
            if (state.url) urlEl.textContent = state.url;
            if (state.description || state.code !== undefined) {
                codeRowEl.classList.remove('hidden');
                codeEl.textContent = [state.description, state.code !== undefined ? `(${state.code})` : '']
                    .filter(Boolean)
                    .join(' ');
            }
        }
    } catch {
        // Keep default Indonesian fallback copy.
    }

    retryBtn.addEventListener('click', async () => {
        retryBtn.disabled = true;
        retryBtn.textContent = 'Mencoba lagi...';
        try {
            await window.traceDesktop.retryLoad();
        } finally {
            retryBtn.disabled = false;
            retryBtn.textContent = 'Coba lagi';
        }
    });
})();
