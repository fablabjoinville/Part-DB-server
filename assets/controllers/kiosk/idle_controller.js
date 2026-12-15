import { Controller } from '@hotwired/stimulus';

/**
 * Goes back to the kiosk home after a period without touch or key presses.
 * On the home page itself it does not navigate: it clears the search field and closes the keyboard.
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
        this.timer = setTimeout(() => this.expire(), this.timeoutValue);
    }

    expire() {
        if (!this.isHomeValue) {
            // replace(): the abandoned page must not come back with the browser's back gesture
            window.location.replace(this.homeUrlValue);
            return;
        }

        this.element.querySelectorAll('input[type="search"]').forEach((input) => {
            input.value = '';
            input.blur();
        });
        this.dispatch('expired');
    }
}
