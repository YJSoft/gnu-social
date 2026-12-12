<?php

declare(strict_types = 1);

/**
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *     http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * @category  Network
 * @package   Nautilus
 *
 * @author    Aaron Parecki <aaron@parecki.com>
 * @author    Diogo Peralta Cordeiro <@diogo.site>
 * @license   http://www.apache.org/licenses/LICENSE-2.0 Apache License 2.0
 *
 * @see      https://github.com/aaronpk/Nautilus/blob/master/app/ActivityPub/HTTPSignature.php
 */

namespace Plugin\ActivityPub\Util;

use App\Entity\Actor;
use DateTime;
use Exception;
use Plugin\ActivityPub\ActivityPub;
use Plugin\ActivityPub\Entity\ActivitypubRsa;

class HTTPSignature
{
    /**
     * Sign a message with an Actor
     *
     * @param Actor       $user        Actor signing
     * @param string      $url         Inbox url
     * @param bool|string $body        Data to sign (optional)
     * @param array       $addlHeaders Additional headers (optional)
     *
     * @throws Exception Attempted to sign something that belongs to an Actor we don't own
     *
     * @return array Headers to be used in request
     */
    public static function sign(Actor $user, string $url, string|bool $body = false, array $addlHeaders = [], string $method = 'post'): array
    {
        $digest = false;
        if ($body) {
            $digest = self::_digest($body);
        }
        $headers           = self::_headersToSign($url, $digest, $method);
        $headers           = array_merge($headers, $addlHeaders);
        $stringToSign      = self::_headersToSigningString($headers);
        $signedHeaders     = implode(' ', array_map('strtolower', array_keys($headers)));
        $actor_private_key = ActivitypubRsa::getByActor($user)->getPrivateKey();
        // Intentionally unhandled exception, we want this to explode if that happens as it would be a bug
        $key = openssl_pkey_get_private($actor_private_key);
        openssl_sign($stringToSign, $signature, $key, \OPENSSL_ALGO_SHA256);
        $signature       = base64_encode($signature);
        $signatureHeader = 'keyId="' . $user->getUri() . '#public-key' . '",headers="' . $signedHeaders . '",algorithm="rsa-sha256",signature="' . $signature . '"';
        unset($headers['(request-target)']);
        $headers['Signature'] = $signatureHeader;

        return $headers;
    }

    /**
     * Sign a message according to RFC 9421, HTTP Message Signatures
     *
     * Not every server understands it, so it's for those that refuse the other
     *
     * @throws Exception Attempted to sign something that belongs to an Actor we don't own
     *
     * @return array Headers to be used in request
     */
    public static function signMessage(Actor $user, string $url, string|bool $body = false, string $method = 'post'): array
    {
        $headers = self::_headersToSign($url, method: $method);
        unset($headers['(request-target)']);
        $covered = ['@method' => mb_strtoupper($method), '@target-uri' => $url];
        if ($body) {
            $headers['Content-Digest']  = 'sha-256=:' . self::_digest($body) . ':';
            $covered['content-digest'] = $headers['Content-Digest'];
        }
        $params = '("' . implode('" "', array_keys($covered)) . '");created=' . time() . ';keyid="' . $user->getUri() . '#public-key"';
        $lines  = array_map(fn (string $name, string $value) => "\"{$name}\": {$value}", array_keys($covered), $covered);
        $key    = openssl_pkey_get_private(ActivitypubRsa::getByActor($user)->getPrivateKey());
        openssl_sign(implode("\n", [...$lines, "\"@signature-params\": {$params}"]), $signature, $key, \OPENSSL_ALGO_SHA256);
        $headers['Signature-Input'] = "sig1={$params}";
        $headers['Signature']       = 'sig1=:' . base64_encode($signature) . ':';
        return $headers;
    }

    /**
     * @param array|string $body array or json string $body
     */
    private static function _digest(array|string $body): string
    {
        if (\is_array($body)) {
            $body = json_encode($body);
        }
        return base64_encode(hash('sha256', $body, true));
    }

    /**
     * Return a canonical array of http headers, ready to be signed.
     *
     * @param string      $uri    uri of destination
     * @param bool|string $digest digest of the request body to add to the `Digest` header (optional)
     * @param string      $method http method (GET, POST, etc) that the request will use.
     *                            This will be used in the `(request-target)` part of the signature.
     *
     * @throws Exception
     *
     * @return array headers to be signed
     */
    protected static function _headersToSign(string $url, string|bool $digest = false, string $method = 'GET'): array
    {
        $date = new DateTime('UTC');

        $parts = parse_url($url);
        $host  = $parts['host'] . (isset($parts['port']) ? ":{$parts['port']}" : '');
        // The query string is a part of the target, servers refuse the signature without it
        $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? "?{$parts['query']}" : '');

        $headers = [
            '(request-target)' => mb_strtolower($method) . ' ' . $target,
            'Date'             => $date->format('D, d M Y H:i:s \G\M\T'),
            'Host'             => $host,
            'Accept'           => 'application/ld+json; profile="https://www.w3.org/ns/activitystreams", application/activity+json, application/json',
            'User-Agent'       => 'GNU social ActivityPub Plugin - v' . ActivityPub::version() . ' - ' . GNUSOCIAL_ENGINE_URL,
            'Content-Type'     => 'application/activity+json',
        ];

        if (mb_strtolower($method) === 'get') {
            unset($headers['Content-Type']); // There's no content
        }

        if ($digest) {
            $headers['Digest'] = 'SHA-256=' . $digest;
        }

        return $headers;
    }

    private static function _headersToSigningString(array $headers): string
    {
        return implode("\n", array_map(fn ($k, $v) => mb_strtolower($k) . ': ' . $v, array_keys($headers), $headers));
    }

    public static function parseSignatureHeader(string $signature): array
    {
        $parts         = explode(',', $signature);
        $signatureData = [];

        foreach ($parts as $part) {
            if (preg_match('/^\s*(\w+)="?([^"]+)"?\s*$/', $part, $match)) {
                $signatureData[$match[1]] = $match[2];
            }
        }

        if (!isset($signatureData['keyId'])) {
            return [
                'error' => 'No keyId was found in the signature header. Found: ' . implode(', ', array_keys($signatureData)),
            ];
        }

        if (!filter_var($signatureData['keyId'], \FILTER_VALIDATE_URL)) {
            return [
                'error' => 'keyId is not a URL: ' . $signatureData['keyId'],
            ];
        }

        if (!isset($signatureData['headers']) || !isset($signatureData['signature'])) {
            return [
                'error' => 'Signature is missing headers or signature parts',
            ];
        }

        return $signatureData;
    }

    public static function verify(string $publicKey, array $signatureData, array $inputHeaders, string $path, string $body): array
    {
        // We need this because the used Request headers fields specified by Signature are in lower case.
        $headersContent = array_change_key_case($inputHeaders, \CASE_LOWER);
        $digest         = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
        $headersToSign  = [];
        foreach (explode(' ', $signatureData['headers']) as $h) {
            if ($h == '(request-target)') {
                $headersToSign[$h] = 'post ' . $path;
            } elseif ($h == '(created)') {
                $headersToSign[$h] = $signatureData['created'];
            } elseif ($h == '(expires)') {
                $headersToSign[$h] = $signatureData['expires'];
            } elseif ($h == 'digest') {
                $headersToSign[$h] = $digest;
            } elseif (\array_key_exists($h, $headersContent)) {
                $headersToSign[$h] = $headersContent[$h];
            }
        }
        $signingString = self::_headersToSigningString($headersToSign);

        $verified = openssl_verify($signingString, base64_decode($signatureData['signature']), $publicKey, \OPENSSL_ALGO_SHA256);

        return [$verified, $signingString];
    }
}
