<?php

declare(strict_types = 1);

// This file is part of GNU social - https://www.gnu.org/software/social
// Licensed under the GNU AGPL v3 or later

namespace App\Command;

use App\Core\ActorLocalRoles;
use App\Core\DB;
use App\Core\Event;
use App\Entity\Actor;
use App\Entity\Feed;
use App\Entity\LocalUser;
use App\Util\Common;
use App\Util\Nickname;
use Component\Language\Entity\ActorLanguage;
use Component\Language\Entity\Language;
use Component\Subscription\Entity\ActorSubscription;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Create a local user, or change the password or operator role of an existing one.
 * This is the way to recover an account if sending emails is not enabled.
 */
#[AsCommand(name: 'app:user', description: 'Create a local user, set their password or their operator role')]
class UserCommand extends Command
{
    public function __construct(private UserPasswordHasherInterface $hasher)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('nickname', InputArgument::REQUIRED)
            ->addOption('create', null, InputOption::VALUE_REQUIRED, 'Create the user, with this email address')
            ->addOption('password', null, InputOption::VALUE_NONE, 'Set the password (asked for, or read from standard input if not interactive)')
            ->addOption('approve', null, InputOption::VALUE_NONE, 'Allow the user to participate (post, favourite, ...). Accepts an actor ID too, for remote users')
            ->addOption('silence', null, InputOption::VALUE_NONE, 'Opposite of --approve')
            ->addOption('operator', null, InputOption::VALUE_NONE, 'Make the user an operator')
            ->addOption('no-operator', null, InputOption::VALUE_NONE, 'Remove the operator and moderator roles');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io       = new SymfonyStyle($input, $output);
        $nickname = $input->getArgument('nickname');
        $email    = $input->getOption('create');
        $user     = DB::findOneBy('local_user', ['nickname' => $nickname], return_null: true);

        $approve = $input->getOption('approve');
        if ($approve || $input->getOption('silence')) {
            $actor = DB::findOneBy('actor', ['id' => $user?->getId() ?? (int) $nickname], return_null: true);
            if (\is_null($actor)) {
                $io->error("No such user: {$nickname}");
                return Command::FAILURE;
            }
            $actor->setRoles($approve ? $actor->getRoles() | ActorLocalRoles::PARTICIPANT : $actor->getRoles() & ~ActorLocalRoles::PARTICIPANT);
            DB::flush();
            \App\Core\Cache::delete(Actor::cacheKeys($actor->getId())['id']);
            $io->success("{$actor->getNickname()}: done");
            return Command::SUCCESS;
        }

        if (\is_null($email) && \is_null($user)) {
            $io->error("No such local user: {$nickname}");
            return Command::FAILURE;
        }
        if (!\is_null($email) && !\is_null($user)) {
            $io->error("{$nickname} already exists");
            return Command::FAILURE;
        }

        $password = null;
        if ($input->getOption('password') || !\is_null($email)) {
            $password = $input->isInteractive() ? $io->askHidden('Password') : rtrim((string) fgets(\STDIN), "\r\n");
            if (mb_strlen((string) $password) < Common::config('password', 'min_length')) {
                $io->error('Password is too short');
                return Command::FAILURE;
            }
        }

        if (!\is_null($email)) {
            $nickname = Nickname::normalize($nickname, check_already_used: true, which: Nickname::CHECK_LOCAL_USER, check_is_allowed: false);
            $actor    = Actor::create([
                'nickname' => $nickname,
                'is_local' => true,
                'type'     => Actor::PERSON,
                'roles'    => ActorLocalRoles::PARTICIPANT | ActorLocalRoles::VISITOR,
            ]);
            $user = LocalUser::create(['nickname' => $nickname, 'outgoing_email' => $email, 'incoming_email' => $email]);
            $user->setPassword($this->hasher->hashPassword($user, $password));
            $user->setIsEmailVerified(true);
            DB::persistWithSameId($actor, $user, static function (int $id) use ($user) {
                DB::persist(ActorSubscription::create(['subscriber_id' => $id, 'subscribed_id' => $id]));
                Feed::createDefaultFeeds($id, $user);
                DB::persist(ActorLanguage::create([
                    'actor_id'    => $id,
                    'language_id' => Language::getByLocale(Common::config('site', 'language'))->getId(),
                    'ordering'    => 1,
                ]));
            });
            Event::handle('SuccessfulLocalUserRegistration', [$actor, $user]);
        } else {
            $actor = DB::findOneBy('actor', ['id' => $user->getId()]);
            if (!\is_null($password)) {
                $user->setPassword($this->hasher->hashPassword($user, $password));
            }
        }

        $privileged = ActorLocalRoles::OPERATOR | ActorLocalRoles::MODERATOR;
        if ($input->getOption('operator')) {
            $actor->setRoles($actor->getRoles() | $privileged);
        } elseif ($input->getOption('no-operator')) {
            $actor->setRoles($actor->getRoles() & ~$privileged);
        }
        DB::flush();
        \App\Core\Cache::delete(Actor::cacheKeys($actor->getId())['id']);

        $io->success("{$nickname}: done");
        return Command::SUCCESS;
    }
}
