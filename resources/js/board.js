const REFRESH_EVERY = 10_000;

const cardBeside = (card, direction) => {
    let sibling = card[direction];

    while (sibling && !sibling.matches('[data-card]')) {
        sibling = sibling[direction];
    }

    return sibling;
};

const board = () => {
    const refreshes = new Set();
    let dropped = Promise.resolve();
    let releaseUpdates = () => {};

    return {
        menu: null,
        filtersOpen: false,
        activeList: 0,
        announcement: '',
        isDragging: false,
        isRefreshing: false,

        init() {
            const refresh = () => this.refresh();
            const timer = setInterval(refresh, REFRESH_EVERY);
            document.addEventListener('visibilitychange', refresh);

            const stopIntercepting = this.$wire.$interceptMessage(({ message, onSuccess, onError, onFinish }) => {
                if (message.getActions().every((action) => action.name === '$refresh')) {
                    refreshes.add(message);
                    onFinish(() => refreshes.delete(message));
                    onError(({ response, preventDefault }) => {
                        // The next refresh tries again, so a short outage doesn't cover the board.
                        if (response.status >= 500) {
                            preventDefault();
                        }
                    });
                }

                onSuccess(({ onMorph }) => onMorph(() => dropped));
            });

            this.destroy = () => {
                clearInterval(timer);
                document.removeEventListener('visibilitychange', refresh);
                stopIntercepting();
            };
        },

        // An update during a drag would move the cards under the pointer.
        startDrag() {
            this.isDragging = true;
            dropped = new Promise((resolve) => (releaseUpdates = resolve));
            refreshes.forEach((message) => message.cancel());
        },

        endDrag() {
            this.isDragging = false;
            releaseUpdates();
        },

        async refresh() {
            if (document.hidden || this.isDragging || this.isRefreshing || !navigator.onLine) {
                return;
            }

            this.isRefreshing = true;

            try {
                await this.$wire.$refresh();
            } catch {
                // Livewire reports failures itself, and a drag cancels a refresh on purpose.
            } finally {
                this.isRefreshing = false;
            }
        },

        card(id) {
            return this.$refs.lists.querySelector(`[data-card="${id}"]`);
        },

        // Cards are placed beside one another instead of by number, because filters hide some of them.
        dropCard(id, position, listId) {
            const card = this.card(id);
            const previous = cardBeside(card, 'previousElementSibling');
            const next = cardBeside(card, 'nextElementSibling');

            if (previous) {
                this.moveCard(id, listId, 'after', previous);
            } else if (next) {
                this.moveCard(id, listId, 'before', next);
            } else {
                this.moveCard(id, listId);
            }
        },

        moveCard(id, listId, place = 'bottom', anchor = null) {
            return this.$wire.moveCard(Number(id), Number(listId), place, anchor && Number(anchor.dataset.card));
        },

        openMenu(button) {
            const card = button.closest('[data-card]');
            const list = card.closest('[data-list]');

            this.menu = {
                id: Number(card.dataset.card),
                key: card.dataset.key,
                listId: Number(list.dataset.list),
                listName: list.dataset.name,
                hasPrevious: cardBeside(card, 'previousElementSibling') !== null,
                hasNext: cardBeside(card, 'nextElementSibling') !== null,
            };

            this.$nextTick(() => {
                const at = button.getBoundingClientRect();
                const { offsetWidth, offsetHeight } = this.$refs.menu;
                const left = Math.min(window.innerWidth - offsetWidth - 12, Math.max(12, at.right - offsetWidth));
                const top = Math.min(window.innerHeight - offsetHeight - 12, at.bottom + 6);

                this.$refs.menu.style.left = `${left}px`;
                this.$refs.menu.style.top = `${Math.max(12, top)}px`;
            });
        },

        announce(text) {
            this.announcement = '';
            this.$nextTick(() => (this.announcement = text));
        },

        // The board keeps refreshing under the menu, so its card may have gone elsewhere.
        takeMenuCard() {
            const { id, listId } = this.menu;
            const card = this.card(id);

            this.menu = null;

            if (Number(card?.closest('[data-list]').dataset.list) === listId) {
                return card;
            }

            this.explainChange();
            this.focusCard(id, listId);

            return null;
        },

        explainChange() {
            new window.FilamentNotification()
                .title('The card was not moved')
                .body('The board has changed since you opened the menu.')
                .danger()
                .send();
        },

        async move(where) {
            const { id, key, listId, listName } = this.menu;
            const card = this.takeMenuCard();

            if (!card) {
                return;
            }

            const sibling = {
                up: ['before', 'previousElementSibling'],
                down: ['after', 'nextElementSibling'],
            }[where];
            const anchor = sibling ? cardBeside(card, sibling[1]) : null;

            if (sibling && !anchor) {
                this.explainChange();
                this.focusCard(id, listId);

                return;
            }

            if (await this.moveCard(id, listId, sibling?.[0] ?? where, anchor)) {
                this.announce(`${key} moved ${sibling ? where : `to the ${where}`} in ${listName}`);
            }

            this.focusCard(id, listId);
        },

        async moveToList(listId, listName) {
            const { id, key, listId: from } = this.menu;
            const card = this.takeMenuCard();

            if (!card) {
                return;
            }

            const neighbour = cardBeside(card, 'nextElementSibling') ?? cardBeside(card, 'previousElementSibling');
            const neighbourId = neighbour?.dataset.card;

            if (await this.moveCard(id, listId)) {
                this.announce(`${key} moved to ${listName}`);
            }

            this.focusCard(neighbourId, from);
        },

        // Where the person was working, because the button they used may be gone.
        focusCard(id, listId) {
            this.$nextTick(() => {
                const list = this.$refs.lists.querySelector(`[data-list="${listId}"]`);
                const target = this.card(id)?.querySelector('.board-move-btn') ?? list?.querySelector('.board-list-foot button');
                target?.focus();
            });
        },

        showList(index) {
            this.$refs.lists.children[index]?.scrollIntoView({ inline: 'start', block: 'nearest' });
        },

        syncActiveList() {
            const lists = this.$refs.lists;
            this.activeList = Math.round(lists.scrollLeft / lists.clientWidth);
            this.$refs.tabs.children[this.activeList]?.scrollIntoView({ inline: 'center', block: 'nearest' });
        },
    };
};

const quickAdd = (listId) => ({
    isOpen: false,
    isSaving: false,
    title: '',
    project: '',

    open() {
        this.project = this.$root.dataset.project;
        this.isOpen = true;
        this.$nextTick(() => this.$refs.title.focus());
    },

    close() {
        this.isOpen = false;
        this.$nextTick(() => this.$refs.open.focus());
    },

    async submit() {
        this.isSaving = true;

        try {
            if (await this.$wire.addCard(listId, this.title, this.project ? Number(this.project) : null)) {
                this.title = '';
            }
        } finally {
            this.isSaving = false;
            this.$refs.title.focus();
        }
    },
});

document.addEventListener('alpine:init', () => {
    window.Alpine.data('board', board);
    window.Alpine.data('quickAdd', quickAdd);
});
