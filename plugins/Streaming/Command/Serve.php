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

namespace Plugin\Streaming\Command;

use App\Core\DB;
use App\Core\Log;
use App\Util\Common;
use Plugin\Streaming\Util\Connection;
use Plugin\Streaming\Util\Hub;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Keeps the connections of everyone that wants to know what's new
 *
 * If something fails, such as the database being restarted, it ends. It has to be run by something that starts it again, and
 * then they connect again. The same happens if it ends up using too much memory
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[AsCommand(name: 'streaming:serve', description: 'Send what is new to the pages and applications that are open')]
class Serve extends Command
{
    private const MEMORY_LIMIT     = 256 * 1024 * 1024;
    private const KEEP_ALIVE       = 20;
    private const REQUEST_DEADLINE = 10;
    /**
     * Without any answer to the previous ones
     */
    private const IDLE_DEADLINE = 90;

    /**
     * @var array<int, Connection>
     */
    private array $connections = [];
    private bool $stop         = false;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $address = Common::config('streaming', 'address');
        $path    = Common::config('streaming', 'socket');
        $server  = @stream_socket_server("tcp://{$address}", $code, $message);
        if ($server === false) {
            throw new RuntimeException("Can't listen in {$address}: {$message}");
        }
        // Since we have the address there's no other one running, so it was left by one that didn't end properly
        if (file_exists($path)) {
            unlink($path);
        }
        $events = stream_socket_server("udg://{$path}", $code, $message, \STREAM_SERVER_BIND);
        if ($events === false) {
            throw new RuntimeException("Can't listen in {$path}: {$message}");
        }
        chmod($path, 0600);
        stream_set_blocking($server, false);
        stream_set_blocking($events, false);

        pcntl_async_signals(true);
        foreach ([\SIGTERM, \SIGINT] as $signal) {
            pcntl_signal($signal, function (): void { $this->stop = true; });
        }
        $output->writeln("Listening in {$address}");

        try {
            $this->loop($server, $events);
            return self::SUCCESS;
        } catch (Throwable $e) {
            Log::critical('Streaming has to start again: ' . $e->getMessage(), ['exception' => $e]);
            return self::FAILURE;
        } finally {
            fclose($events);
            @unlink($path);
            fclose($server);
            foreach ($this->connections as $connection) {
                $connection->end(1001);
                $connection->close();
            }
        }
    }

    /**
     * @param resource $server
     * @param resource $events
     */
    private function loop(mixed $server, mixed $events): void
    {
        $hub        = new Hub();
        $keep_alive = time();
        while (!$this->stop && memory_get_usage() < self::MEMORY_LIMIT) {
            $read  = [$server, $events];
            $write = [];
            foreach ($this->connections as $connection) {
                $read[] = $connection->socket;
                if ($connection->wantsToWrite()) {
                    $write[] = $connection->socket;
                }
            }
            $except = null;
            if (@stream_select($read, $write, $except, 5) === false) {
                continue; // A signal
            }

            foreach ($write as $socket) {
                ($this->connections[(int) $socket] ?? null)?->flush();
            }
            foreach ($read as $socket) {
                if ($socket === $server) {
                    $this->accept($server);
                } elseif ($socket === $events) {
                    while (($event = @stream_socket_recvfrom($events, 65536)) !== false && $event !== '') {
                        $message = json_decode($event, true);
                        if (\is_array($message)) {
                            DB::clear(); // Others change it too
                            $hub->handle($message, $this->connections);
                        }
                    }
                } elseif (isset($this->connections[(int) $socket])) {
                    $this->receive($hub, $this->connections[(int) $socket]);
                }
            }

            if ($keep_alive + self::KEEP_ALIVE <= time()) {
                $keep_alive = time();
                DB::clear();
                DB::getConnection()->executeQuery('SELECT 1'); // Find out if it's gone
                foreach ($this->connections as $connection) {
                    if (!$connection->isReady()) {
                        continue;
                    }
                    if ($connection->isWebSocket() && $connection->last_received + self::IDLE_DEADLINE < time()) {
                        $connection->close();
                    } elseif ($hub->check($connection)) {
                        $connection->keepAlive();
                    } else {
                        $connection->end(1008);
                    }
                }
            }
            foreach ($this->connections as $id => $connection) {
                if (!$connection->closed && !$connection->isReady() && $connection->since + self::REQUEST_DEADLINE < time()) {
                    $connection->close();
                }
                if ($connection->closed) {
                    unset($this->connections[$id]);
                }
            }
        }
    }

    /**
     * @param resource $server
     */
    private function accept(mixed $server): void
    {
        $socket = @stream_socket_accept($server, 0);
        if ($socket === false) {
            return;
        }
        $connection = new Connection($socket);
        if (\count($this->connections) >= Common::config('streaming', 'max_connections')) {
            $connection->refuse(503, 'Too many connections');
            $connection->close();
            return;
        }
        $this->connections[(int) $socket] = $connection;
    }

    private function receive(Hub $hub, Connection $connection): void
    {
        foreach ($connection->read() as $received) {
            if (\is_string($received)) {
                $hub->receive($connection, $received);
                continue;
            }
            [$target, $headers] = $received;
            // The last one is what the web server says, anything before that is only what they say
            $addresses           = explode(',', $headers['x-forwarded-for'] ?? '');
            $connection->address = trim(end($addresses));
            $same                = array_filter($this->connections, fn (Connection $other) => $other->address === $connection->address);
            if ($connection->address !== '' && \count($same) > Common::config('streaming', 'max_connections_per_address')) {
                $connection->refuse(429, 'Too many connections');
                return;
            }
            DB::clear();
            $hub->connect($connection, $target, $headers);
        }
    }
}
