/* Customer screens: cart badge refresh and gentle live updates. */
(function () {
    'use strict';
    if (!window.OK) return;

    // Customers follow their own orders: redraw the tracking screen when an event arrives.
    const tracking = document.getElementById('order-tracking');
    if (tracking) {
        const token = tracking.dataset.token;
        const cursor = parseInt(tracking.dataset.cursor || '0', 10);
        OK.createPoller(cursor, () => {
            fetch(OK.url('/api/orders/' + token), { headers: { Accept: 'application/json' } })
                .then((r) => r.json())
                .then((data) => {
                    if (!data.order) return;
                    const statusEl = document.getElementById('tracking-status');
                    if (statusEl && statusEl.dataset.status !== data.order.status) {
                        window.location.reload();
                    }
                })
                .catch(() => {});
        }, 10000);
    }
    /*
     * Favourite toggles: submit with fetch and flip the heart in place.
     * Without JS the same form posts normally and redirects back.
     */
    document.querySelectorAll('form.favourite-form').forEach((form) => {
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const button = form.querySelector('.favourite-btn');
            if (button) button.disabled = true;
            try {
                const data = await OK.submitForm(form);
                if (!data) return;
                const isFavourite = !!data.is_favourite;
                if (button) {
                    button.classList.toggle('is-favourite', isFavourite);
                    button.setAttribute('aria-pressed', isFavourite ? 'true' : 'false');
                    const heart = button.querySelector('.favourite-heart');
                    if (heart) heart.textContent = isFavourite ? '♥' : '♡';
                    const label = button.querySelector('.favourite-label');
                    if (label) label.textContent = isFavourite ? 'Saved' : 'Save';
                }
                // On the favourites page, removing an item removes its card.
                if (!isFavourite && window.location.pathname.endsWith('/favourites')) {
                    const card = form.closest('.menu-card');
                    if (card) card.remove();
                }
                OK.toast(isFavourite ? 'Saved to favourites' : 'Removed from favourites');
            } finally {
                if (button) button.disabled = false;
            }
        });
    });
})();
