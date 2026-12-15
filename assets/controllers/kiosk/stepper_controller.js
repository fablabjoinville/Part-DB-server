import { Controller } from '@hotwired/stimulus';

/**
 * Withdraw form of the kiosk part page: the − / + counter (minimum 1, maximum the withdrawable amount of the
 * chosen lot), the choice of the drawer when the part has several lots (which lights that drawer up), and the
 * PEGUEI button, which is disabled on submit so that a double tap withdraws only once.
 */
export default class extends Controller {
    static targets = ['amount', 'lot', 'minus', 'plus', 'submit'];

    static values = {
        highlightToken: String,
    };

    connect() {
        this.submitting = false;
        this.render();
    }

    /** The chosen lot: the hidden field (one lot) or the checked radio button (several lots). */
    get chosenLot() {
        return this.lotTargets.find((input) => input.type === 'hidden' || input.checked) ?? null;
    }

    get max() {
        const lot = this.chosenLot;
        return lot ? Math.max(1, parseInt(lot.dataset.max, 10) || 1) : 1;
    }

    get value() {
        return parseInt(this.amountTarget.value, 10) || 1;
    }

    set value(amount) {
        this.amountTarget.value = Math.min(this.max, Math.max(1, amount));
        this.render();
    }

    decrement() {
        this.value = this.value - 1;
    }

    increment() {
        this.value = this.value + 1;
    }

    choose(event) {
        // Clamp the counter to the amount of the newly chosen lot
        this.value = this.value;

        const url = event.target.dataset.highlightUrl;
        if (url) {
            const body = new FormData();
            body.append('_token', this.highlightTokenValue);
            // Lighting the drawer is a convenience: errors are ignored
            fetch(url, { method: 'POST', body }).catch(() => {});
        }
    }

    submit(event) {
        if (this.submitting || !this.chosenLot) {
            event.preventDefault();
            return;
        }
        // The button has no name, so disabling it does not change the submitted data
        this.submitting = true;
        this.submitTarget.disabled = true;
    }

    render() {
        const max = this.max;
        this.amountTarget.max = max;
        this.minusTarget.disabled = this.value <= 1;
        this.plusTarget.disabled = this.value >= max;
        this.submitTarget.disabled = this.submitting || !this.chosenLot;
    }
}
