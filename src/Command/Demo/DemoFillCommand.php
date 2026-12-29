<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Command\Demo;

use Doctrine\DBAL\Connection;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\When;

#[AsCommand(
    name: 'app:demo:fill',
    description: 'Fill a local database with demo studies',
)]
#[When(env: 'dev')]
#[When(env: 'test')]
final class DemoFillCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
        private readonly DemoClock $clock,
        private readonly DemoApi $api,
        private readonly DemoReferences $references,
        private readonly DemoJobs $jobs,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
        #[Autowire('%kernel.environment%')]
        private readonly string $environment,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('folder', null, InputOption::VALUE_REQUIRED, 'Folder of stories, bundles and accounts', null)
            ->addOption('only', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Story name to fill');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $started = hrtime(true);
        try {
            $hostParam = $this->connection->getParams()['host'] ?? '';
            $host = is_string($hostParam) ? $hostParam : '';
            $mailerEnv = $_ENV['MAILER_DSN'] ?? $_SERVER['MAILER_DSN'] ?? getenv('MAILER_DSN');
            $mailer = is_string($mailerEnv) ? $mailerEnv : '';
            $folder = $input->getOption('folder');
            $folder = is_string($folder) && $folder !== '' ? $folder : $this->projectDir . '/db/demo';
            $accounts = $this->readAccounts($folder);
            $adminEmail = $accounts['admin'];

            $demoUsers = $this->countOf($this->connection->fetchOne(
                "SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.tpfwb.test'",
            ));
            $plainUsers = $this->countOf($this->connection->fetchOne(
                'SELECT COUNT(*) FROM users WHERE is_system = 0 AND email = ?',
                [$adminEmail],
            ));
            $otherUsers = $this->countOf($this->connection->fetchOne(
                'SELECT COUNT(*) FROM users WHERE is_system = 0',
            ));
            if ($this->environment === 'test') {
                $usersForGuard = $demoUsers;
            } elseif ($plainUsers === 1 && $otherUsers === 1) {
                $usersForGuard = 1;
            } else {
                $usersForGuard = max($otherUsers, 2);
            }
            $dataTables = $this->countOf($this->connection->fetchOne('SELECT COUNT(*) FROM data_tables'));
            $actions = $this->countOf($this->connection->fetchOne('SELECT COUNT(*) FROM actions'));
            $refusal = DemoGuard::refusal($host, $mailer, $usersForGuard, $dataTables, $actions, $this->environment);
            if ($refusal !== null) {
                $output->writeln($refusal);

                return Command::FAILURE;
            }

            $only = $input->getOption('only');
            $onlyNames = is_array($only) ? array_values(array_filter($only, 'is_string')) : [];
            $stories = $this->loadStories($folder, $onlyNames);
            $now = \DateTimeImmutable::createFromInterface(Clock::get()->now())->setTimezone(new \DateTimeZone('UTC'));
            $timeline = new DemoTimeline($this->api, $this->references, $folder);
            $moments = $timeline->moments($stories, $now);

            $perDay = [];
            $before = $this->api->requests();
            foreach ($moments as $moment) {
                $this->jobs->runUntil($moment->at);
                $this->clock->moveTo($moment->at);
                $moment->run->__invoke();
                $day = $moment->at->format('Y-m-d');
                $perDay[$day] = ($perDay[$day] ?? 0) + ($this->api->requests() - $before);
                $before = $this->api->requests();
            }
            $this->jobs->runUntil($now);

            ksort($perDay);
            foreach ($perDay as $day => $count) {
                $output->writeln(sprintf('%s  %d requests', $day, $count));
            }
            $seconds = (int) round((hrtime(true) - $started) / 1e9);
            $output->writeln(sprintf(
                'Done: %d people, %d requests, %d s.',
                $timeline->peopleCreated(),
                $this->api->requests(),
                $seconds,
            ));

            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $output->writeln($e->getMessage());

            return Command::FAILURE;
        } finally {
            $this->clock->back();
        }
    }

    private function countOf(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * @return array{admin: string}
     */
    private function readAccounts(string $folder): array
    {
        $path = $folder . '/accounts.json';
        $raw = is_file($path) ? file_get_contents($path) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $email = is_array($decoded) && is_array($decoded['admin'] ?? null) && is_string($decoded['admin']['email'] ?? null)
            ? $decoded['admin']['email']
            : 'admin@demo.tpfwb.test';

        return ['admin' => $email];
    }

    /**
     * @param list<string> $onlyNames
     *
     * @return list<DemoStory>
     */
    private function loadStories(string $folder, array $onlyNames): array
    {
        $dir = $folder . '/stories';
        if (!is_dir($dir)) {
            return [];
        }
        $files = glob($dir . '/*.json') ?: [];
        sort($files);
        $stories = [];
        foreach ($files as $file) {
            $story = DemoStory::fromFile($file);
            if ($onlyNames !== [] && !in_array($story->name(), $onlyNames, true)) {
                continue;
            }
            $stories[] = $story;
        }

        return $stories;
    }
}
