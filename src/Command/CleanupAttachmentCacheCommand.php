<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Attachment\AttachmentCacheCleaner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:cache:cleanup',
    description: 'Remove orphaned attachment files and trim old cached message content',
)]
final class CleanupAttachmentCacheCommand extends Command
{
    public function __construct(
        private readonly AttachmentCacheCleaner $cleaner,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $result = $this->cleaner->cleanup();

        $io->success(\sprintf(
            'Removed %d orphan file(s), evicted %d cached message(s) (%d attachment(s), %d bytes freed).',
            $result->orphanFilesDeleted,
            $result->messagesEvicted,
            $result->attachmentsRemoved,
            $result->bytesFreed,
        ));

        return Command::SUCCESS;
    }
}
