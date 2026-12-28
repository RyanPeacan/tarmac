const REFRESH_EVERY = 10_000;

export const isRefresh = (message) => message.getActions().every((action) => action.name === '$refresh');

/**
 * Returns a function that stops it.
 */
export const refreshRegularly = ($wire, isPaused = () => false) => {
    let isRefreshing = false;

    const refresh = async () => {
        if (document.hidden || isRefreshing || !navigator.onLine || isPaused()) {
            return;
        }

        isRefreshing = true;

        try {
            await $wire.$refresh();
        } catch {
            // Livewire reports failures itself, and a drag cancels a refresh on purpose.
        } finally {
            isRefreshing = false;
        }
    };

    const stopIntercepting = $wire.$interceptMessage(({ message, onError }) => {
        if (isRefresh(message)) {
            onError(({ response, preventDefault }) => {
                // The next refresh tries again, so a short outage doesn't cover the page.
                if (response.status >= 500) {
                    preventDefault();
                }
            });
        }
    });

    const timer = setInterval(refresh, REFRESH_EVERY);
    document.addEventListener('visibilitychange', refresh);

    return () => {
        clearInterval(timer);
        document.removeEventListener('visibilitychange', refresh);
        stopIntercepting();
    };
};
