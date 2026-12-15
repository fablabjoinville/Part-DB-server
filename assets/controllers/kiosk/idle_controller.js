import { Controller } from '@hotwired/stimulus';

/**
 * Goes back to the kiosk home after a period without touch or key presses.
 * Does nothing on the home page itself.
 */
export default class extends Controller {
    static values = {
        homeUrl: String,
        timeout: { type: Number, default: 60000 },
        isHome: Boolean,
    };

    connect() {
        this.reset();
    }

    disconnect() {
        clearTimeout(this.timer);
    }

    reset() {
        clearTimeout(this.timer);
        if (this.isHomeValue) {
            return;
        }
        this.timer = setTimeout(() => {
            // replace(): the abandoned page must not come back with the browser's back gesture
            window.location.replace(this.homeUrlValue);
        }, this.timeoutValue);
    }
}
