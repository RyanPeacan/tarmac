import { send } from './upload.js';

const projectIcon = () => ({
    isBusy: false,
    problem: '',
    news: '',

    async upload(file) {
        const { url, maxBytes, limits } = this.$refs.picker.dataset;
        this.start();

        try {
            if (file.size > maxBytes) {
                throw new Error(limits);
            }

            await send(url, file, 'project');
            // The icon is saved even when this fails.
            await this.$wire.$refresh().catch(() => {});
            this.news = 'The icon is saved.';
        } catch (error) {
            this.problem = error.message;
        } finally {
            this.isBusy = false;
        }
    },

    async remove(project) {
        // Alpine can't find this from the button that was clicked once that is gone.
        const { choose } = this.$refs;
        this.start();

        try {
            await this.$wire.removeIcon(project);
            this.news = 'The icon is removed.';
            choose.focus();
        } finally {
            this.isBusy = false;
        }
    },

    start() {
        this.isBusy = true;
        this.problem = '';
        this.news = '';
    },
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('projectIcon', projectIcon);
});
