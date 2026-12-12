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

namespace Plugin\ActivityPub\Util;

use App\Util\Common;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\HttpFoundation\Request;

/**
 * The signature of a request we got, either as in draft-cavage-http-signatures-12, which is what most servers use, or as
 * in RFC 9421 (HTTP Message Signatures)
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[Exclude]
class IncomingSignature
{
    private const MAX_AGE = 12 * 3600;

    /**
     * How far in the future it may be, as clocks differ
     */
    private const CLOCK_SKEW = 3600;

    /**
     * According to structured fields (RFC 8941): a label, the list of what's covered and its parameters
     */
    private const INPUT_REGEX = '/([a-z*][a-z0-9_\-.*]*)=(\(((?:[^()"]|"[^"]*")*)\)((?:;[a-z*][a-z0-9_\-.*]*(?:=(?:"[^"]*"|[^;,\s"]+))?)*))/';

    private function __construct(
        public readonly string $key_id,
        private readonly string $signed,
        private readonly string $signature,
    ) {
    }

    /**
     * @param string $url the one it was sent to, as other servers know it
     *
     * @throws InvalidArgumentException if it doesn't have one that we can rely on
     */
    public static function fromRequest(Request $request, string $url): self
    {
        if (!$request->headers->has('signature')) {
            throw new InvalidArgumentException('Missing Signature header.');
        }
        return $request->headers->has('signature-input') ? self::fromMessage($request, $url) : self::fromDraft($request, $url);
    }

    public function isFrom(string $public_key): bool
    {
        $key = openssl_pkey_get_public($public_key);
        return $key !== false
            && openssl_pkey_get_details($key)['type']                                      === \OPENSSL_KEYTYPE_RSA
            && openssl_verify($this->signed, $this->signature, $key, \OPENSSL_ALGO_SHA256) === 1;
    }

    private static function checkTime(int $created, ?int $expires = null): void
    {
        $now = time();
        if ($created > $now + self::CLOCK_SKEW || $created < $now - self::MAX_AGE || (!\is_null($expires) && $expires < $now - self::CLOCK_SKEW)) {
            throw new InvalidArgumentException('The signature expired or has an invalid date.');
        }
    }

    private static function checkKeyId(?string $key_id): string
    {
        if (\is_null($key_id) || !Common::isValidHttpUrl($key_id)) {
            throw new InvalidArgumentException('keyId is missing or not a URL.');
        }
        return $key_id;
    }

    private static function header(Request $request, string $name): string
    {
        return $request->headers->get($name) ?? throw new InvalidArgumentException("The signature covers {$name}, which is missing.");
    }

    private static function digest(Request $request): string
    {
        return hash('sha256', (string) $request->getContent(), true);
    }

    private static function fromDraft(Request $request, string $url): self
    {
        $data = HTTPSignature::parseSignatureHeader($request->headers->get('signature'));
        if (isset($data['error'])) {
            throw new InvalidArgumentException($data['error']);
        }
        self::checkKeyId($data['keyId']);

        // It has to cover what we rely on, or it could be reused for something else
        $covered = explode(' ', mb_strtolower($data['headers']));
        foreach (['(request-target)', 'host', 'digest'] as $required) {
            if (!\in_array($required, $covered)) {
                throw new InvalidArgumentException("The signature must cover {$required}.");
            }
        }
        $algorithm = $data['algorithm'] ?? 'hs2019';
        if (!\in_array($algorithm, ['rsa-sha256', 'hs2019'])) {
            throw new InvalidArgumentException("Unsupported signature algorithm {$algorithm}.");
        }
        $number  = fn (string $name): ?int => ctype_digit($data[$name] ?? '') ? (int) $data[$name] : null;
        $expires = \in_array('(expires)', $covered) ? $number('expires') : null;
        if (\in_array('date', $covered)) {
            self::checkTime(strtotime(self::header($request, 'date')) ?: 0, $expires);
        } elseif (\in_array('(created)', $covered) && $algorithm === 'hs2019') {
            self::checkTime($number('created') ?? 0, $expires);
        } else {
            throw new InvalidArgumentException('The signature must cover date.');
        }

        $digest = null;
        foreach (explode(',', self::header($request, 'digest')) as $candidate) {
            [$name, $value] = [...explode('=', trim($candidate), 2), ''];
            if (mb_strtolower($name) === 'sha-256') {
                $digest = $value;
            }
        }
        if (\is_null($digest) || !hash_equals(base64_encode(self::digest($request)), $digest)) {
            throw new InvalidArgumentException('The digest is not the one of the content.');
        }

        $path  = parse_url($url, \PHP_URL_PATH);
        $lines = [];
        foreach ($covered as $name) {
            $lines[] = "{$name}: " . match ($name) {
                '(request-target)'       => mb_strtolower($request->getMethod()) . ' ' . $path,
                '(created)', '(expires)' => $data[trim($name, '()')] ?? throw new InvalidArgumentException("The signature covers {$name}, which is missing."),
                default                  => self::header($request, $name),
            };
        }
        return new self($data['keyId'], implode("\n", $lines), base64_decode($data['signature']));
    }

    private static function fromMessage(Request $request, string $url): self
    {
        $join = fn (string $name): string => implode(', ', $request->headers->all($name));
        if (preg_match_all(self::INPUT_REGEX, $join('signature-input'), $inputs, \PREG_SET_ORDER) < 1) {
            throw new InvalidArgumentException('Invalid Signature-Input header.');
        }
        [$label, $raw, $components, $params] = ['', '', '', []];
        // There may be others from proxies, which have nothing to do with who sends it
        foreach ($inputs as [, $label, $raw, $components, $raw_params]) {
            preg_match_all('/;([a-z*][a-z0-9_\-.*]*)(?:=("[^"]*"|[^;]+))?/', $raw_params, $matches, \PREG_SET_ORDER);
            $params = [];
            foreach ($matches as $match) {
                $params[$match[1]] = trim($match[2] ?? '', '"');
            }
            if (isset($params['keyid'])) {
                break;
            }
        }
        $key_id = self::checkKeyId($params['keyid'] ?? null);
        if (!\in_array($params['alg'] ?? 'rsa-v1_5-sha256', ['rsa-v1_5-sha256', 'hs2019'])) {
            throw new InvalidArgumentException("Unsupported signature algorithm {$params['alg']}.");
        }
        if (preg_match('/(?:^|,)\s*' . preg_quote($label, '/') . '=:([A-Za-z0-9+\/=]+):/', $join('signature'), $signature) !== 1) {
            throw new InvalidArgumentException('Invalid Signature header.');
        }
        $number = fn (string $name): ?int => ctype_digit($params[$name] ?? '') ? (int) $params[$name] : null;
        self::checkTime($number('created') ?? 0, $number('expires'));

        $covered = preg_split('/\s+/', $components, flags: \PREG_SPLIT_NO_EMPTY);
        $covers  = fn (string $name): bool => \in_array("\"{$name}\"", $covered);
        if (!$covers('@method') || !($covers('@target-uri') || ($covers('@authority') && ($covers('@path') || $covers('@request-target')))) || !$covers('content-digest')) {
            throw new InvalidArgumentException('The signature must cover @method, @target-uri and content-digest.');
        }
        if (preg_match('/(?:^|,)\s*sha-256=:([A-Za-z0-9+\/=]+):/', self::header($request, 'content-digest'), $digest) !== 1
            || !hash_equals(self::digest($request), base64_decode($digest[1]))) {
            throw new InvalidArgumentException('The digest is not the one of the content.');
        }

        $parts = parse_url($url);
        $lines = [];
        foreach (array_unique($covered) as $component) {
            if (preg_match('/^"(@?[a-z0-9\-]+)"$/D', $component, $matches) !== 1) {
                throw new InvalidArgumentException("Unsupported signature component {$component}."); // Such as a part of the query
            }
            $lines[] = "{$component}: " . match ($name = $matches[1]) {
                '@method'                  => $request->getMethod(),
                '@target-uri'              => $url,
                '@authority'               => mb_strtolower($parts['host'] . (isset($parts['port']) ? ":{$parts['port']}" : '')),
                '@scheme'                  => $parts['scheme'],
                '@request-target', '@path' => $parts['path'],
                '@query'                   => '?',
                default                    => str_starts_with($name, '@') ? throw new InvalidArgumentException("Unsupported signature component {$component}.") : (self::header($request, $name) !== '' ? implode(', ', array_map('trim', $request->headers->all($name))) : ''),
            };
        }
        $lines[] = "\"@signature-params\": {$raw}";
        return new self($key_id, implode("\n", $lines), base64_decode($signature[1]));
    }
}
