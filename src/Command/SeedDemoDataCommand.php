<?php

declare(strict_types=1);

namespace App\Command;

use App\Dev\DemoDataSeeder;
use App\Dev\DevAccount;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:demo:seed',
    description: 'Create or refresh local demo data (dev/test only)',
)]
final class SeedDemoDataCommand extends Command
{
    public function __construct(
        private readonly DemoDataSeeder $seeder,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!DevAccount::isAllowedEnvironment($this->environment)) {
            $io->error('Demo data can only be seeded in dev or test environments.');

            return Command::FAILURE;
        }

        $result = $this->seeder->seed();
        $io->success(\sprintf(
            'Seeded %d demo accounts, %d folders, %d messages, %d attachments.',
            $result->accounts,
            $result->folders,
            $result->messages,
            $result->attachments,
        ));

        return Command::SUCCESS;
    }
}
