import '../css/wallet-release.css';

function mountUpload(form) {
    const { version, chunk, max, messages } = form.dataset;
    const labels = JSON.parse(messages);
    const input = form.querySelector('input[type=file]');
    const submit = form.querySelector('[type=submit]');
    const cancel = form.querySelector('[data-cancel]');
    const progress = form.querySelector('progress');
    const message = form.querySelector('[role=status]');
    const name = form.querySelector('[data-name]');
    const size = form.querySelector('[data-size]');
    const choose = name.textContent;
    const limit = size.textContent;
    let active;

    function enableSubmit(enabled) {
        submit.disabled = !enabled;
        submit.classList.toggle('fi-disabled', !enabled);
        submit.setAttribute('aria-disabled', String(!enabled));
    }

    function show(text, error = false) {
        message.textContent = text;
        message.classList.toggle('wr-error', error);
    }

    function select() {
        const file = input.files[0];
        name.textContent = file?.name ?? choose;
        size.textContent = file ? (file.size / 1048576).toFixed(1) + ' MiB' : limit;
        progress.hidden = true;
        enableSubmit(false);
        show('');
        if (!file) return;
        if (!/\.zip$/i.test(file.name) || !file.size || file.size > Number(max)) return show(labels.file, true);
        if (file.name !== 'sscpay-wallet-signed-' + version + '.zip') {
            return show(labels.wrong_version, true);
        }
        enableSubmit(true);
    }

    input.addEventListener('change', select);
    cancel.addEventListener('click', () => active?.abort());
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (active || submit.disabled || !input.files.length) return;
        const file = input.files[0];
        active = new AbortController();
        input.disabled = true;
        enableSubmit(false);
        progress.hidden = cancel.hidden = false;
        progress.value = 0;
        try {
            const upload = crypto.randomUUID?.() ?? form.elements.upload.value;
            for (let offset = 0; offset < file.size; offset += Number(chunk)) {
                const end = Math.min(offset + Number(chunk), file.size);
                const data = new FormData(form);
                for (const [key, value] of Object.entries({ upload, version, size: file.size, offset })) {
                    data.set(key, String(value));
                }
                data.set('chunk', file.slice(offset, end), 'chunk.bin');
                cancel.hidden = end === file.size;
                show(cancel.hidden ? labels.verifying : labels.uploading + ' ' + Math.floor(progress.value) + '%');
                const { response, result } = await sendChunk(form.action, data, active.signal, end === file.size);
                if (!response.ok) {
                    const reason = ({ 401: 'session', 403: 'session', 413: 'limit', 419: 'session', 422: 'invalid', 429: 'busy' })[response.status];
                    return show(labels[reason ?? result.status] ?? labels.network, true);
                }
                progress.value = end / file.size * 100;
                if (end === file.size && result.status === 'published' && result.version === version) {
                    show(labels.published);
                    window.location.reload();
                    return;
                }
                if (result.status !== 'uploading' || result.offset !== end || end === file.size) {
                    return show(labels.network, true);
                }
            }
        } catch (error) {
            show(error.name === 'AbortError' ? labels.cancelled : labels.network, error.name !== 'AbortError');
        } finally {
            active = null;
            cancel.hidden = true;
            input.disabled = false;
            enableSubmit(true);
        }
    });
    select();
}

async function sendChunk(url, body, signal, last) {
    for (let attempt = 0; ; attempt++) {
        try {
            const response = await fetch(url, {
                method: 'POST', body, signal, headers: { Accept: 'application/json' }, redirect: 'error',
            });
            const result = await response.json().catch(() => ({}));
            if (response.status !== 409 || result.status !== 'busy' || attempt >= 4) return { response, result };
        } catch (error) {
            // A lost final response may mean the version is live. Ask the operator to check it.
            if (last || signal.aborted || attempt >= 2) throw error;
        }
        await new Promise(resolve => setTimeout(resolve, 1000 * (2 ** attempt)));
    }
}

document.querySelectorAll('[data-wallet-release]').forEach(mountUpload);
