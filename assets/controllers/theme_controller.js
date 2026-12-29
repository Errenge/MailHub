import { Controller } from '@hotwired/stimulus';

const STORAGE_KEY = 'mailhub.theme';

export default class extends Controller {
    static values = {
        lightLabel: String,
        darkLabel: String,
    };

    connect() {
        this.updateLabel();
    }

    toggle() {
        const dark = !document.documentElement.classList.contains('dark');
        document.documentElement.classList.toggle('dark', dark);

        try {
            localStorage.setItem(STORAGE_KEY, dark ? 'dark' : 'light');
        } catch {
            // Storage may be unavailable (private mode); theme still switches for this page.
        }

        this.updateLabel();
    }

    updateLabel() {
        const dark = document.documentElement.classList.contains('dark');
        const label = dark ? this.lightLabelValue : this.darkLabelValue;
        this.element.setAttribute('aria-label', label);
        this.element.setAttribute('title', label);
    }
}
