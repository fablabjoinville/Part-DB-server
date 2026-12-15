import { Controller } from '@hotwired/stimulus';

/**
 * On-screen keyboard of the kiosk. Writes into the search field, so the kiosk never depends on
 * the keyboard of the operating system (the field has inputmode="none").
 */
export default class extends Controller {
    static targets = ['input', 'form', 'panel'];

    open(event) {
        if (event && event.target && this.inputTargets.includes(event.target)) {
            this.activeInput = event.target;
        }
        this.panelTarget.hidden = false;
        this.panelTarget.setAttribute('aria-hidden', 'false');
        this.element.classList.add('kiosk-keyboard-open');
    }

    close() {
        this.panelTarget.hidden = true;
        this.panelTarget.setAttribute('aria-hidden', 'true');
        this.element.classList.remove('kiosk-keyboard-open');
    }

    press(event) {
        const input = this.input();
        if (!input) {
            return;
        }
        this.insert(input, event.currentTarget.dataset.key);
    }

    backspace() {
        const input = this.input();
        if (!input) {
            return;
        }
        const { start, end } = this.selection(input);
        if (start === end && start > 0) {
            this.replace(input, start - 1, end, '');
        } else {
            this.replace(input, start, end, '');
        }
    }

    clear() {
        const input = this.input();
        if (input) {
            input.value = '';
            input.focus();
        }
    }

    submit() {
        const input = this.input();
        const form = input ? input.form : (this.hasFormTarget ? this.formTarget : null);
        if (form) {
            form.requestSubmit();
        }
    }

    input() {
        if (this.activeInput && this.activeInput.isConnected) {
            return this.activeInput;
        }
        return this.hasInputTarget ? this.inputTarget : null;
    }

    insert(input, text) {
        const { start, end } = this.selection(input);
        this.replace(input, start, end, text);
    }

    selection(input) {
        // type="search" supports selectionStart; keep a fallback for inputs that do not
        const length = input.value.length;
        const start = input.selectionStart ?? length;
        const end = input.selectionEnd ?? length;
        return { start, end };
    }

    replace(input, start, end, text) {
        input.value = input.value.slice(0, start) + text + input.value.slice(end);
        const caret = start + text.length;
        input.focus();
        input.setSelectionRange(caret, caret);
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }
}
