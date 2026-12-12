<?php

declare(strict_types = 1);

// This file is part of GNU social - https://www.gnu.org/software/social
// Licensed under the GNU AGPL v3 or later

namespace App\Command;

use App\Core\Cache;
use App\Core\DB;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DBALException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Everything that has to be done in the database and with the files of the node, both to install and to upgrade it
 *
 * @codeCoverageIgnore
 */
#[AsCommand(name: 'app:install', description: 'Create the tables and the initial data, or bring them up to date. It can be run again')]
class InstallCommand extends Command
{
    public function __construct(private Connection $connection)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('wait', null, InputOption::VALUE_REQUIRED, 'Seconds to wait for the database to be available', '0')
            ->addOption('check', null, InputOption::VALUE_NONE, 'Only check whether there is something to do, in which case it fails')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'If there are no users, create this one. Asks for the password, or reads it from standard input if not interactive')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'The email address of the operator');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $limit = time() + (int) $input->getOption('wait');
        while (true) {
            try {
                $is_installed = $this->connection->createSchemaManager()->tablesExist(['language', 'local_user']);
                break;
            } catch (DBALException $e) {
                if (time() >= $limit) {
                    $io->error("Can't connect to the database: {$e->getMessage()}");
                    return Command::FAILURE;
                }
                $this->connection->close();
                sleep(2);
            }
        }

        if ($input->getOption('check')) {
            return $is_installed && DB::count('language', []) !== 0 && $this->call('doctrine:migrations:up-to-date', [], $output) === 0
                ? Command::SUCCESS
                : Command::FAILURE;
        }

        // The entities in the cache may be from another version, and those of a new database aren't these
        Cache::clear();

        $commands = $is_installed
            ? [['doctrine:migrations:migrate', ['--allow-no-migration' => true]]]
            // The tables are created as they are now, so the changes of previous versions are already there
            : [['doctrine:schema:create', []], ['doctrine:migrations:sync-metadata-storage', []], ['doctrine:migrations:version', ['--add' => true, '--all' => true]]];
        foreach ($commands as [$name, $arguments]) {
            if ($this->call($name, $arguments, $output) !== 0) {
                return Command::FAILURE;
            }
        }

        if (DB::count('language', []) === 0 && $this->call('app:populate_initial_values', [], $output) !== 0) {
            return Command::FAILURE;
        }

        // Such as the keys for applications
        passthru('cd ' . escapeshellarg(INSTALLDIR) . ' && bin/install_plugins.sh', $status);
        if ($status !== 0) {
            return Command::FAILURE;
        }

        if (!\is_null($operator = $input->getOption('operator')) && DB::count('local_user', []) === 0) {
            $arguments = ['nickname' => $operator, '--create' => $input->getOption('email') ?? '', '--operator' => true];
            if ($this->call('app:user', $arguments, $output, $input->isInteractive()) !== 0) {
                return Command::FAILURE;
            }
        }

        $io->success($is_installed ? 'GNU social is up to date' : 'GNU social is installed');
        return Command::SUCCESS;
    }

    /**
     * @param array<string, bool|string> $arguments
     */
    private function call(string $name, array $arguments, OutputInterface $output, bool $interactive = false): int
    {
        $input = new ArrayInput($arguments);
        $input->setInteractive($interactive);
        return $this->getApplication()->find($name)->run($input, $output);
    }
}
