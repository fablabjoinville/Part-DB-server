import { Controller } from '@hotwired/stimulus';

/**
 * "Light up again" button of the kiosk part page: POSTs to kiosk_highlight for every lot.
 */
export default class extends Controller {
    static values = {
        urls: Array,
        token: String,
    };

    highlight(event) {
        event.preventDefault();
        const button = this.element;
        button.disabled = true;

        const requests = this.urlsValue.map((url) => {
            const body = new FormData();
            body.append('_token', this.tokenValue);
            return fetch(url, { method: 'POST', body })
                .then((response) => (response.ok ? response.json() : Promise.reject(response.status)));
        });

        Promise.allSettled(requests).then((results) => {
            const lit = results.some((r) => r.status === 'fulfilled' && r.value.dispatched > 0);
            button.classList.add(lit ? 'kiosk-btn-done' : 'kiosk-btn-failed');
            setTimeout(() => {
                button.classList.remove('kiosk-btn-done', 'kiosk-btn-failed');
                button.disabled = false;
            }, 2000);
        });
    }
}
