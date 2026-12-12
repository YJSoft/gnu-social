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

namespace Plugin\Streaming\Util;

use App\Entity\Actor;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Someone that's connected, either with a WebSocket (RFC 6455) or with server-sent events
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[Exclude]
class Connection
{
    private const GUID        = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
    private const MAX_REQUEST = 16384;
    private const MAX_MESSAGE = 4096;
    /**
     * If that much is pending, they aren't reading
     */
    private const MAX_PENDING = 4_194_304;

    private string $input       = '';
    private string $output      = '';
    private ?bool $is_websocket = null;
    /**
     * Once everything pending is sent
     */
    private bool $closing = false;
    public bool $closed   = false;

    public string $address = '';
    public readonly int $since;
    public int $last_received;
    public int $last_checked;

    /**
     * Set once it's known who they are
     */
    public bool $authenticated = false;
    public bool $is_page       = false;
    public ?Actor $actor       = null;
    public ?string $token      = null;
    /**
     * @var string[]
     */
    public array $scopes = [];
    /**
     * @var array<string, array{string, ?string}> names, with the hashtag for those that have one
     */
    public array $streams = [];

    /**
     * @param resource $socket
     */
    public function __construct(public readonly mixed $socket)
    {
        stream_set_blocking($socket, false);
        stream_set_write_buffer($socket, 0);
        $this->since = $this->last_received = $this->last_checked = time();
    }

    public function wantsToWrite(): bool
    {
        return $this->output !== '';
    }

    public function isReady(): bool
    {
        return !\is_null($this->is_websocket) && !$this->closing;
    }

    /**
     * Get what was received
     *
     * @return iterable<array{string, array<string, string>}|string> the request (its path and headers), and then messages
     */
    public function read(): iterable
    {
        $data = @fread($this->socket, 65536);
        if ($data === false || ($data === '' && feof($this->socket))) {
            $this->close();
            return;
        }
        $this->last_received = time();
        if ($this->closing) {
            return;
        }
        $this->input .= $data;
        if (\is_null($this->is_websocket)) {
            $end = strpos($this->input, "\r\n\r\n");
            if ($end === false) {
                if (\strlen($this->input) > self::MAX_REQUEST) {
                    $this->refuse(431, 'Request Header Fields Too Large');
                }
                return;
            }
            $lines       = explode("\r\n", substr($this->input, 0, $end));
            $this->input = substr($this->input, $end + 4);
            if (preg_match('%^GET (/\S*) HTTP/1\.[01]$%D', array_shift($lines), $matches) !== 1) {
                $this->refuse(405, 'Method Not Allowed');
                return;
            }
            $headers = [];
            foreach ($lines as $line) {
                [$name, $value]                   = [...explode(':', $line, 2), ''];
                $headers[strtolower(trim($name))] = trim($value);
            }
            yield [$matches[1], $headers];
        }
        if ($this->is_websocket) {
            yield from $this->readMessages();
        } else {
            $this->input = ''; // They have nothing else to say
        }
    }

    /**
     * @return iterable<string>
     */
    private function readMessages(): iterable
    {
        while (!$this->closing && \strlen($this->input) >= 2) {
            [$first, $second] = [\ord($this->input[0]), \ord($this->input[1])];
            $length           = $second & 0x7F;
            $start            = 2;
            if ($length === 126) {
                if (\strlen($this->input) < 4) {
                    return;
                }
                $length = unpack('n', $this->input, 2)[1];
                $start  = 4;
            }
            if ($length > self::MAX_MESSAGE) { // 127 would be for even longer ones
                $this->end(1009);
                return;
            }
            $opcode = $first & 0x0F;
            // From browsers they always have a mask. What we accept is short, so there's no reason to split it
            if (($second & 0x80) === 0 || ($first & 0xF0) !== 0x80 || !\in_array($opcode, [1, 8, 9, 10])) {
                $this->end(1002);
                return;
            }
            if (\strlen($this->input) < $start + 4 + $length) {
                return;
            }
            $mask        = substr($this->input, $start, 4);
            $payload     = substr($this->input, $start + 4, $length);
            $payload     = $length === 0 ? '' : $payload ^ str_pad('', $length, $mask);
            $this->input = substr($this->input, $start + 4 + $length);
            switch ($opcode) {
                case 1:
                    yield $payload;
                    break;
                case 8:
                    $this->end(1000);
                    break;
                case 9:
                    $this->frame(10, $payload);
                    break;
            }
        }
    }

    private function frame(int $opcode, string $payload): void
    {
        $length = \strlen($payload);
        $this->write(\chr(0x80 | $opcode) . match (true) {
            $length < 126     => \chr($length),
            $length < 0x10000 => \chr(126) . pack('n', $length),
            default           => \chr(127) . pack('J', $length),
        } . $payload);
    }

    private function write(string $data): void
    {
        if ($this->closed || $this->closing) {
            return;
        }
        $this->output .= $data;
        if (\strlen($this->output) > self::MAX_PENDING) {
            $this->close();
            return;
        }
        $this->flush();
    }

    /**
     * Send what's pending, as much as it can be without waiting
     */
    public function flush(): void
    {
        if ($this->closed) {
            return;
        }
        while ($this->output !== '') {
            $written = @fwrite($this->socket, $this->output);
            if ($written === false) {
                $this->close();
                return;
            } elseif ($written === 0) {
                return;
            }
            $this->output = substr($this->output, $written);
        }
        if ($this->closing) {
            $this->close();
        }
    }

    /**
     * Answer to the request
     *
     * @param array<string, string> $headers of the request
     */
    public function accept(array $headers): bool
    {
        if (mb_strtolower($headers['upgrade'] ?? '') === 'websocket') {
            $key = $headers['sec-websocket-key'] ?? '';
            if (($headers['sec-websocket-version'] ?? '') !== '13' || \strlen(base64_decode($key, true) ?: '') !== 16) {
                $this->refuse(400, 'Bad Request');
                return false;
            }
            $protocol = trim(explode(',', $headers['sec-websocket-protocol'] ?? '')[0]);
            $this->write("HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
                . 'Sec-WebSocket-Accept: ' . base64_encode(sha1($key . self::GUID, true)) . "\r\n"
                . (preg_match('/^[\w.\-]+$/D', $protocol) === 1 ? "Sec-WebSocket-Protocol: {$protocol}\r\n" : '')
                . "\r\n");
            $this->is_websocket = true;
        } else {
            $this->write("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nCache-Control: private, no-store\r\n"
                . "Access-Control-Allow-Origin: *\r\nX-Accel-Buffering: no\r\nConnection: close\r\n\r\n:)\n\n");
            $this->is_websocket = false;
        }
        return true;
    }

    public function isWebSocket(): bool
    {
        return $this->is_websocket === true;
    }

    /**
     * Instead of `accept`
     */
    public function refuse(int $status, string $message, string $type = 'application/json'): void
    {
        $body = $type === 'application/json' ? json_encode(['error' => $message]) : $message;
        $this->write("HTTP/1.1 {$status} " . ($status === 200 ? 'OK' : 'Error') . "\r\nContent-Type: {$type}\r\nContent-Length: " . \strlen($body)
            . "\r\nAccess-Control-Allow-Origin: *\r\nCache-Control: no-store\r\nConnection: close\r\n\r\n{$body}");
        $this->finish();
    }

    /**
     * @param string[] $stream names of what it's for
     * @param string   $json   in the API of Mastodon, it's text even when it's inside of something else that's also JSON
     */
    public function send(array $stream, string $event, string $json): void
    {
        if ($this->is_page) {
            $this->frame(1, '{"event":' . json_encode($event) . ',"payload":' . $json . '}');
        } elseif ($this->is_websocket) {
            $this->frame(1, json_encode(['stream' => $stream, 'event' => $event, 'payload' => $json], \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
        } else {
            $this->write("event: {$event}\ndata: {$json}\n\n");
        }
    }

    public function sendError(string $message, int $status): void
    {
        if ($this->is_websocket) {
            $this->frame(1, json_encode(['error' => $message, 'status' => $status]));
        }
    }

    /**
     * What's between us can close connections that aren't used
     */
    public function keepAlive(): void
    {
        if ($this->is_websocket) {
            $this->frame(9, '');
        } else {
            $this->write(":thump\n\n");
        }
    }

    public function end(int $code): void
    {
        if ($this->is_websocket) {
            $this->frame(8, pack('n', $code));
        }
        $this->finish();
    }

    private function finish(): void
    {
        $this->closing = true;
        $this->flush();
    }

    public function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            @fclose($this->socket);
        }
    }
}
