<?php

declare(strict_types=1);

namespace App\Tests\Form;

use App\Entity\Account;
use App\Enum\AuthType;
use App\Enum\MailProvider;
use App\Enum\TlsMode;
use App\Form\AccountFormData;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class AccountFormDataTest extends KernelTestCase
{
    public function testDefaultsUseGmxPresetWithOfficialSmtpHost(): void
    {
        $data = new AccountFormData();

        self::assertSame(MailProvider::Gmx, $data->provider);
        self::assertSame('imap.gmx.net', $data->imapHost);
        self::assertSame(993, $data->imapPort);
        self::assertSame(TlsMode::Implicit, $data->imapTlsMode);
        self::assertSame('mail.gmx.net', $data->smtpHost);
        self::assertSame(587, $data->smtpPort);
        self::assertSame(TlsMode::Starttls, $data->smtpTlsMode);
    }

    public function testValidCreateDataHasNoViolations(): void
    {
        $data = new AccountFormData();
        $data->name = 'Work Mail';
        $data->emailAddress = 'work@example.com';
        $data->password = 'secret-password';

        self::assertCount(0, $this->validator()->validate($data));
    }

    public function testInvalidCreateDataReportsGermanTranslatedErrors(): void
    {
        $data = new AccountFormData();
        $data->name = '';
        $data->emailAddress = 'not-an-email';
        $data->imapHost = 'imap example.com';
        $data->imapPort = 70000;
        $data->smtpHost = '';
        $data->smtpPort = 0;
        $data->password = '';

        $violations = $this->validator()->validate($data);
        $byPath = [];

        foreach ($violations as $violation) {
            $byPath[(string) $violation->getPropertyPath()] = (string) $violation->getMessage();
        }

        self::assertSame('Bitte gib einen Anzeigenamen ein.', $byPath['name'] ?? null);
        self::assertSame('Bitte gib eine gültige E-Mail-Adresse ein.', $byPath['emailAddress'] ?? null);
        self::assertSame('Der Server-Name enthält ungültige Zeichen.', $byPath['imapHost'] ?? null);
        self::assertSame('Der Port muss zwischen 1 und 65535 liegen.', $byPath['imapPort'] ?? null);
        self::assertSame('Bitte gib den SMTP-Server ein.', $byPath['smtpHost'] ?? null);
        self::assertSame('Der Port muss zwischen 1 und 65535 liegen.', $byPath['smtpPort'] ?? null);
        self::assertSame('Bitte gib das Passwort ein.', $byPath['password'] ?? null);
    }

    public function testEditWithKeepCredentialsAllowsEmptyPassword(): void
    {
        $data = new AccountFormData();
        $data->name = 'Work Mail';
        $data->emailAddress = 'work@example.com';
        $data->hasStoredPassword = true;
        $data->keepCredentials = true;
        $data->password = '';

        self::assertCount(0, $this->validator()->validate($data));
    }

    public function testKeepCredentialsWithoutStoredPasswordRequiresPassword(): void
    {
        $data = new AccountFormData();
        $data->name = 'Work Mail';
        $data->emailAddress = 'work@example.com';
        $data->authType = AuthType::Password;
        $data->provider = MailProvider::Gmail;
        $data->keepCredentials = true;
        $data->hasStoredPassword = false;
        $data->password = '';

        $violations = iterator_to_array($this->validator()->validate($data));

        self::assertCount(1, $violations);
        $violation = $violations[0] ?? null;
        self::assertInstanceOf(ConstraintViolationInterface::class, $violation);
        self::assertSame('password', $violation->getPropertyPath());
        self::assertSame('Bitte gib das Passwort ein.', (string) $violation->getMessage());
    }

    public function testEditWithoutKeepCredentialsRequiresPassword(): void
    {
        $data = new AccountFormData();
        $data->name = 'Work Mail';
        $data->emailAddress = 'work@example.com';
        $data->keepCredentials = false;
        $data->password = '   ';

        $violations = iterator_to_array($this->validator()->validate($data));

        self::assertCount(1, $violations);
        $violation = $violations[0] ?? null;
        self::assertInstanceOf(ConstraintViolationInterface::class, $violation);
        self::assertSame('password', $violation->getPropertyPath());
        self::assertSame('Bitte gib das Passwort ein.', (string) $violation->getMessage());
    }

    public function testEditRejectsPasswordWhileKeepCredentialsIsChecked(): void
    {
        $data = new AccountFormData();
        $data->name = 'Work Mail';
        $data->emailAddress = 'work@example.com';
        $data->hasStoredPassword = true;
        $data->keepCredentials = true;
        $data->password = 'new-secret';

        $violations = iterator_to_array($this->validator()->validate($data));

        self::assertCount(1, $violations);
        $violation = $violations[0] ?? null;
        self::assertInstanceOf(ConstraintViolationInterface::class, $violation);
        self::assertSame('password', $violation->getPropertyPath());
        self::assertSame('Entferne das Häkchen „Zugangsdaten unverändert lassen“, um das Passwort zu ändern.', (string) $violation->getMessage());
    }

    public function testWhitespaceOnlyNameIsRejected(): void
    {
        $data = $this->validData();
        $data->name = '   ';

        self::assertSame('Bitte gib einen Anzeigenamen ein.', $this->singleMessage($this->validator()->validate($data), 'name'));
    }

    public function testEmailsRejectedByEntityFilterAreTranslatedFormErrors(): void
    {
        foreach (['a..b@example.com', '.a@example.com', 'a.@example.com'] as $email) {
            $data = $this->validData();
            $data->emailAddress = $email;

            $violations = iterator_to_array($this->validator()->validate($data));

            self::assertCount(1, $violations, $email);
            $violation = $violations[0] ?? null;
            self::assertInstanceOf(ConstraintViolationInterface::class, $violation, $email);
            self::assertSame('emailAddress', $violation->getPropertyPath(), $email);
            self::assertSame('Bitte gib eine gültige E-Mail-Adresse ein.', (string) $violation->getMessage(), $email);
        }
    }

    public function testOAuth2CreateDataIsValidWithoutPassword(): void
    {
        $data = $this->validData();
        $data->authType = AuthType::OAuth2;
        $data->provider = MailProvider::Gmail;
        $data->password = '';

        self::assertCount(0, $this->validator()->validate($data));
    }

    public function testOAuth2RequiresOAuthCapableProvider(): void
    {
        $data = $this->validData();
        $data->authType = AuthType::OAuth2;
        $data->provider = MailProvider::Gmx;
        $data->password = '';

        self::assertSame(
            'OAuth2 wird nur für Gmail und Outlook unterstützt.',
            $this->singleMessage($this->validator()->validate($data), 'provider'),
        );
    }

    public function testOutlookRejectsPasswordAuthentication(): void
    {
        $data = $this->validData();
        $data->authType = AuthType::Password;
        $data->provider = MailProvider::Outlook;

        self::assertSame(
            'Outlook/Microsoft 365 unterstützt nur OAuth2 (kein Passwort/App-Passwort).',
            $this->singleMessage($this->validator()->validate($data), 'authType'),
        );
    }

    public function testFromAccountMapsAuthTypeAndKeepCredentials(): void
    {
        $oauthAccount = new Account(
            name: 'OAuth Mail',
            emailAddress: 'user@gmail.com',
            provider: MailProvider::Gmail,
            imapHost: 'imap.gmail.com',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmail.com',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
            authType: AuthType::OAuth2,
        );

        $data = AccountFormData::fromAccount($oauthAccount);

        self::assertSame(AuthType::OAuth2, $data->authType);
        self::assertFalse($data->keepCredentials);
        self::assertFalse($data->hasStoredPassword);
        self::assertSame(MailProvider::Gmail, $data->provider);
    }

    public function testHostByteLengthLimitMatchesEntity(): void
    {
        $data = $this->validData();
        $data->imapHost = str_repeat('ä', 200);
        $data->smtpHost = str_repeat('ä', 200);

        $violations = iterator_to_array($this->validator()->validate($data));

        self::assertCount(2, $violations);
        self::assertSame('Der Server-Name darf höchstens 255 Zeichen lang sein.', $this->singleMessage($violations, 'imapHost'));
        self::assertSame('Der Server-Name darf höchstens 255 Zeichen lang sein.', $this->singleMessage($violations, 'smtpHost'));
    }

    private function validData(): AccountFormData
    {
        $data = new AccountFormData();
        $data->name = 'Work Mail';
        $data->emailAddress = 'work@example.com';
        $data->password = 'secret-password';

        return $data;
    }

    /**
     * @param iterable<ConstraintViolationInterface> $violations
     */
    private function singleMessage(iterable $violations, string $path): ?string
    {
        foreach ($violations as $violation) {
            if ($violation->getPropertyPath() === $path) {
                return (string) $violation->getMessage();
            }
        }

        return null;
    }

    private function validator(): ValidatorInterface
    {
        self::bootKernel();
        $validator = self::getContainer()->get(ValidatorInterface::class);
        self::assertInstanceOf(ValidatorInterface::class, $validator);

        return $validator;
    }
}
