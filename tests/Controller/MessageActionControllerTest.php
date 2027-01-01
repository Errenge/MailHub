<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Account;
use App\Entity\Folder;
use App\Entity\Message;
use App\Entity\User;
use App\Enum\MailProvider;
use App\Enum\SpecialFolderRole;
use App\Enum\TlsMode;
use App\Repository\AttachmentRepository;
use App\Repository\MessageRepository;
use App\Service\Attachment\AttachmentStorage;
use App\Service\Imap\Exception\ImapOperationException;
use App\Service\Imap\ImapEngineMailboxClient;
use App\Tests\Support\FakeMailboxClient;
use App\Tests\Support\FakeMailboxSession;
use App\Tests\Support\TwoFactorTestUser;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class MessageActionControllerTest extends WebTestCase
{
    private const array ACTION_SUFFIXES = ['read', 'unread', 'flag', 'unflag', 'move', 'delete'];

    protected function tearDown(): void
    {
        try {
            $container = self::getContainer();
            $attachmentRepository = $container->get(AttachmentRepository::class);
            $storage = $container->get(AttachmentStorage::class);
            self::assertInstanceOf(AttachmentRepository::class, $attachmentRepository);
            self::assertInstanceOf(AttachmentStorage::class, $storage);

            foreach ($attachmentRepository->findAllStoragePaths() as $storagePath) {
                $storage->delete($storagePath);
            }

            $this->cleanupDatabase();
        } catch (\Throwable) {
            // Kernel may already be shut down; database rows are cleaned in the next test's setup.
        }

        parent::tearDown();
    }

    public function testGuestIsRedirectedFromAllMessageActionsToLogin(): void
    {
        $client = self::createClient();

        foreach (self::ACTION_SUFFIXES as $suffix) {
            $client->request('POST', '/messages/01900000-0000-7000-8000-000000000000/'.$suffix, [
                '_csrf_token' => 'irrelevant',
            ]);
            self::assertResponseRedirects();
            self::assertStringContainsString('/login', (string) $client->getResponse()->headers->get('Location'));
        }
    }

    public function testActionsRejectGetRequestsAndInvalidOrMissingCsrfTokens(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $archive = $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $fake = new FakeMailboxClient(session: $session);
        self::getContainer()->set(ImapEngineMailboxClient::class, $fake);

        foreach (self::ACTION_SUFFIXES as $suffix) {
            $client->request('GET', '/messages/'.$messageId.'/'.$suffix);
            self::assertResponseStatusCodeSame(405);
        }

        foreach (self::ACTION_SUFFIXES as $suffix) {
            $client->request('POST', '/messages/'.$messageId.'/'.$suffix, [
                '_csrf_token' => 'invalid-token',
                'folder_id' => $archive->getId()->toRfc4122(),
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        foreach (self::ACTION_SUFFIXES as $suffix) {
            $client->request('POST', '/messages/'.$messageId.'/'.$suffix, [
                'folder_id' => $archive->getId()->toRfc4122(),
            ]);
            self::assertResponseStatusCodeSame(403);
        }

        $readToken = $this->tokenFromFolder($client, $inbox, $message, 'read');
        $client->request('POST', '/messages/'.$messageId.'/delete', [
            '_csrf_token' => $readToken,
            'redirect' => '/folders/'.$inbox->getId()->toRfc4122(),
        ]);
        self::assertResponseStatusCodeSame(403);

        self::assertSame(0, $fake->openSessionCalls);
        self::assertFalse($session->closed);
        $reloaded = $this->messageRepository()->findOneById($messageId);
        self::assertInstanceOf(Message::class, $reloaded);
        self::assertFalse($reloaded->isRead());
        self::assertFalse($reloaded->isFlagged());
        self::assertSame('INBOX', $reloaded->getFolder()->getName());
    }

    public function testUnknownMessageAndFolderActionErrorsAreHandled(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $fake = new FakeMailboxClient(session: $session);
        self::getContainer()->set(ImapEngineMailboxClient::class, $fake);

        $client->request('POST', '/messages/not-a-uuid/read', ['_csrf_token' => 'irrelevant']);
        self::assertResponseStatusCodeSame(404);

        $token = $this->tokenFromFolder($client, $inbox, $message, 'move');
        $client->request('POST', '/messages/'.$messageId.'/move', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
            'folder_id' => '01900000-0000-7000-8000-000000000000',
        ]);

        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString(
            'Die Aktion konnte nicht ausgeführt werden: Der Zielordner ist für diese Nachricht nicht gültig.',
            (string) $crawler->filter('[role="alert"]')->text(),
        );
        self::assertSame(0, $fake->openSessionCalls);
        self::assertSame([], $session->actionCalls);
    }

    public function testMarkReadUnreadAndFlagTogglesUpdateImapCacheAndShowFlash(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $token = $this->tokenFromFolder($client, $inbox, $message, 'read');
        $client->request('POST', '/messages/'.$messageId.'/read', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
        ]);
        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Nachricht als gelesen markiert.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 7, 'flag' => '\\Seen', 'add' => true],
        ], $session->actionCalls);
        self::assertTrue($this->reloadMessage($messageId)->isRead());

        $session->closed = false;
        $session->actionCalls = [];
        $token = $this->tokenFromFolder($client, $inbox, $message, 'unread');
        $client->request('POST', '/messages/'.$messageId.'/unread', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
        ]);
        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Nachricht als ungelesen markiert.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 7, 'flag' => '\\Seen', 'add' => false],
        ], $session->actionCalls);
        self::assertFalse($this->reloadMessage($messageId)->isRead());

        $session->closed = false;
        $session->actionCalls = [];
        $token = $this->tokenFromFolder($client, $inbox, $message, 'flag');
        $client->request('POST', '/messages/'.$messageId.'/flag', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
        ]);
        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Nachricht markiert.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 7, 'flag' => '\\Flagged', 'add' => true],
        ], $session->actionCalls);
        self::assertTrue($this->reloadMessage($messageId)->isFlagged());

        $session->closed = false;
        $session->actionCalls = [];
        $token = $this->tokenFromFolder($client, $inbox, $message, 'unflag');
        $client->request('POST', '/messages/'.$messageId.'/unflag', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
        ]);
        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Markierung entfernt.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'INBOX', 'uid' => 7, 'flag' => '\\Flagged', 'add' => false],
        ], $session->actionCalls);
        self::assertFalse($this->reloadMessage($messageId)->isFlagged());
    }

    public function testMoveMessageUpdatesFolderUidAndShowsFlash(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $archive = $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $archiveId = $archive->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $session->newUid = 42;
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $token = $this->tokenFromFolder($client, $inbox, $message, 'move');
        $client->request('POST', '/messages/'.$messageId.'/move', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
            'folder_id' => $archiveId,
        ]);

        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Nachricht nach „Ablage“ verschoben.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame([
            ['action' => 'move', 'path' => 'INBOX', 'uid' => 7, 'target' => 'Ablage'],
        ], $session->actionCalls);

        $this->entityManager()->clear();
        $reloaded = $this->reloadMessage($messageId);
        self::assertSame('Ablage', $reloaded->getFolder()->getName());
        self::assertSame(42, $reloaded->getUid());
    }

    public function testDeleteMovesToTrashAndPermanentDeleteRequiresTrashConfirmation(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $trash = $this->createFolder($account, 'Trash', SpecialFolderRole::Trash);
        $message = $this->createMessage($account, $inbox, 20);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $trashId = $trash->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $session->newUid = 99;
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $crawler = $client->request('GET', '/folders/'.$inboxId);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Die Nachricht in den Papierkorb verschieben?', (string) $crawler->filter('form[action="/messages/'.$messageId.'/delete"]')->attr('data-confirm'));
        $token = $this->tokenFromFolder($client, $inbox, $message, 'delete');
        $client->request('POST', '/messages/'.$messageId.'/delete', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
        ]);

        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Nachricht in den Papierkorb verschoben.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame([
            ['action' => 'move', 'path' => 'INBOX', 'uid' => 20, 'target' => 'Trash'],
        ], $session->actionCalls);

        $reloaded = $this->reloadMessage($messageId);
        self::assertSame('Trash', $reloaded->getFolder()->getName());
        self::assertFalse($reloaded->isRead());

        $crawler = $client->request('GET', '/folders/'.$trashId);
        $form = $crawler->filter('form[action="/messages/'.$messageId.'/delete"]');
        self::assertCount(1, $form);
        self::assertSame('1', $form->filter('input[name="permanent"]')->attr('value'));
        self::assertStringContainsString('Die Nachricht endgültig löschen?', (string) $form->attr('data-confirm'));
        self::assertStringContainsString('Endgültig löschen', (string) $form->filter('button[type="submit"]')->text());

        $session->closed = false;
        $session->actionCalls = [];
        $session->capabilities = ['IMAP4rev1', 'UIDPLUS'];
        $token = $this->tokenFromFolder($client, $trash, $reloaded, 'delete');
        $client->request('POST', '/messages/'.$messageId.'/delete', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$trashId,
            'permanent' => '1',
        ]);

        self::assertResponseRedirects('/folders/'.$trashId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Nachricht endgültig gelöscht.', (string) $crawler->filter('[role="status"]')->text());
        self::assertSame([
            ['action' => 'storeFlag', 'path' => 'Trash', 'uid' => 99, 'flag' => '\\Deleted', 'add' => true],
            ['action' => 'uidExpunge', 'path' => 'Trash', 'uid' => 99],
        ], $session->actionCalls);
        $this->entityManager()->clear();
        self::assertNull($this->messageRepository()->findOneById($messageId));
    }

    public function testPermanentDeleteFromDetailRedirectsToFolderInsteadOfDeletedMessage(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $trash = $this->createFolder($account, 'Trash', SpecialFolderRole::Trash);
        $message = $this->createMessage($account, $trash, 21);
        $message->setBodyContent('Body', null);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $trashId = $trash->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $session->capabilities = ['IMAP4rev1', 'UIDPLUS'];
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $crawler = $client->request('GET', '/messages/'.$messageId);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/messages/'.$messageId.'/delete"]');
        self::assertCount(1, $form);
        self::assertSame('1', $form->filter('input[name="permanent"]')->attr('value'));
        $token = (string) $form->filter('input[name="_csrf_token"]')->attr('value');

        $client->request('POST', '/messages/'.$messageId.'/delete', [
            '_csrf_token' => $token,
            'redirect' => '/messages/'.$messageId,
            'permanent' => '1',
        ]);

        self::assertResponseRedirects('/folders/'.$trashId);
        $this->entityManager()->clear();
        self::assertNull($this->messageRepository()->findOneById($messageId));
    }

    public function testActionFailureShowsFriendlyErrorWithoutRawServerDetails(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $session->actionFailure = new ImapOperationException('raw server secret response', 'IMAP_FLAG_UPDATE_FAILED');
        $session->failAction = 'storeFlag';
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $token = $this->tokenFromFolder($client, $inbox, $message, 'read');
        $client->request('POST', '/messages/'.$messageId.'/read', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
        ]);

        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        $alert = (string) $crawler->filter('[role="alert"]')->text();
        self::assertStringContainsString(
            'Die Aktion konnte nicht ausgeführt werden: Die Nachrichtenmarkierung konnte auf dem Mailserver nicht geändert werden.',
            $alert,
        );
        self::assertStringNotContainsString('raw server secret', $alert);
        self::assertFalse($this->reloadMessage($messageId)->isRead());
    }

    public function testExternalAndProtocolRelativeRedirectsAreRejected(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));

        $cases = [
            ['action' => 'read', 'redirect' => 'https://evil.example/phishing'],
            ['action' => 'unread', 'redirect' => '//evil.example/phishing'],
            ['action' => 'read', 'redirect' => '/%2f%2fevil.example/phishing'],
            ['action' => 'unread', 'redirect' => '/%5cevil.example/phishing'],
            ['action' => 'read', 'redirect' => '/%0d%0aLocation:%20https://evil.example'],
        ];

        foreach ($cases as $case) {
            $token = $this->tokenFromFolder($client, $inbox, $message, $case['action']);
            $client->request('POST', '/messages/'.$messageId.'/'.$case['action'], [
                '_csrf_token' => $token,
                'redirect' => $case['redirect'],
            ]);
            self::assertResponseRedirects('/folders/'.$inboxId);
        }
    }

    public function testRedirectPreservesEncodedBackslashInQueryString(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        self::getContainer()->set(ImapEngineMailboxClient::class, new FakeMailboxClient(session: $session));
        $target = '/search?q=C%3A%5Cfoo&page=1';

        $token = $this->tokenFromFolder($client, $inbox, $message, 'read');
        $client->request('POST', '/messages/'.$messageId.'/read', [
            '_csrf_token' => $token,
            'redirect' => $target,
        ]);

        self::assertResponseRedirects($target);
        self::assertTrue($this->reloadMessage($messageId)->isRead());
    }

    public function testMailActionsAreRateLimited(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $message = $this->createMessage($account, $inbox, 7);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $fake = new FakeMailboxClient(session: $session);
        self::getContainer()->set(ImapEngineMailboxClient::class, $fake);
        $limiter = self::getContainer()->get('limiter.mail_actions');
        self::assertInstanceOf(RateLimiterFactory::class, $limiter);
        $limiter->create('mail-actions:admin@example.com')->consume(30);
        $token = $this->tokenFromFolder($client, $inbox, $message, 'read');

        $client->request('POST', '/messages/'.$messageId.'/read', [
            '_csrf_token' => $token,
            'redirect' => '/folders/'.$inboxId,
        ]);

        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString(
            'Zu viele Aktionen. Bitte versuche es in einer Minute erneut.',
            (string) $crawler->filter('[role="alert"]')->text(),
        );
        self::assertSame(0, $fake->openSessionCalls);
        self::assertFalse($this->reloadMessage($messageId)->isRead());
    }

    public function testPermanentDeleteOutsideTrashIsRejectedEvenWithPermanentToken(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $trash = $this->createFolder($account, 'Trash', SpecialFolderRole::Trash);
        $message = $this->createMessage($account, $trash, 21);
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $session = new FakeMailboxSession();
        $session->newUid = 22;
        $session->capabilities = ['IMAP4rev1', 'MOVE', 'UIDPLUS'];
        $fake = new FakeMailboxClient(session: $session);
        self::getContainer()->set(ImapEngineMailboxClient::class, $fake);

        $permanentToken = $this->tokenFromFolder($client, $trash, $message, 'delete');
        $moveToken = $this->tokenFromFolder($client, $trash, $message, 'move');
        $client->request('POST', '/messages/'.$messageId.'/move', [
            '_csrf_token' => $moveToken,
            'redirect' => '/folders/'.$inboxId,
            'folder_id' => $inboxId,
        ]);
        self::assertResponseRedirects('/folders/'.$inboxId);
        $callsBefore = \count($session->actionCalls);

        $client->request('POST', '/messages/'.$messageId.'/delete', [
            '_csrf_token' => $permanentToken,
            'redirect' => '/folders/'.$inboxId,
            'permanent' => '1',
        ]);

        self::assertResponseRedirects('/folders/'.$inboxId);
        $crawler = $client->followRedirect();
        self::assertStringContainsString(
            'Endgültiges Löschen ist nur im Papierkorb möglich.',
            (string) $crawler->filter('[role="alert"]')->text(),
        );
        self::assertCount($callsBefore, $session->actionCalls);
        $reloaded = $this->reloadMessage($messageId);
        self::assertSame('INBOX', $reloaded->getFolder()->getName());
    }

    public function testInboxDetailAndSearchRenderActionFormsWithDestinations(): void
    {
        $client = $this->createAuthenticatedClient();
        $account = $this->createAccount();
        $inbox = $this->createFolder($account, 'INBOX', SpecialFolderRole::Inbox);
        $archive = $this->createFolder($account, 'Ablage', SpecialFolderRole::Other);
        $trash = $this->createFolder($account, 'Trash', SpecialFolderRole::Trash);
        $inactive = $this->createFolder($account, 'Versteckt', SpecialFolderRole::Other, active: false);
        $message = $this->createMessage($account, $inbox, 7, 'Aktionsnachricht');
        $message->setSnippet('Snippet mit Aktionsnachricht');
        $message->setBodyContent('Body', null);
        $trashMessage = $this->createMessage($account, $trash, 8, 'Papierkorb-Nachricht');
        $this->entityManager()->flush();
        $messageId = $message->getId()->toRfc4122();
        $inboxId = $inbox->getId()->toRfc4122();
        $archiveId = $archive->getId()->toRfc4122();
        $trashId = $trash->getId()->toRfc4122();
        $trashMessageId = $trashMessage->getId()->toRfc4122();

        $crawler = $client->request('GET', '/');
        self::assertResponseIsSuccessful();
        $group = $crawler->filter('div[role="group"]');
        self::assertCount(1, $group);
        self::assertSame('Aktionen für „Aktionsnachricht“', $group->attr('aria-label'));
        self::assertSame(
            'Als gelesen markieren: Aktionsnachricht',
            $group->filter('form[action="/messages/'.$messageId.'/read"] button[type="submit"]')->attr('aria-label'),
        );
        self::assertCount(1, $group->filter('form[method="post"][action="/messages/'.$messageId.'/read"]'));
        self::assertCount(1, $group->filter('form[method="post"][action="/messages/'.$messageId.'/flag"]'));
        self::assertCount(1, $group->filter('form[method="post"][action="/messages/'.$messageId.'/move"]'));
        self::assertCount(1, $group->filter('form[method="post"][action="/messages/'.$messageId.'/delete"]'));
        self::assertCount(1, $group->filter('form[action="/messages/'.$messageId.'/read"] button.h-8'));
        self::assertCount(1, $group->filter('select.h-8'));
        self::assertCount(1, $group->filter('.flex-nowrap.overflow-x-auto'));
        self::assertCount(0, $group->filter('a[href^="/messages/'.$messageId.'/"]'));
        $moveSelect = $group->filter('select[name="folder_id"]');
        self::assertSame($archiveId, $moveSelect->filter('option[value="'.$archiveId.'"]')->attr('value'));
        self::assertCount(0, $moveSelect->filter('option[value="'.$trashId.'"]'));
        self::assertCount(0, $moveSelect->filter('option[value="'.$inboxId.'"]'));
        self::assertCount(0, $moveSelect->filter('option[value="'.$inactive->getId()->toRfc4122().'"]'));
        self::assertStringContainsString('Die Nachricht in den Papierkorb verschieben?', (string) $group->filter('form[action="/messages/'.$messageId.'/delete"]')->attr('data-confirm'));
        self::assertCount(1, $group->filter('form[action="/messages/'.$messageId.'/delete"] dialog'));

        $crawler = $client->request('GET', '/messages/'.$messageId);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('article form[action="/messages/'.$messageId.'/read"]'));
        self::assertCount(1, $crawler->filter('article form[action="/messages/'.$messageId.'/delete"] dialog'));

        $crawler = $client->request('GET', '/folders/'.$trashId);
        self::assertResponseIsSuccessful();
        $deleteForm = $crawler->filter('form[action="/messages/'.$trashMessageId.'/delete"]');
        self::assertCount(1, $deleteForm);
        self::assertSame('1', $deleteForm->filter('input[name="permanent"]')->attr('value'));
        self::assertStringContainsString('Die Nachricht endgültig löschen?', (string) $deleteForm->attr('data-confirm'));

        $crawler = $client->request('GET', '/search?q=Aktionsnachricht');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('main form[action="/messages/'.$messageId.'/read"]'));
        self::assertCount(1, $crawler->filter('main form[action="/messages/'.$messageId.'/delete"]'));
    }

    private function createAuthenticatedClient(): KernelBrowser
    {
        $client = self::createClient();
        $client->disableReboot();
        $this->cleanupDatabase();
        $entityManager = $this->entityManager();
        $user = TwoFactorTestUser::enable(new User('admin@example.com', 'unused'));
        $entityManager->persist($user);
        $entityManager->flush();
        $client->loginUser($user);

        return $client;
    }

    private function createAccount(): Account
    {
        $account = new Account(
            name: 'Work Mail',
            emailAddress: 'work@example.com',
            provider: MailProvider::Gmx,
            imapHost: 'imap.gmx.net',
            imapPort: 993,
            imapTlsMode: TlsMode::Implicit,
            smtpHost: 'smtp.gmx.net',
            smtpPort: 587,
            smtpTlsMode: TlsMode::Starttls,
        );
        $this->entityManager()->persist($account);

        return $account;
    }

    private function createFolder(Account $account, string $name, SpecialFolderRole $role, bool $active = true): Folder
    {
        $folder = new Folder($account, $name, '.', $role);
        $folder->setActive($active);
        $this->entityManager()->persist($folder);

        return $folder;
    }

    private function createMessage(Account $account, Folder $folder, int $uid, string $subject = 'Testnachricht'): Message
    {
        $message = new Message(
            account: $account,
            folder: $folder,
            uid: $uid,
            messageId: \sprintf('message-%d@example.com', $uid),
            subject: $subject,
            fromAddresses: [['name' => 'Sender', 'email' => 'sender@example.com']],
            toAddresses: [['name' => 'Empfänger', 'email' => 'recipient@example.com']],
            date: new \DateTimeImmutable('2026-12-29 10:00:00'),
        );
        $this->entityManager()->persist($message);

        return $message;
    }

    private function tokenFromFolder(KernelBrowser $client, Folder $folder, Message $message, string $action): string
    {
        $crawler = $client->request('GET', '/folders/'.$folder->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[action="/messages/'.$message->getId()->toRfc4122().'/'.$action.'"]');
        self::assertGreaterThanOrEqual(1, $form->count());
        $token = $form->first()->filter('input[name="_csrf_token"]')->attr('value');
        self::assertIsString($token);

        return $token;
    }

    private function reloadMessage(string $messageId): Message
    {
        $this->entityManager()->clear();
        $message = $this->messageRepository()->findOneById($messageId);
        self::assertInstanceOf(Message::class, $message);

        return $message;
    }

    private function entityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    private function messageRepository(): MessageRepository
    {
        $repository = self::getContainer()->get(MessageRepository::class);
        self::assertInstanceOf(MessageRepository::class, $repository);

        return $repository;
    }

    private function cleanupDatabase(): void
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement('DELETE FROM attachment');
        $connection->executeStatement('DELETE FROM message');
        $connection->executeStatement('DELETE FROM folder');
        $connection->executeStatement('DELETE FROM account');
        $connection->executeStatement('DELETE FROM app_user');
        $rateLimiterPool = self::getContainer()->get('cache.rate_limiter');
        self::assertInstanceOf(CacheItemPoolInterface::class, $rateLimiterPool);
        $rateLimiterPool->clear();
    }
}
