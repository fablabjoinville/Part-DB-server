import { Controller } from '@hotwired/stimulus';
import '../../css/app/electrodrawer.css';

/**
 * "Gaveteira" page: every button POSTs to an electrodrawer_* route; WLED is never called from the browser.
 */
export default class extends Controller {
    static targets = ['alert', 'alertText', 'color', 'effect', 'duration', 'power', 'powerLabel'];

    static values = {
        token: String,
        lightUrl: String,
        clearUrl: String,
        powerUrl: String,
        brightnessUrl: String,
        presetUrl: String,
        poweredOn: Boolean,
        labelOn: String,
        labelOff: String,
        errorText: String,
    };

    connect() {
        this.litTimer = null;
    }

    disconnect() {
        clearTimeout(this.litTimer);
    }

    light(event) {
        const button = event.currentTarget;
        const duration = parseInt(this.durationTarget.value, 10) || 1;
        this.send(this.lightUrlValue, {
            target: button.dataset.targetName,
            color: this.colorTarget.value.toUpperCase(),
            effect: this.effectTarget.value,
            duration: String(duration),
        }).then((ok) => {
            if (ok) {
                this.markLit(button, duration);
                this.setPowered(true);
            }
        });
    }

    clear() {
        this.send(this.clearUrlValue, {}).then((ok) => ok && this.unmarkLit());
    }

    togglePower() {
        const on = !this.poweredOnValue;
        this.send(this.powerUrlValue, { on: on ? '1' : '0' }).then((ok) => ok && this.setPowered(on));
    }

    brightness(event) {
        this.send(this.brightnessUrlValue, { bri: event.currentTarget.value });
    }

    preset(event) {
        if (event.currentTarget.value !== '') {
            this.send(this.presetUrlValue, { id: event.currentTarget.value });
        }
    }

    send(url, fields) {
        const body = new FormData();
        body.append('_token', this.tokenValue);
        Object.entries(fields).forEach(([key, value]) => body.append(key, value));

        return fetch(url, { method: 'POST', body })
            .then((response) => response.json().catch(() => ({ ok: false })))
            .catch(() => ({ ok: false }))
            .then((json) => {
                if (json.ok) {
                    this.alertTarget.classList.add('d-none');
                    return true;
                }
                this.alertTextTarget.textContent = json.error || this.errorTextValue;
                this.alertTarget.classList.remove('d-none');
                return false;
            });
    }

    markLit(button, duration) {
        this.unmarkLit();
        const lit = button.classList.contains('electrodrawer-letter')
            ? [button, ...button.parentElement.querySelectorAll('.electrodrawer-cell')]
            : [button];
        lit.forEach((el) => {
            el.classList.add('is-lit');
            el.style.setProperty('--electrodrawer-lit', this.colorTarget.value);
            el.setAttribute('aria-pressed', 'true');
        });
        this.litTimer = setTimeout(() => this.unmarkLit(), duration * 1000);
    }

    unmarkLit() {
        clearTimeout(this.litTimer);
        this.element.querySelectorAll('.is-lit').forEach((el) => {
            el.classList.remove('is-lit');
            el.removeAttribute('aria-pressed');
        });
    }

    setPowered(on) {
        this.poweredOnValue = on;
        this.powerTarget.setAttribute('aria-pressed', on ? 'true' : 'false');
        this.powerTarget.classList.toggle('btn-primary', on);
        this.powerTarget.classList.toggle('btn-outline-primary', !on);
        this.powerLabelTarget.textContent = on ? this.labelOnValue : this.labelOffValue;
        if (!on) {
            this.unmarkLit();
        }
    }
}
