(function () {
    'use strict';
    document.querySelectorAll('[data-suawave-status]').forEach(function (section) {
        const { suawaveStatus, suawaveRevision } = section.dataset;
        async function poll() {
            if (!document.hidden) {
                try {
                    const response = await fetch(suawaveStatus, { cache: 'no-store', credentials: 'same-origin' });
                    if (response.status === 404) {
                        return;
                    }
                    if (response.ok) {
                        const { revision } = await response.json();
                        if (revision && revision !== suawaveRevision) {
                            window.location.reload();
                            return;
                        }
                    }
                } catch (error) {
                }
            }
            window.setTimeout(poll, 5000);
        }
        window.setTimeout(poll, 5000);
    });
})();
