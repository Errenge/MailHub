<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Entity\Account;
use App\Entity\Attachment;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\UuidV7;

final class FolderMessageAttachmentTest extends TestCase
{
    public function testFolderDefaultsAndGetters(): void
    {
        $account = $this->createAccount();
        $createdAt = new \DateTimeImmutable('2026-12-22 09:00:00');
        $folder = new Folder($account, ' INBOX ', '/', SpecialFolderRole::Inbox, $createdAt);

        self::assertInstanceOf(UuidV7::class, $folder->getId());
        self::assertSame($account, $folder->getAccount());
        self::assertSame('INBOX', $folder->getName());
        self::assertSame('/', $folder->getDelimiter());
        self::assertSame(SpecialFolderRole::Inbox, $folder->getRole());
        self::assertNull($folder->getUidValidity());
        self::assertNull($folder->getUidNext());
        self::assertNull($folder->getHighestModseq());
        self::assertTrue($folder->isActive());
        self::assertNull($folder->getLastSyncedAt());
        self::assertSame($createdAt, $folder->getCreatedAt());
    }

    public function testFolderSettersUpdateState(): void
    {
        $folder = new Folder($this->createAccount(), 'INBOX', '/', SpecialFolderRole::Other);
        $syncedAt = new \DateTimeImmutable('2026-12-22 10:00:00');

        $folder->setDelimiter('.');
        $folder->setRole(SpecialFolderRole::Archive);
        $folder->setUidValidity(123);
        $folder->setUidNext(456);
        $folder->setHighestModseq(789);
        $folder->setActive(false);
        $folder->setLastSyncedAt($syncedAt);

        self::assertSame('.', $folder->getDelimiter());
        self::assertSame(SpecialFolderRole::Archive, $folder->getRole());
        self::assertSame(123, $folder->getUidValidity());
        self::assertSame(456, $folder->getUidNext());
        self::assertSame(789, $folder->getHighestModseq());
        self::assertFalse($folder->isActive());
        self::assertSame($syncedAt, $folder->getLastSyncedAt());
    }

    public function testFolderRejectsEmptyName(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Folder($this->createAccount(), '   ', '/', SpecialFolderRole::Other);
    }

    public function testMessageDefaultsGettersAndFlags(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '/', SpecialFolderRole::Inbox);
        $date = new \DateTimeImmutable('2026-12-20 12:00:00');
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: 42,
            messageId: 'message@example.com',
            subject: 'Subject',
            fromAddresses: [['name' => 'Sender', 'email' => 'sender@example.com']],
            toAddresses: [['name' => 'Recipient', 'email' => 'recipient@example.com']],
            ccAddresses: [['name' => 'CC', 'email' => 'cc@example.com']],
            replyToAddresses: [['name' => 'Reply', 'email' => 'reply@example.com']],
            inReplyTo: 'parent@example.com',
            references: ['root@example.com', 'parent@example.com'],
            date: $date,
            size: 2048,
            hasAttachments: true,
            isRead: true,
            isFlagged: false,
        );

        self::assertInstanceOf(UuidV7::class, $message->getId());
        self::assertSame($account, $message->getAccount());
        self::assertSame($folder, $message->getFolder());
        self::assertSame(42, $message->getUid());
        self::assertSame('message@example.com', $message->getMessageId());
        self::assertSame('Subject', $message->getSubject());
        self::assertSame([['name' => 'Sender', 'email' => 'sender@example.com']], $message->getFromAddresses());
        self::assertSame([['name' => 'Recipient', 'email' => 'recipient@example.com']], $message->getToAddresses());
        self::assertSame([['name' => 'CC', 'email' => 'cc@example.com']], $message->getCcAddresses());
        self::assertSame([['name' => 'Reply', 'email' => 'reply@example.com']], $message->getReplyToAddresses());
        self::assertSame('parent@example.com', $message->getInReplyTo());
        self::assertSame(['root@example.com', 'parent@example.com'], $message->getReferences());
        self::assertSame($date, $message->getDate());
        self::assertSame(2048, $message->getSize());
        self::assertTrue($message->hasAttachments());
        self::assertTrue($message->isRead());
        self::assertFalse($message->isFlagged());
        self::assertNull($message->getSnippet());

        $message->setSnippet('Preview');
        $message->setFlags(false, true);

        self::assertSame('Preview', $message->getSnippet());
        self::assertFalse($message->isRead());
        self::assertTrue($message->isFlagged());
    }

    public function testMessageRejectsNonPositiveUid(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '/', SpecialFolderRole::Inbox);

        $this->expectException(\InvalidArgumentException::class);
        new Message($account, $folder, 0);
    }

    public function testMessageMoveToUpdatesFolderAndUid(): void
    {
        $account = $this->createAccount();
        $inbox = new Folder($account, 'INBOX', '/', SpecialFolderRole::Inbox);
        $archive = new Folder($account, 'Archive', '/', SpecialFolderRole::Archive);
        $message = new Message($account, $inbox, 10);

        $message->moveTo($archive, 25);

        self::assertSame($archive, $message->getFolder());
        self::assertSame(25, $message->getUid());
    }

    public function testMessageMoveToRejectsNonPositiveUid(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '/', SpecialFolderRole::Inbox);
        $message = new Message($account, $folder, 10);

        $this->expectException(\InvalidArgumentException::class);
        $message->moveTo($folder, 0);
    }

    public function testMessageMoveToRejectsFolderFromOtherAccount(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '/', SpecialFolderRole::Inbox);
        $message = new Message($account, $folder, 10);
        $otherAccount = new Account(
            name: 'Other Mail',
            emailAddress: 'other@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $otherFolder = new Folder($otherAccount, 'Archive', '/', SpecialFolderRole::Archive);

        $this->expectException(\InvalidArgumentException::class);
        $message->moveTo($otherFolder, 20);
    }

    public function testAttachmentGettersAndStoragePath(): void
    {
        $account = $this->createAccount();
        $folder = new Folder($account, 'INBOX', '/', SpecialFolderRole::Inbox);
        $message = new Message($account, $folder, 1);
        $attachment = new Attachment($message, 'invoice.pdf', 'application/pdf', 4096, 'cid-1', false);

        self::assertInstanceOf(UuidV7::class, $attachment->getId());
        self::assertSame($message, $attachment->getMessage());
        self::assertSame('invoice.pdf', $attachment->getFileName());
        self::assertSame('application/pdf', $attachment->getMimeType());
        self::assertSame(4096, $attachment->getSize());
        self::assertSame('cid-1', $attachment->getContentId());
        self::assertFalse($attachment->isInline());
        self::assertNull($attachment->getStoragePath());

        $attachment->setStoragePath('attachments/random-name.bin');

        self::assertSame('attachments/random-name.bin', $attachment->getStoragePath());
    }

    private function createAccount(): Account
    {
        return new Account(
            name: 'Test Mail',
            emailAddress: 'test@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
    }
}
