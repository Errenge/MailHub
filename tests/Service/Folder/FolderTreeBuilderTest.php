<?php

declare(strict_types=1);

namespace App\Tests\Service\Folder;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Service\Folder\FolderTreeBuilder;
use App\Service\Folder\FolderTreeNode;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class FolderTreeBuilderTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private FolderTreeBuilder $builder;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->builder = $container->get(FolderTreeBuilder::class);
        $this->connection = $container->get(Connection::class);
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
    }

    protected function tearDown(): void
    {
        $this->connection->executeStatement('DELETE FROM attachment');
        $this->connection->executeStatement('DELETE FROM message');
        $this->connection->executeStatement('DELETE FROM folder');
        $this->connection->executeStatement('DELETE FROM account');
        $this->entityManager->close();
        parent::tearDown();
    }

    public function testBuildsNestedTreeWithUnreadCountsAndIgnoresInactiveFolders(): void
    {
        $account = new Account(
            name: 'Tree Mail',
            emailAddress: 'tree@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $inbox = new Folder($account, 'INBOX', '.', SpecialFolderRole::Inbox);
        $work = new Folder($account, 'INBOX.Arbeit', '.', SpecialFolderRole::Other);
        $private = new Folder($account, 'INBOX.Privat', '.', SpecialFolderRole::Other);
        $archived = new Folder($account, 'INBOX.Alt', '.', SpecialFolderRole::Other);
        $archived->setActive(false);
        $standalone = new Folder($account, 'Eigener Ordner', '.', SpecialFolderRole::Other);
        $this->entityManager->persist($account);
        $this->entityManager->persist($inbox);
        $this->entityManager->persist($work);
        $this->entityManager->persist($private);
        $this->entityManager->persist($archived);
        $this->entityManager->persist($standalone);
        $this->entityManager->persist(new Message($account, $inbox, 1, isRead: false));
        $this->entityManager->persist(new Message($account, $inbox, 2, isRead: true));
        $this->entityManager->persist(new Message($account, $work, 3, isRead: false));
        $this->entityManager->persist(new Message($account, $work, 4, isRead: false));
        $this->entityManager->flush();

        $tree = $this->builder->build($account);

        self::assertCount(2, $tree);
        self::assertSame('Eigener Ordner', $tree[0]->folder->getName());
        self::assertNull($tree[0]->roleLabelKey);
        self::assertSame(0, $tree[0]->unreadCount);
        self::assertSame('INBOX', $tree[1]->folder->getName());

        $inboxNode = $tree[1];
        self::assertInstanceOf(FolderTreeNode::class, $inboxNode);
        self::assertSame('account.folder.role.inbox', $inboxNode->roleLabelKey);
        self::assertSame(1, $inboxNode->unreadCount);
        self::assertCount(2, $inboxNode->children);
        self::assertSame('INBOX.Arbeit', $inboxNode->children[0]->folder->getName());
        self::assertSame('Arbeit', $inboxNode->children[0]->displayName);
        self::assertSame(2, $inboxNode->children[0]->unreadCount);
        self::assertSame('Privat', $inboxNode->children[1]->displayName);
        self::assertSame(0, $inboxNode->children[1]->unreadCount);
    }
}
