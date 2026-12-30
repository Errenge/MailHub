import { Controller } from '@hotwired/stimulus';

const PRESETS = {
    gmx: {
        imapHost: 'imap.gmx.net',
        imapPort: '993',
        imapTlsMode: 'implicit',
        smtpHost: 'smtp.gmx.net',
        smtpPort: '587',
        smtpTlsMode: 'starttls',
    },
    custom: {
        imapHost: '',
        imapPort: '993',
        imapTlsMode: 'implicit',
        smtpHost: '',
        smtpPort: '587',
        smtpTlsMode: 'starttls',
    },
    gmail: {
        imapHost: 'imap.gmail.com',
        imapPort: '993',
        imapTlsMode: 'implicit',
        smtpHost: 'smtp.gmail.com',
        smtpPort: '587',
        smtpTlsMode: 'starttls',
    },
    outlook: {
        imapHost: 'outlook.office365.com',
        imapPort: '993',
        imapTlsMode: 'implicit',
        smtpHost: 'smtp.office365.com',
        smtpPort: '587',
        smtpTlsMode: 'starttls',
    },
};

export default class extends Controller {
    static targets = ['provider'];

    providerChanged() {
        if (!this.hasProviderTarget) {
            return;
        }

        const preset = PRESETS[this.providerTarget.value];

        if (!preset) {
            return;
        }

        for (const [field, value] of Object.entries(preset)) {
            const input = this.element.querySelector(`[name$="[${field}]"]`);

            if (input instanceof HTMLInputElement || input instanceof HTMLSelectElement) {
                input.value = value;
            }
        }
    }
}
