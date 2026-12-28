import { isRefresh, refreshRegularly } from './refresh.js';

const withPlainLineBreaks = (text) => text.replaceAll(/\r\n?/g, '\n');

const card = () => ({
    boardUrl: `/${sessionStorage.getItem('board-filters') ?? ''}`,
    isGone: false,
    // On some systems each arrow key changes a select, so a choice made with keys is saved on leaving it.
    isUsingKeys: false,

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
        if (this.hasUnsavedText()) {
            event.preventDefault();
        }
    },
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('card', card);
});
