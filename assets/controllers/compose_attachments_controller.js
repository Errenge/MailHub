import { Controller } from '@hotwired/stimulus';

/*
 * Shows selected outgoing attachments and allows removing them before sending.
 */
export default class extends Controller {
    static targets = ['input', 'list', 'template'];
    static values = { removeLabel: String };

    connect() {
        this.files = Array.from(this.inputTarget.files || []);
        this.render();
    }

    update() {
        this.files = Array.from(this.inputTarget.files || []);
        this.render();
    }

    remove(event) {
        const index = Number(event.params.index);

        if (!Number.isInteger(index) || index < 0 || index >= this.files.length) {
            return;
        }

        if (!this.removeFileAt(index)) {
            this.render();
            return;
        }

        this.render();
        this.focusAfterRemoval(index);
    }

    removeFileAt(index) {
        if (typeof DataTransfer === 'undefined') {
            return false;
        }

        try {
            const remaining = this.files.slice();
            remaining.splice(index, 1);

            const transfer = new DataTransfer();

            for (const file of remaining) {
                transfer.items.add(file);
            }

            this.inputTarget.files = transfer.files;

            if (this.inputTarget.files.length !== remaining.length) {
                return false;
            }

            this.files = remaining;

            return true;
        } catch {
            return false;
        }
    }

    focusAfterRemoval(index) {
        const buttons = Array.from(this.listTarget.querySelectorAll('button[data-action]'));

        if (buttons.length > 0) {
            const next = buttons[Math.min(index, buttons.length - 1)];

            if (next instanceof HTMLElement) {
                next.focus();
                return;
            }
        }

        this.inputTarget.focus();
    }

    render() {
        this.listTarget.replaceChildren();
        this.listTarget.classList.toggle('hidden', this.files.length === 0);

        const removable = typeof DataTransfer !== 'undefined';

        this.files.forEach((file, index) => {
            const fragment = this.templateTarget.content.cloneNode(true);
            const name = fragment.querySelector('[data-file-name]');
            const size = fragment.querySelector('[data-file-size]');
            const button = fragment.querySelector('button[data-action]');

            if (name) {
                name.textContent = file.name;
            }

            if (size) {
                size.textContent = this.formatSize(file.size);
            }

            if (button) {
                if (!removable) {
                    button.remove();
                } else {
                    button.dataset.composeAttachmentsIndexParam = String(index);

                    if (this.hasRemoveLabelValue) {
                        button.setAttribute('aria-label', this.removeLabelValue.replace('%name%', () => file.name));
                    }
                }
            }

            this.listTarget.appendChild(fragment);
        });
    }

    formatSize(bytes) {
        if (bytes < 1024) {
            return `${bytes} B`;
        }

        const units = ['KB', 'MB', 'GB'];
        let value = bytes / 1024;
        let index = 0;

        while (value >= 1024 && index < units.length - 1) {
            value /= 1024;
            index += 1;
        }

        const locale = document.documentElement.lang || 'de-DE';

        return `${value.toLocaleString(locale, { maximumFractionDigits: 1 })} ${units[index]}`;
    }
}
