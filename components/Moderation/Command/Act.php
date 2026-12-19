<?php

declare(strict_types = 1);

// {{{ License
// This file is part of GNU social - https://www.gnu.org/software/social
//
// GNU social is free software: you can redistribute it and/or modify
// it under the terms of the GNU Affero General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// GNU social is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU Affero General Public License for more details.
//
// You should have received a copy of the GNU Affero General Public License
// along with GNU social.  If not, see <http://www.gnu.org/licenses/>.
// }}}

namespace Component\Moderation\Command;

use App\Entity\Actor;
use App\Entity\LocalUser;
use App\Util\Exception\ClientException;
use Component\Moderation\Moderation;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The same as the moderation pages, for when they can't be used, or for many accounts at once
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[AsCommand(name: 'moderation:act', description: 'Silence, suspend or delete accounts, or undo it')]
class Act extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, implode(', ', Moderation::ACTIONS))
            ->addArgument('accounts', InputArgument::REQUIRED | InputArgument::IS_ARRAY, 'Nicknames of ours, or ids')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Why, for the moderation log')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Delete without asking');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io     = new SymfonyStyle($input, $output);
        $action = $input->getArgument('action');
        $actors = [];
        foreach ($input->getArgument('accounts') as $account) {
            $actor = ctype_digit($account) ? Actor::getById((int) $account) : LocalUser::getByNickname($account)?->getActor();
            if (\is_null($actor)) {
                $io->error("No such account: {$account}");
                return Command::FAILURE;
            }
            $actors[] = $actor;
        }
        if ($action === 'delete' && !$input->getOption('force')
                                 && !$io->confirm('Delete ' . implode(', ', array_map(fn (Actor $a) => $a->getNickname(), $actors)) . '? It can\'t be undone', false)) {
            return Command::FAILURE;
        }
        foreach ($actors as $actor) {
            try {
                Moderation::act($action, $actor, null, $input->getOption('reason'));
                $io->success("{$action}: {$actor->getNickname()} ({$actor->getId()})");
            } catch (ClientException $e) {
                $io->error("{$actor->getNickname()}: {$e->getMessage()}");
            }
        }
        return Command::SUCCESS;
    }
}
