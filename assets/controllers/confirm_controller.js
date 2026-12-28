import { Controller } from '@hotwired/stimulus';

/*
 * Accessible confirmation dialog for destructive forms.
 *
 * Usage:
 *   <form method="post" data-controller="confirm" data-confirm="Really delete?">
 *       ...
 *       {% include '_confirm_dialog.html.twig' with {dialog_id: 'delete-1'} %}
 *   </form>
 */
export default class extends Controller {
    static targets = ['dialog', 'message'];

    connect() {
        this.confirmed = false;
        this.pendingSubmitter = null;
        this.onSubmit = this.onSubmit.bind(this);
        this.element.addEventListener('submit', this.onSubmit);
    }

    disconnect() {
        this.element.removeEventListener('submit', this.onSubmit);
    }

    onSubmit(event) {
        if (this.confirmed || !this.hasDialogTarget) {
            return;
        }

        event.preventDefault();
        this.pendingSubmitter = event.submitter || null;

        if (this.hasMessageTarget) {
            this.messageTarget.textContent = this.element.dataset.confirm || '';
        }

        this.dialogTarget.showModal();
    }

    proceed(event) {
        event.preventDefault();
        this.confirmed = true;
        this.dialogTarget.close();

        try {
            if (this.pendingSubmitter) {
                this.element.requestSubmit(this.pendingSubmitter);
            } else {
                this.element.requestSubmit();
            }
        } finally {
            this.confirmed = false;
            this.pendingSubmitter = null;
        }
    }

    cancel(event) {
        event.preventDefault();
        this.pendingSubmitter = null;
        this.dialogTarget.close();
    }
}
