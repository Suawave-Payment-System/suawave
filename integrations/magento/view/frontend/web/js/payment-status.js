define([], function () {
    'use strict';
    return function (config) {
        async function poll() {
            if (!document.hidden) {
                try {
                    const response = await fetch(config.url, { cache: 'no-store', credentials: 'same-origin' });
                    if (response.status === 404) {
                        return;
                    }
                    if (response.ok) {
                        const { revision } = await response.json();
                        if (revision && revision !== config.revision) {
                            window.location.replace(config.paymentUrl);
                            return;
                        }
                    }
                } catch (error) {
                }
            }
            window.setTimeout(poll, 5000);
        }
        window.setTimeout(poll, 5000);
    };
});
