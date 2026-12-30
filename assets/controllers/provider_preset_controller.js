import { Controller } from '@hotwired/stimulus';

const PRESETS = {
    gmx: {
        imapHost: 'imap.gmx.net',
        imapPort: '993',
        imapTlsMode: 'implicit',
        smtpHost: 'mail.gmx.net',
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
    static targets = ['provider', 'email', 'authType', 'passwordFields', 'oauthHint', 'providerHint'];

    connect() {
        this.updateAuthFields();
        this.updateProviderHint();
    }

    authTypeChanged() {
        this.updateAuthFields();
    }

    emailChanged() {
        this.updateProviderHint();

        if (!this.hasProviderTarget || this.providerTarget.value !== 'outlook') {
            return;
        }

        const input = this.element.querySelector('[name$="[smtpHost]"]');

        if (
            input instanceof HTMLInputElement
            && ['', 'smtp.office365.com', 'smtp-mail.outlook.com'].includes(input.value)
        ) {
            input.value = this.isConsumerOutlookEmail() ? 'smtp-mail.outlook.com' : 'smtp.office365.com';
        }
    }

    updateAuthFields() {
        if (!this.hasAuthTypeTarget) {
            return;
        }

        const isOAuth = this.authTypeTarget.value === 'oauth2';

        if (this.hasPasswordFieldsTarget) {
            this.passwordFieldsTarget.classList.toggle('hidden', isOAuth);

            for (const input of this.passwordFieldsTarget.querySelectorAll('input')) {
                if (input instanceof HTMLInputElement) {
                    input.disabled = isOAuth;
                }
            }
        }

        if (this.hasOAuthHintTarget) {
            this.oauthHintTarget.classList.toggle('hidden', !isOAuth);
        }
    }

    updateProviderHint() {
        if (!this.hasProviderTarget) {
            return;
        }

        const provider = this.providerTarget.value;

        for (const hint of this.providerHintTargets) {
            hint.classList.toggle('hidden', hint.dataset.providerHint !== provider);
        }
    }

    providerChanged() {
        this.updateProviderHint();

        if (!this.hasProviderTarget) {
            return;
        }

        const provider = this.providerTarget.value;
        const preset = PRESETS[provider];

        if (!preset) {
            return;
        }

        if (this.hasAuthTypeTarget) {
            if (provider === 'outlook') {
                this.authTypeTarget.value = 'oauth2';
            } else if (provider !== 'gmail' && this.authTypeTarget.value === 'oauth2') {
                this.authTypeTarget.value = 'password';
            }

            this.updateAuthFields();
        }

        for (const [field, value] of Object.entries(preset)) {
            const input = this.element.querySelector(`[name$="[${field}]"]`);

            if (input instanceof HTMLInputElement || input instanceof HTMLSelectElement) {
                input.value = field === 'smtpHost' && provider === 'outlook' && this.isConsumerOutlookEmail()
                    ? 'smtp-mail.outlook.com'
                    : value;
            }
        }
    }

    isConsumerOutlookEmail() {
        if (!this.hasEmailTarget) {
            return false;
        }

        const email = this.emailTarget.value.trim().toLowerCase();
        const atIndex = email.lastIndexOf('@');

        if (atIndex < 0) {
            return false;
        }

        let domains = [];

        try {
            domains = JSON.parse(this.element.dataset.outlookConsumerDomains ?? '[]');
        } catch {
            domains = [];
        }

        return Array.isArray(domains) && domains.includes(email.slice(atIndex + 1));
    }
}
