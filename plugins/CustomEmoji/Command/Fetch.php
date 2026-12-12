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

namespace Plugin\CustomEmoji\Command;

use App\Core\DB;
use Exception;
use Plugin\ActivityPub\Util\Explorer;
use Plugin\ActivityPub\Util\Model;
use Plugin\CustomEmoji\Util\Emojis;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Those that arrive with notes and profiles are stored by themselves. This is for what we had from before that
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[AsCommand(name: 'emoji:fetch', description: 'Get the custom emojis that are missing in the notes and profiles of other servers')]
class Fetch extends Command
{
    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many notes to check, starting with the last ones', '1000');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io         = new SymfonyStyle($input, $output);
        $connection = DB::getConnection();
        $pattern    = ':[A-Za-z0-9_+-]+:';
        $rows       = [
            ...$connection->fetchAllAssociative(
                "SELECT p.uri, CONCAT(a.fullname, ' ', a.bio) AS content FROM actor a JOIN activitypub_actor p ON p.actor_id = a.id WHERE a.fullname ~ :pattern OR a.bio ~ :pattern",
                ['pattern' => $pattern],
            ),
            ...$connection->fetchAllAssociative(
                <<<'EOF'
                    SELECT o.object_uri AS uri, n.rendered AS content FROM note n JOIN activitypub_object o ON o.object_id = n.id AND o.object_type = 'note'
                    WHERE NOT n.is_local AND n.rendered ~ :pattern ORDER BY n.id DESC LIMIT :limit
                    EOF,
                ['pattern' => $pattern, 'limit' => (int) $input->getOption('limit')],
            ),
        ];
        $checked = 0;
        foreach ($rows as ['uri' => $uri, 'content' => $content]) {
            $host = Emojis::hostOf($uri);
            preg_match_all('/:([A-Za-z0-9_+-]+)(?=:)/', strip_tags($content), $matches);
            if (array_diff($matches[1], array_map('strval', array_keys(Emojis::find($host, $content)))) === []) {
                continue;
            }
            try {
                $object = Model::jsonToType(Explorer::get($uri)->getContent());
                if ($object->get('id') !== $uri) {
                    throw new Exception('It has another id');
                }
                Emojis::import($host, $object);
                ++$checked;
            } catch (Exception $e) {
                $io->warning("{$uri}: {$e->getMessage()}");
            }
        }
        $io->success("{$checked} notes and profiles were checked");
        return Command::SUCCESS;
    }
}
