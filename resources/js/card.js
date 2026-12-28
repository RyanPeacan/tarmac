import { isRefresh, refreshRegularly } from './refresh.js';

const PROBLEMS = {
    401: 'You are signed out. Sign in again and retry.',
    403: 'This card can’t be changed right now.',
    404: 'This card can’t be found any more.',
    413: 'This file is larger than the server accepts.',
    419: 'This page is too old. Reload it and retry.',
    429: 'Too many files at once. Wait a minute and retry.',
};

const send = (url, file, onProgress) =>
    new Promise((resolve, reject) => {
        const request = new XMLHttpRequest();
        request.open('PUT', `${url}?${new URLSearchParams({ name: file.name })}`);
        request.setRequestHeader('Accept', 'application/json');
        request.setRequestHeader('Content-Type', 'application/octet-stream');
        request.setRequestHeader('X-CSRF-TOKEN', document.querySelector('meta[name="csrf-token"]').content);
        request.upload.onprogress = ({ loaded, total }) => onProgress(Math.floor((loaded / total) * 100));
        request.onload = () => {
            if (request.status === 201) {
                resolve();
            } else if (request.status === 422) {
                reject(new Error(JSON.parse(request.responseText).message));
            } else {
                reject(new Error(PROBLEMS[request.status] ?? 'Something went wrong. Try again.'));
            }
        };
        request.onerror = () => reject(new Error('The connection was lost. Try again.'));
        request.send(file);
    });

const withPlainLineBreaks = (text) => text.replaceAll(/\r\n?/g, '\n');

// Browsers call every pasted screenshot "image.png".
const withOwnName = (file) => {
    const [, extension] = file.name.match(/^image\.(\w+)$/) ?? [];
    const now = new Date();
    const time = new Date(now - now.getTimezoneOffset() * 60_000).toISOString().slice(0, 19).replaceAll(/[T:]/g, '-');

    return extension ? new File([file], `screenshot-${time}.${extension}`, { type: file.type }) : file;
};

let lastUpload = 0;

const card = () => ({
    boardUrl: `/${sessionStorage.getItem('board-filters') ?? ''}`,
    isGone: false,
    // On some systems each arrow key changes a select, so a choice made with keys is saved on leaving it.
    isUsingKeys: false,
    isDragging: false,
    uploads: [],
    uploadNews: '',

    init() {
        const stopRefreshing = refreshRegularly(this.$wire, () => this.isGone);

        const stopIntercepting = this.$wire.$interceptMessage(({ message, onError }) => {
            onError(({ response, preventDefault }) => {
                if (response.status === 404) {
                    preventDefault();
                    this.isGone = true;
                    this.$nextTick(() => !isRefresh(message) && this.$refs.gone.focus());
                }
            });
        });

        this.destroy = () => {
            stopRefreshing();
            stopIntercepting();
        };
    },

    saveChoice(select) {
        if (select.value !== select.dataset.saved) {
            select.dataset.saved = select.value;
            this.$wire.$commit();
        }
    },

    hasUnsavedText() {
        return [...this.$root.querySelectorAll('[data-saved]')].some(
            (field) => field.value !== withPlainLineBreaks(field.dataset.saved),
        );
    },

    warnBeforeLeaving(event) {
        if (this.hasUnsavedText() || this.uploads.some((upload) => !upload.problem)) {
            event.preventDefault();
        }
    },

    // The picker is only there when the person can add files.
    canAttach() {
        return this.$refs.picker !== undefined && !this.isGone && document.querySelector('.fi-modal.fi-modal-open') === null;
    },

    dragOver(event) {
        if (event.dataTransfer?.types.includes('Files')) {
            // Otherwise the browser would open a dropped file in place of the page.
            event.preventDefault();
            this.isDragging = this.canAttach();
            event.dataTransfer.dropEffect = this.isDragging ? 'copy' : 'none';
        }
    },

    drop(event) {
        this.isDragging = false;

        if (event.dataTransfer?.types.includes('Files')) {
            event.preventDefault();
            this.canAttach() && this.attach(event.dataTransfer.files);
        }
    },

    paste(event) {
        // Text copied from a document often comes with a picture of itself.
        const isPastingText = event.target.closest?.('input, textarea') && event.clipboardData.types.includes('text/plain');

        if (event.clipboardData.files.length > 0 && !isPastingText && this.canAttach()) {
            event.preventDefault();
            this.attach([...event.clipboardData.files].map(withOwnName));
        }
    },

    async attach(files) {
        const { url, maxMb } = this.$refs.picker.dataset;
        const added = [...files].map((file) => {
            this.uploads.push({ id: ++lastUpload, name: file.name, percent: 0, problem: null });

            return [file, this.uploads.at(-1)];
        });

        for (const [file, upload] of added) {
            try {
                if (file.size > maxMb * 1024 * 1024) {
                    throw new Error(`This file is larger than ${maxMb} MB.`);
                }

                await send(url, file, (percent) => (upload.percent = percent));
                // The file is attached even when this fails, and the next refresh shows it.
                await this.$wire.$refresh().catch(() => {});
                this.dismiss(upload);
                this.uploadNews = `${upload.name} is attached.`;
            } catch (error) {
                upload.problem = error.message;
                this.uploadNews = `${upload.name} is not attached. ${error.message}`;
            }
        }
    },

    dismissProblem(upload) {
        // Alpine can't find the root from a button that is gone.
        const root = this.$root;
        this.dismiss(upload);
        this.$nextTick(() => {
            const next = [...root.querySelectorAll('[data-dismiss]')].find((button) => button.checkVisibility());
            (next ?? document.getElementById('card-attach') ?? document.getElementById('card-attachments-heading')).focus();
        });
    },

    dismiss(upload) {
        this.uploads = this.uploads.filter(({ id }) => id !== upload.id);
    },
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('card', card);
});
