<?php

declare(strict_types=1);

namespace App\Dev;

use App\Entity\Account;
use App\Entity\Attachment;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\AccountStatus;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\AccountRepository;
use App\Service\Account\AccountService;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Crypto\EncryptionService;
use App\Service\Mail\MessageHtmlSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Seeds local demo accounts, folders, messages, cached bodies and attachments.
 * Only usable in dev/test; never touches non-demo accounts.
 */
final readonly class DemoDataSeeder
{
    public const array DEMO_EMAILS = [
        'demo.gmx@mailhub.test',
        'demo.firma@mailhub.test',
        'demo.fehler@mailhub.test',
    ];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private AccountRepository $accounts,
        private AccountService $accountService,
        private EncryptionService $encryption,
        private AttachmentStorage $attachmentStorage,
        private MessageHtmlSanitizer $htmlSanitizer,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function seed(): DemoSeedResult
    {
        if (!DevAccount::isAllowedEnvironment($this->environment)) {
            throw new \LogicException('Demo data can only be seeded in dev or test environments.');
        }

        foreach (self::DEMO_EMAILS as $email) {
            $existing = $this->accounts->findOneBy(['emailAddress' => $email]);

            if (null === $existing) {
                continue;
            }

            $accountId = $existing->getId()->toRfc4122();
            $this->entityManager->clear();
            $freshAccount = $this->accounts->findOneById($accountId);

            if (null !== $freshAccount) {
                $this->accountService->delete($freshAccount);
            }
        }

        $this->entityManager->clear();

        $now = new \DateTimeImmutable();
        $folders = 0;
        $messages = 0;
        $attachments = 0;

        $gmx = $this->createAccount(
            'Demo GMX',
            'demo.gmx@mailhub.test',
            AccountStatus::Connected,
            $now->modify('-5 minutes'),
        );
        $gmxInbox = $this->createFolder($gmx, 'INBOX', SpecialFolderRole::Inbox);
        $gmxWork = $this->createFolder($gmx, 'INBOX.Arbeit', SpecialFolderRole::Other);
        $gmxSent = $this->createFolder($gmx, 'Sent', SpecialFolderRole::Sent);
        $gmxTrash = $this->createFolder($gmx, 'Trash', SpecialFolderRole::Trash);
        $gmxSpam = $this->createFolder($gmx, 'Spam', SpecialFolderRole::Spam);
        $folders += 5;

        $this->addMessage(
            $gmx,
            $gmxInbox,
            101,
            'Anna Müller',
            'anna.mueller@example.test',
            'Willkommen bei MailHub',
            'Schön, dass du da bist – hier findest du deine Demo-Nachrichten.',
            "Hallo,\n\nschön, dass du MailHub ausprobierst. Diese Nachricht ist eine Demo und liegt bereits lokal im Cache.\n\nViele Grüße\nAnna Müller",
            '<p>Hallo,</p><p>schön, dass du <strong>MailHub</strong> ausprobierst. Diese Nachricht ist eine Demo und liegt bereits lokal im Cache.</p><ul><li>Unified Inbox testen</li><li>Ordner und Filter ausprobieren</li><li>Anhang herunterladen</li></ul><p><a href="https://example.com">Mehr erfahren</a></p>',
            $now->modify('-1 hour'),
            isRead: false,
            attachments: [
                ['name' => 'Demo_Rechnung.pdf', 'mime' => 'application/pdf', 'content' => "%PDF-1.4\n% Demo-Anhang für MailHub\n"],
            ],
        );
        ++$messages;
        ++$attachments;

        $this->addMessage(
            $gmx,
            $gmxInbox,
            102,
            'GMX Team',
            'service@gmx.example.test',
            'Ihre Rechnung für Dezember',
            'Ihre monatliche Abrechnung steht bereit.',
            "Guten Tag,\n\nIhre Rechnung für Dezember steht in Ihrem Kundenbereich bereit.\n\nMit freundlichen Grüßen\nGMX Team",
            '<p>Guten Tag,</p><p>Ihre Rechnung für Dezember steht in Ihrem Kundenbereich bereit.</p>',
            $now->modify('-1 day'),
            isRead: true,
        );
        ++$messages;

        $this->addMessage(
            $gmx,
            $gmxInbox,
            103,
            'Versandhandel',
            'versand@shop.example.test',
            'Bestellung versandt',
            'Deine Bestellung ist unterwegs.',
            "Hallo,\n\ndeine Bestellung wurde heute versandt.\n\nViele Grüße\nVersandhandel",
            '<p>Hallo,</p><p>deine Bestellung wurde heute versandt.</p>',
            $now->modify('-2 days'),
            isRead: false,
        );
        ++$messages;

        $this->addMessage(
            $gmx,
            $gmxWork,
            104,
            'Projektleitung',
            'projekt@firma.example.test',
            'Projektstatus KW 52',
            'Kurzer Überblick über den aktuellen Stand.',
            "Hallo,\n\nanbei der aktuelle Projektstatus für KW 52.\n\nViele Grüße",
            '<p>Hallo,</p><p>anbei der aktuelle <em>Projektstatus</em> für KW 52.</p>',
            $now->modify('-5 hours'),
            isRead: false,
        );
        ++$messages;

        $this->addMessage(
            $gmx,
            $gmxWork,
            105,
            'Personalabteilung',
            'hr@firma.example.test',
            'Urlaubsplanung 2027',
            'Bitte trage deine Wünsche bis Ende Januar ein.',
            "Hallo,\n\nbitte trage deine Urlaubswünsche für 2027 bis Ende Januar ein.\n\nViele Grüße\nPersonalabteilung",
            '<p>Hallo,</p><p>bitte trage deine Urlaubswünsche für 2027 bis Ende Januar ein.</p>',
            $now->modify('-3 days'),
            isRead: true,
        );
        ++$messages;

        $this->addMessage(
            $gmx,
            $gmxSent,
            106,
            'Demo GMX',
            'demo.gmx@mailhub.test',
            'Re: Projektstatus KW 52',
            'Danke für den Überblick.',
            "Hallo,\n\ndanke für den Überblick.\n\nViele Grüße",
            '<p>Hallo,</p><p>danke für den Überblick.</p>',
            $now->modify('-4 hours'),
            isRead: true,
            toName: 'Projektleitung',
            toEmail: 'projekt@firma.example.test',
        );
        ++$messages;

        $this->addMessage(
            $gmx,
            $gmxSpam,
            107,
            'Gewinnspiel',
            'gewinnspiel@spam.example.test',
            'Sie haben gewonnen!',
            'Jetzt Preis sichern.',
            "Herzlichen Glückwunsch!\n\nDu hast angeblich gewonnen.",
            '<p>Herzlichen Glückwunsch!</p><p>Du hast angeblich gewonnen.</p>',
            $now->modify('-1 day'),
            isRead: false,
        );
        ++$messages;

        $firm = $this->createAccount(
            'Demo Firma',
            'demo.firma@mailhub.test',
            AccountStatus::Connected,
            $now->modify('-12 minutes'),
        );
        $firmInbox = $this->createFolder($firm, 'INBOX', SpecialFolderRole::Inbox);
        $firmProjects = $this->createFolder($firm, 'Projekte', SpecialFolderRole::Other);
        $firmSent = $this->createFolder($firm, 'Sent', SpecialFolderRole::Sent);
        $this->createFolder($firm, 'Trash', SpecialFolderRole::Trash);
        $folders += 4;

        $this->addMessage(
            $firm,
            $firmInbox,
            201,
            'Kunde GmbH',
            'einkauf@kunde.example.test',
            'Angebot 2027',
            'Anbei das aktualisierte Angebot.',
            "Guten Tag,\n\nanbei erhalten Sie das aktualisierte Angebot für 2027.\n\nMit freundlichen Grüßen\nKunde GmbH",
            '<p>Guten Tag,</p><p>anbei erhalten Sie das aktualisierte <strong>Angebot für 2027</strong>.</p>',
            $now->modify('-2 hours'),
            isRead: false,
            isFlagged: true,
            attachments: [
                ['name' => 'Angebot.txt', 'mime' => 'text/plain', 'content' => "Demo-Angebot 2027\nPosition 1: Beispiel\n"],
            ],
        );
        ++$messages;
        ++$attachments;

        $this->addMessage(
            $firm,
            $firmInbox,
            202,
            'Support',
            'support@dienstleister.example.test',
            'Ticket geschlossen',
            'Dein Ticket wurde erfolgreich bearbeitet.',
            "Hallo,\n\ndein Ticket wurde erfolgreich bearbeitet und geschlossen.\n\nViele Grüße\nSupport",
            '<p>Hallo,</p><p>dein Ticket wurde erfolgreich bearbeitet und geschlossen.</p>',
            $now->modify('-4 days'),
            isRead: true,
        );
        ++$messages;

        $this->addMessage(
            $firm,
            $firmProjects,
            203,
            'Team',
            'team@firma.example.test',
            'Projektplan aktualisiert',
            'Der Projektplan wurde überarbeitet.',
            "Hallo,\n\nder Projektplan wurde überarbeitet.\n\nViele Grüße\nTeam",
            '<p>Hallo,</p><p>der Projektplan wurde überarbeitet.</p>',
            $now->modify('-6 hours'),
            isRead: false,
        );
        ++$messages;

        $this->addMessage(
            $firm,
            $firmSent,
            204,
            'Demo Firma',
            'demo.firma@mailhub.test',
            'AW: Angebot 2027',
            'Vielen Dank, wir prüfen das Angebot.',
            "Guten Tag,\n\nvielen Dank, wir prüfen das Angebot.\n\nMit freundlichen Grüßen",
            '<p>Guten Tag,</p><p>vielen Dank, wir prüfen das Angebot.</p>',
            $now->modify('-1 hour'),
            isRead: true,
            toName: 'Kunde GmbH',
            toEmail: 'einkauf@kunde.example.test',
        );
        ++$messages;

        $this->createAccount(
            'Demo Fehler',
            'demo.fehler@mailhub.test',
            AccountStatus::Error,
            null,
            'IMAP_AUTHENTICATION_FAILED',
        );

        $this->entityManager->flush();

        return new DemoSeedResult(
            accounts: 3,
            folders: $folders,
            messages: $messages,
            attachments: $attachments,
        );
    }

    private function createAccount(
        string $name,
        string $email,
        AccountStatus $status,
        ?\DateTimeImmutable $lastSyncedAt,
        ?string $lastSyncError = null,
    ): Account {
        $account = new Account(
            name: $name,
            emailAddress: $email,
            provider: MailProvider::Custom,
            imapHost: 'imap.demo.invalid',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.demo.invalid',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $account->setEncryptedPassword($this->encryption->encrypt('demo-only-not-a-real-password'));
        $account->setStatus($status);
        $account->setLastSyncedAt($lastSyncedAt);
        $account->setLastSyncError($lastSyncError);
        $this->entityManager->persist($account);

        return $account;
    }

    private function createFolder(Account $account, string $name, SpecialFolderRole $role): Folder
    {
        $folder = new Folder($account, $name, '.', $role);
        $this->entityManager->persist($folder);

        return $folder;
    }

    /**
     * @param list<array{name: string, mime: string, content: string}> $attachments
     */
    private function addMessage(
        Account $account,
        Folder $folder,
        int $uid,
        string $fromName,
        string $fromEmail,
        string $subject,
        string $snippet,
        string $bodyText,
        string $bodyHtml,
        \DateTimeImmutable $date,
        bool $isRead,
        bool $isFlagged = false,
        string $toName = '',
        string $toEmail = '',
        array $attachments = [],
    ): Message {
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: $uid,
            subject: $subject,
            fromAddresses: [['name' => $fromName, 'email' => $fromEmail]],
            toAddresses: [[
                'name' => '' !== $toName ? $toName : $account->getName(),
                'email' => '' !== $toEmail ? $toEmail : $account->getEmailAddress(),
            ]],
            date: $date,
            size: \strlen($bodyText),
            hasAttachments: [] !== $attachments,
            isRead: $isRead,
            isFlagged: $isFlagged,
        );
        $message->setSnippet($snippet);
        $message->setBodyContent($bodyText, $this->htmlSanitizer->sanitize($bodyHtml), new \DateTimeImmutable());
        $this->entityManager->persist($message);

        foreach ($attachments as $attachmentData) {
            $storagePath = $this->attachmentStorage->store($attachmentData['content']);
            $attachment = new Attachment(
                message: $message,
                fileName: $attachmentData['name'],
                mimeType: $attachmentData['mime'],
                size: \strlen($attachmentData['content']),
            );
            $attachment->setStoragePath($storagePath);
            $this->entityManager->persist($attachment);
        }

        return $message;
    }
}
