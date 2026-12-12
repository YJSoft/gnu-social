<?php

declare(strict_types = 1);

// This file is part of GNU social - https://www.gnu.org/software/social
// Licensed under the GNU AGPL v3 or later

namespace App\Command;

use App\Util\Common;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/**
 * Show or change the settings in social.local.yaml
 */
#[AsCommand(name: 'app:config', description: 'Show or change a setting')]
class ConfigCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addArgument('section', InputArgument::REQUIRED, 'Such as `site`, or the name of a module')
            ->addArgument('setting', InputArgument::REQUIRED, 'Such as `name`')
            ->addArgument('value', InputArgument::OPTIONAL, 'The new value, as YAML if it isn\'t text. Without it, show the current one');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io      = new SymfonyStyle($input, $output);
        $section = $input->getArgument('section');
        $setting = $input->getArgument('setting');
        $known   = Common::config($section);
        if (!\is_array($known) || !\array_key_exists($setting, $known)) {
            $io->error("There's no setting {$setting} in {$section}");
            return Command::FAILURE;
        }
        if (\is_null($value = $input->getArgument('value'))) {
            $output->writeln(Yaml::dump($known[$setting], inline: 8, indent: 2), OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        }
        try {
            $value = \is_string($known[$setting]) ? $value : Yaml::parse($value);
        } catch (ParseException $e) {
            $io->error("The value isn't valid: {$e->getMessage()}");
            return Command::FAILURE;
        }
        Common::setConfig($section, $setting, $value);
        return Command::SUCCESS;
    }
}
