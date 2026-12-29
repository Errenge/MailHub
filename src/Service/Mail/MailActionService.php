<?php

declare(strict_types=1);

namespace App\Service\Mail;

use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\SpecialFolderRole;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Imap\MailboxSessionInterface;
use App\Service\Sync\AccountSyncLock;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Executes explicit mail actions over IMAP and keeps the local cache in sync.
 * Moves prefer UID MOVE; the UIDPLUS fallback uses UID COPY, \Deleted and
 * targeted UID EXPUNGE. Global EXPUNGE is never used.
 */
final readonly class MailActionService
{
    public function __construct(
        private MailboxClientInterface $mailboxClient,
        private EntityManagerInterface $entityManager,
        private FolderRepository $folders,
        private MessageRepository $messages,
        private MessageCleanupService $messageCleanup,
        private AttachmentStorage $attachmentStorage,
        private AccountSyncLock $accountLock,
    ) {
    }

    /**
     * @throws ImapException
     */
    public function setRead(Message $message, bool $read): void
    {
        $this->withAccountLock($message, function () use ($message, $read): void {
            $this->storeFlag($message, '\\Seen', $read);
            $this->updateLocalFlags($message, $read, $message->isFlagged());
        });
    }

    /**
     * @throws ImapException
     */
    public function setFlagged(Message $message, bool $flagged): void
    {
        $this->withAccountLock($message, function () use ($message, $flagged): void {
            $this->storeFlag($message, '\\Flagged', $flagged);
            $this->updateLocalFlags($message, $message->isRead(), $flagged);
        });
    }

    /**
     * Moves the message to another active folder of the same account.
     *
     * @throws ImapException
     */
    public function move(Message $message, Folder $targetFolder): void
    {
        $this->assertValidTarget($message, $targetFolder);

        $this->withAccountLock($message, function () use ($message, $targetFolder): void {
            $newUid = $this->moveRemote($message, $targetFolder->getName());
            $this->updateLocalMessageAfterMove($message, $targetFolder, $newUid);
        });
    }

    /**
     * Deletes a message: moves it to the account trash by default, or removes it
     * permanently via \Deleted + targeted UID EXPUNGE when explicitly requested.
     *
     * @throws ImapException
     */
    public function delete(Message $message, bool $permanent = false): void
    {
        if (!$permanent) {
            if (SpecialFolderRole::Trash === $message->getFolder()->getRole()) {
                throw new ImapOperationException('Message is already in the trash folder.', 'MAIL_ACTION_ALREADY_IN_TRASH');
            }

            $trash = $this->folders->findOneByAccountAndRole($message->getAccount(), SpecialFolderRole::Trash);

            if (null === $trash) {
                throw new ImapOperationException('No trash folder is available for this account.', 'MAIL_ACTION_TRASH_NOT_FOUND');
            }

            $this->move($message, $trash);

            return;
        }

        $this->withAccountLock($message, function () use ($message): void {
            $this->deleteRemotePermanently($message);
            $this->deleteLocalMessage($message);
        });
    }

    /**
     * Serializes actions with background syncs and other actions for the same account.
     *
     * @param callable(): void $operation
     *
     * @throws ImapException
     */
    private function withAccountLock(Message $message, callable $operation): void
    {
        $lock = $this->accountLock->acquire($message->getAccount()->getId()->toRfc4122());

        if (null === $lock) {
            throw new ImapOperationException('Another operation is already running for this account.', 'MAIL_ACTION_ACCOUNT_BUSY');
        }

        try {
            $operation();
        } finally {
            $lock->release();
        }
    }

    /**
     * @throws ImapException
     */
    private function storeFlag(Message $message, string $flag, bool $add): void
    {
        $session = $this->mailboxClient->openSession($message->getAccount());

        try {
            $session->storeFlag($message->getFolder()->getName(), $message->getUid(), $flag, $add);
        } finally {
            $session->close();
        }
    }

    /**
     * @throws ImapException
     */
    private function moveRemote(Message $message, string $targetPath): ?int
    {
        $session = $this->mailboxClient->openSession($message->getAccount());

        try {
            return $this->moveWithSession($session, $message, $targetPath);
        } finally {
            $session->close();
        }
    }

    /**
     * @throws ImapException
     */
    private function moveWithSession(MailboxSessionInterface $session, Message $message, string $targetPath): ?int
    {
        $capabilities = $session->getCapabilities();
        $sourcePath = $message->getFolder()->getName();
        $uid = $message->getUid();

        if (\in_array('MOVE', $capabilities, true)) {
            return $session->moveUid($sourcePath, $uid, $targetPath);
        }

        if (!\in_array('UIDPLUS', $capabilities, true)) {
            throw new ImapOperationException('IMAP server supports neither MOVE nor UIDPLUS.', 'MAIL_ACTION_MOVE_UNSUPPORTED');
        }

        $newUid = $session->copyUid($sourcePath, $uid, $targetPath);
        $session->storeFlag($sourcePath, $uid, '\\Deleted', true);
        $session->uidExpunge($sourcePath, $uid);

        return $newUid;
    }

    /**
     * @throws ImapException
     */
    private function deleteRemotePermanently(Message $message): void
    {
        $session = $this->mailboxClient->openSession($message->getAccount());

        try {
            $capabilities = $session->getCapabilities();

            if (!\in_array('UIDPLUS', $capabilities, true)) {
                throw new ImapOperationException('IMAP server does not support UIDPLUS for permanent deletion.', 'MAIL_ACTION_PERMANENT_DELETE_UNSUPPORTED');
            }

            $sourcePath = $message->getFolder()->getName();
            $uid = $message->getUid();
            $session->storeFlag($sourcePath, $uid, '\\Deleted', true);
            $session->uidExpunge($sourcePath, $uid);
        } finally {
            $session->close();
        }
    }

    private function assertValidTarget(Message $message, Folder $targetFolder): void
    {
        if (!$targetFolder->getAccount()->getId()->equals($message->getAccount()->getId())
            || !$targetFolder->isActive()
            || $targetFolder->getName() === $message->getFolder()->getName()
            || $targetFolder->getId()->equals($message->getFolder()->getId())
        ) {
            throw new ImapOperationException('Invalid target folder for this message.', 'MAIL_ACTION_INVALID_TARGET');
        }
    }

    private function updateLocalFlags(Message $message, bool $isRead, bool $isFlagged): void
    {
        try {
            $this->entityManager->wrapInTransaction(static function () use ($message, $isRead, $isFlagged): void {
                $message->setFlags($isRead, $isFlagged);
            });
        } catch (\Throwable $exception) {
            throw new ImapOperationException('Could not update local message cache.', 'MAIL_ACTION_CACHE_UPDATE_FAILED', $exception);
        }
    }

    private function updateLocalMessageAfterMove(Message $message, Folder $targetFolder, ?int $newUid): void
    {
        $pathsToDelete = [];

        try {
            $this->entityManager->wrapInTransaction(function () use ($message, $targetFolder, $newUid, &$pathsToDelete): void {
                if (null === $newUid) {
                    $pathsToDelete = $this->messageCleanup->removeMessageRows($message);

                    return;
                }

                $existing = $this->messages->findOneByFolderAndUid($targetFolder, $newUid);

                if (null !== $existing && !$existing->getId()->equals($message->getId())) {
                    $pathsToDelete = $this->messageCleanup->removeMessageRows($existing);
                    $this->entityManager->flush();
                }

                $message->moveTo($targetFolder, $newUid);
            });
        } catch (\Throwable $exception) {
            throw new ImapOperationException('Could not update local message cache.', 'MAIL_ACTION_CACHE_UPDATE_FAILED', $exception);
        }

        foreach ($pathsToDelete as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }
    }

    private function deleteLocalMessage(Message $message): void
    {
        $pathsToDelete = [];

        try {
            $this->entityManager->wrapInTransaction(function () use ($message, &$pathsToDelete): void {
                $pathsToDelete = $this->messageCleanup->removeMessageRows($message);
            });
        } catch (\Throwable $exception) {
            throw new ImapOperationException('Could not update local message cache.', 'MAIL_ACTION_CACHE_UPDATE_FAILED', $exception);
        }

        foreach ($pathsToDelete as $storagePath) {
            $this->attachmentStorage->delete($storagePath);
        }
    }
}
