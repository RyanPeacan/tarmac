import { send } from './upload.js';

const projectIcon = () => ({
    isBusy: false,
    problem: '',
    news: '',

    async upload(file) {
        const { url, maxBytes, limits } = this.$refs.picker.dataset;
        // Livewire looks for its component on first use, which fails once someone closes the form.
        const refresh = this.$wire.$refresh;
        this.start();

        try {
            if (file.size > maxBytes) {
                throw new Error(limits);
            }

            await send(url, file, 'project');
            // The icon is saved even when this fails.
            await refresh().catch(() => {});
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
            if (!(await this.$wire.removeIcon(project))) {
                throw new Error('This project can’t be changed any more.');
            }

            this.news = 'The icon is removed.';
            choose.focus();
        } catch (error) {
            this.problem = error instanceof Error ? error.message : 'The icon is not removed. Try again.';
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
