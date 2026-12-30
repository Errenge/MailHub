<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Form model for account creation and editing. Passwords are never stored here
 * longer than the request and are encrypted by the account service.
 */
final class AccountFormData
{
    public string $name = '';

    public string $emailAddress = '';

    #[Assert\NotNull(message: 'account.form.error.auth_type_required')]
    public ?AuthType $authType = AuthType::Password;

    #[Assert\NotNull(message: 'account.form.error.provider_required')]
    public ?MailProvider $provider = MailProvider::Gmx;

    public string $imapHost = 'imap.gmx.net';

    #[Assert\NotNull(message: 'account.form.error.port_required')]
    #[Assert\Range(notInRangeMessage: 'account.form.error.port_range', min: 1, max: 65535)]
    public ?int $imapPort = 993;

    #[Assert\NotNull(message: 'account.form.error.tls_required')]
    public ?TlsMode $imapTlsMode = TlsMode::Implicit;

    public string $smtpHost = 'mail.gmx.net';

    #[Assert\NotNull(message: 'account.form.error.port_required')]
    #[Assert\Range(notInRangeMessage: 'account.form.error.port_range', min: 1, max: 65535)]
    public ?int $smtpPort = 587;

    #[Assert\NotNull(message: 'account.form.error.tls_required')]
    public ?TlsMode $smtpTlsMode = TlsMode::Starttls;

    #[Assert\Length(max: 1024, maxMessage: 'account.form.error.password_too_long')]
    public string $password = '';

    public bool $keepCredentials = false;

    public bool $hasStoredPassword = false;

    public static function fromAccount(Account $account): self
    {
        $data = new self();
        $data->name = $account->getName();
        $data->emailAddress = $account->getEmailAddress();
        $data->authType = $account->getAuthType();
        $data->provider = $account->getProvider();
        $data->imapHost = $account->getImapHost();
        $data->imapPort = $account->getImapPort();
        $data->imapTlsMode = $account->getImapTlsMode();
        $data->smtpHost = $account->getSmtpHost();
        $data->smtpPort = $account->getSmtpPort();
        $data->smtpTlsMode = $account->getSmtpTlsMode();
        $data->hasStoredPassword = null !== $account->getEncryptedPassword() && '' !== $account->getEncryptedPassword();
        $data->keepCredentials = AuthType::Password === $account->getAuthType() && $data->hasStoredPassword;

        return $data;
    }

    #[Assert\Callback]
    public function validateName(ExecutionContextInterface $context): void
    {
        $trimmed = trim($this->name);

        if ('' === $trimmed) {
            $context->buildViolation('account.form.error.name_required')
                ->atPath('name')
                ->addViolation();

            return;
        }

        if (mb_strlen($trimmed) > 255) {
            $context->buildViolation('account.form.error.name_too_long')
                ->atPath('name')
                ->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateEmailAddress(ExecutionContextInterface $context): void
    {
        $trimmed = trim($this->emailAddress);

        if ('' === $trimmed) {
            $context->buildViolation('account.form.error.email_required')
                ->atPath('emailAddress')
                ->addViolation();

            return;
        }

        if (\strlen($trimmed) > 320 || false === filter_var($trimmed, \FILTER_VALIDATE_EMAIL)) {
            $context->buildViolation('account.form.error.email_invalid')
                ->atPath('emailAddress')
                ->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateHosts(ExecutionContextInterface $context): void
    {
        $this->validateHost($context, 'imapHost', $this->imapHost, 'account.form.error.imap_host_required');
        $this->validateHost($context, 'smtpHost', $this->smtpHost, 'account.form.error.smtp_host_required');
    }

    #[Assert\Callback]
    public function validateProviderAuthType(ExecutionContextInterface $context): void
    {
        if (AuthType::OAuth2 === $this->authType && (null === $this->provider || !$this->provider->supportsOAuth2())) {
            $context->buildViolation('account.form.error.oauth_provider_unsupported')
                ->atPath('provider')
                ->addViolation();
        }

        if (MailProvider::Outlook === $this->provider && AuthType::Password === $this->authType) {
            $context->buildViolation('account.form.error.outlook_requires_oauth2')
                ->atPath('authType')
                ->addViolation();
        }
    }

    #[Assert\Callback]
    public function validatePassword(ExecutionContextInterface $context): void
    {
        if (AuthType::Password !== $this->authType) {
            return;
        }

        if ($this->keepCredentials && $this->hasStoredPassword) {
            if ('' !== trim($this->password)) {
                $context->buildViolation('account.form.error.password_conflict')
                    ->atPath('password')
                    ->addViolation();
            }

            return;
        }

        if ('' === trim($this->password)) {
            $context->buildViolation('account.form.error.password_required')
                ->atPath('password')
                ->addViolation();
        }
    }

    private function validateHost(ExecutionContextInterface $context, string $path, string $host, string $requiredMessage): void
    {
        $trimmed = trim($host);

        if ('' === $trimmed) {
            $context->buildViolation($requiredMessage)
                ->atPath($path)
                ->addViolation();

            return;
        }

        if (\strlen($trimmed) > 255) {
            $context->buildViolation('account.form.error.host_too_long')
                ->atPath($path)
                ->addViolation();

            return;
        }

        if (1 === preg_match('/[\s\x00-\x1F\x7F]/', $trimmed)) {
            $context->buildViolation('account.form.error.host_invalid')
                ->atPath($path)
                ->addViolation();
        }
    }
}
