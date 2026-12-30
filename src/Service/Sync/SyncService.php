<?php

declare(strict_types=1);

namespace App\Service\Sync;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\AccountStatus;
use App\Enum\SpecialFolderRole;
use App\Repository\FolderRepository;
use App\Repository\MessageRepository;
use App\Service\Imap\Exception\ImapException;
use App\Service\Imap\MailboxClientInterface;
use App\Service\Imap\MailboxSessionInterface;
use App\Service\Imap\RemoteAddress;
use App\Service\Imap\RemoteMessageHeader;
use App\Service\Mail\MessageCleanupService;
use App\Service\OAuth\Exception\OAuthReconnectRequiredException;
use Doctrine\ORM\EntityManagerInterface;

final readonly class SyncService
{
    public function __construct(
        private MailboxClientInterface $mailboxClient,
        private EntityManagerInterface $entityManager,
        private FolderRepository $folders,
        private MessageRepository $messages,
        private MessageCleanupService $messageCleanup,
    ) {
    }

    /**
     * @throws ImapException
     */
    public function syncAccount(Account $account): void
    {
        try {
            $session = $this->mailboxClient->openSession($account);

            try {
                $this->syncWithSession($account, $session);
            } finally {
                $session->close();
            }

            $account->setStatus(AccountStatus::Connected);
            $account->setLastSyncError(null);
            $account->setLastSyncedAt(new \DateTimeImmutable());
            $this->entityManager->flush();
        } catch (ImapException $exception) {
            $this->markError($account, $exception->getErrorCode());

            throw $exception;
        } catch (\Throwable $exception) {
            $this->markError($account, 'SYNC_FAILED');

            throw $exception;
        }
    }

    private function syncWithSession(Account $account, MailboxSessionInterface $session): void
    {
        $remoteFolders = $session->listFolders();
        $existingFolders = $this->folders->findByAccount($account);
        $existingByName = [];

        foreach ($existingFolders as $folder) {
            $existingByName[$folder->getName()] = $folder;
        }

        $seenNames = [];

        foreach ($remoteFolders as $remoteFolder) {
            $remotePath = $remoteFolder->path;
            $name = trim($remotePath);

            if ('' === $name) {
                continue;
            }

            $seenNames[$name] = true;
            $role = SpecialFolderRole::detect($remoteFolder->flags, $name);
            $folder = $existingByName[$name] ?? null;

            if (null === $folder) {
                $folder = new Folder($account, $name, $remoteFolder->delimiter, $role);
                $this->entityManager->persist($folder);
                $existingByName[$name] = $folder;
            } else {
                $folder->setDelimiter($remoteFolder->delimiter);
                $folder->setRole($role);
                $folder->setActive(true);
            }

            if ($remoteFolder->hasFlag('\Noselect') || $remoteFolder->hasFlag('\NonExistent')) {
                $folder->setActive(false);
                continue;
            }

            $status = $session->getFolderStatus($remotePath);
            $uidValidityChanged = null !== $folder->getUidValidity() && $folder->getUidValidity() !== $status->uidValidity;

            if ($uidValidityChanged) {
                $this->removeAllMessages($folder);
                $this->entityManager->flush();
            }

            $folder->setUidValidity($status->uidValidity);
            $folder->setUidNext($status->uidNext);
            $folder->setHighestModseq($status->highestModseq);

            $remoteUids = $session->listUids($remotePath);
            $this->syncFolderMessages($account, $folder, $remotePath, $remoteUids, $session);
            $folder->setLastSyncedAt(new \DateTimeImmutable());
            $this->entityManager->flush();
        }

        foreach ($existingFolders as $folder) {
            if (!isset($seenNames[$folder->getName()])) {
                $folder->setActive(false);
            }
        }

        $this->entityManager->flush();
    }

    /**
     * @param list<int> $remoteUids
     */
    private function syncFolderMessages(Account $account, Folder $folder, string $remotePath, array $remoteUids, MailboxSessionInterface $session): void
    {
        $localMessages = $this->messages->findByFolderIndexedByUid($folder);
        $remoteUidSet = array_fill_keys($remoteUids, true);

        foreach ($localMessages as $uid => $message) {
            if (!isset($remoteUidSet[$uid])) {
                $this->messageCleanup->deleteMessage($message);
                unset($localMessages[$uid]);
            }
        }

        $existingUids = array_map('intval', array_keys($localMessages));

        if ([] !== $existingUids) {
            $flagsByUid = $session->fetchFlags($remotePath, $existingUids);

            foreach ($flagsByUid as $uid => $flags) {
                $message = $localMessages[$uid] ?? null;

                if (null === $message) {
                    continue;
                }

                $message->setFlags($this->hasFlag($flags, '\Seen'), $this->hasFlag($flags, '\Flagged'));
            }
        }

        $newUids = array_values(array_diff($remoteUids, $existingUids));

        if ([] === $newUids) {
            return;
        }

        $seenNewUids = [];

        foreach ($session->fetchHeaders($remotePath, $newUids) as $header) {
            if (isset($localMessages[$header->uid]) || isset($seenNewUids[$header->uid])) {
                continue;
            }

            $seenNewUids[$header->uid] = true;
            $this->entityManager->persist($this->createMessage($account, $folder, $header));
        }
    }

    private function createMessage(Account $account, Folder $folder, RemoteMessageHeader $header): Message
    {
        return new Message(
            account: $account,
            folder: $folder,
            uid: $header->uid,
            messageId: $header->messageId,
            subject: $header->subject,
            fromAddresses: $this->addressesToArrays($header->fromAddresses),
            toAddresses: $this->addressesToArrays($header->toAddresses),
            ccAddresses: $this->addressesToArrays($header->ccAddresses),
            replyToAddresses: $this->addressesToArrays($header->replyToAddresses),
            inReplyTo: $header->inReplyTo,
            references: $header->references,
            date: null === $header->date ? null : $header->date->setTimezone(new \DateTimeZone('UTC')),
            size: $header->size,
            hasAttachments: $header->hasAttachments,
            isRead: $header->isRead(),
            isFlagged: $header->isFlagged(),
        );
    }

    private function removeAllMessages(Folder $folder): void
    {
        foreach ($this->messages->findByFolder($folder) as $message) {
            $this->messageCleanup->deleteMessage($message);
        }
    }

    private function markError(Account $account, string $errorCode): void
    {
        $account->setStatus(
            OAuthReconnectRequiredException::ERROR_CODE === $errorCode
                ? AccountStatus::Disconnected
                : AccountStatus::Error,
        );
        $account->setLastSyncError($errorCode);

        try {
            $this->entityManager->flush();
        } catch (\Throwable) {
            // Keep the original sync failure as the propagated exception.
        }
    }

    /**
     * @param list<RemoteAddress> $addresses
     *
     * @return list<array{name: string, email: string}>
     */
    private function addressesToArrays(array $addresses): array
    {
        return array_map(static fn (RemoteAddress $address): array => $address->toArray(), $addresses);
    }

    /**
     * @param list<string> $flags
     */
    private function hasFlag(array $flags, string $flag): bool
    {
        return \in_array(strtolower($flag), array_map(static fn (string $item): string => strtolower($item), $flags), true);
    }
}
