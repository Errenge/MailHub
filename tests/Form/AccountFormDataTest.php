<?php

declare(strict_types=1);

namespace App\Tests\Form;

use App\Form\AccountFormData;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class AccountFormDataTest extends KernelTestCase
{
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
        $data->keepCredentials = true;
        $data->password = '';

        self::assertCount(0, $this->validator()->validate($data));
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
