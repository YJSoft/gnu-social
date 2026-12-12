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

use App\Entity\Actor;
use InvalidArgumentException;
use Plugin\ActivityPub\Entity\ActivitypubRsa;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Signs documents with RsaSignature2017, so that they can be passed on by another server, such as a relay, and those
 * who get them know who they're from.
 *
 * What's signed is the RDF dataset that the JSON-LD document stands for, in its canonical form. This only understands
 * the part of JSON-LD that our own documents use, and refuses anything else. We don't need to understand those of
 * others, as we ask their origin instead
 *
 * @see https://docs.joinmastodon.org/spec/security/#ld
 *
 * @license https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */
#[Exclude]
class LinkedDataSignature
{
    private const VALID_FOR = 2 * 24 * 3600;

    private const XSD = 'http://www.w3.org/2001/XMLSchema#';
    private const RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';

    /**
     * These don't change, and fetching them each time would be a way to change what's signed
     */
    private const CONTEXTS = [
        'https://www.w3.org/ns/activitystreams' => __DIR__ . '/contexts/activitystreams.json',
        'https://w3id.org/security/v1'          => __DIR__ . '/contexts/security.json',
    ];

    /**
     * @var array<string, array|string>
     */
    private array $terms      = [];
    private ?string $language = null;

    /**
     * @var array<int, array{string, string, string}> each with a subject, predicate and object, already serialised
     */
    private array $triples   = [];
    private int $blank_nodes = 0;

    /**
     * @param array<string, mixed> $document
     *
     * @throws InvalidArgumentException if it has something that can't be signed
     *
     * @return array<string, mixed> $document with its signature, and without what has no meaning in its context
     */
    public static function sign(Actor $actor, array $document): array
    {
        unset($document['signature']);
        $security = 'https://w3id.org/security/v1';
        if (!\in_array($security, $context = self::list($document['@context'] ?? []), true)) {
            $document['@context'] = [...$context, $security];
        }
        $processor = new self($document['@context']);
        $document  = $processor->withoutUnknown($document);

        $now     = time();
        $options = [
            'creator' => $actor->getUri() . '#public-key',
            'created' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'expires' => gmdate('Y-m-d\TH:i:s\Z', $now + self::VALID_FOR),
        ];
        openssl_sign(
            self::optionsHash($options) . hash('sha256', $processor->canonicalise($document)),
            $signature,
            ActivitypubRsa::getByActor($actor)->getPrivateKey(),
            \OPENSSL_ALGO_SHA256,
        );
        $document['signature'] = ['type' => 'RsaSignature2017', ...$options, 'signatureValue' => base64_encode($signature)];
        return $document;
    }

    /**
     * @param array{creator: string, created: string, expires: string} $options as defined by https://w3id.org/identity/v1
     */
    private static function optionsHash(array $options): string
    {
        $date  = fn (string $date): string => "\"{$date}\"^^<" . self::XSD . 'dateTime>';
        $lines = [
            '_:c14n0 <http://purl.org/dc/terms/created> ' . $date($options['created']) . " .\n",
            "_:c14n0 <http://purl.org/dc/terms/creator> <{$options['creator']}> .\n",
            '_:c14n0 <https://w3id.org/security#expiration> ' . $date($options['expires']) . " .\n",
        ];
        return hash('sha256', implode('', $lines));
    }

    private function __construct(string|array $context)
    {
        foreach (self::list($context) as $part) {
            if (\is_string($part)) {
                $file = self::CONTEXTS[$part] ?? throw new InvalidArgumentException("Unknown JSON-LD context {$part}.");
                $part = json_decode(file_get_contents($file), true)['@context'];
            }
            foreach ($part as $term => $definition) {
                if ($term === '@language') {
                    $this->language = $definition;
                } elseif ($term !== '@vocab') { // The one ActivityStreams has only makes unknown terms meaningless
                    $this->terms[$term] = $definition;
                }
            }
        }
    }

    private static function list(mixed $value): array
    {
        return \is_array($value) && array_is_list($value) ? $value : [$value];
    }

    /**
     * Whoever verifies this ignores the terms that aren't defined, so don't send what isn't signed
     */
    private function withoutUnknown(array $node): array
    {
        $known = [];
        foreach ($node as $key => $value) {
            if (\is_string($value)) {
                // How these are written in the canonical form changed between versions of the algorithm
                $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', str_replace("\t", '    ', $value));
            }
            if (\is_int($key)) {
                $known[] = \is_array($value) ? $this->withoutUnknown($value) : $value;
            } elseif ($key === '@context') {
                $known[$key] = $value;
            } elseif (!\is_null($value) && $value !== [] && !\is_null($this->property($key))) {
                $is_map      = \is_array($this->terms[$key]) && ($this->terms[$key]['@container'] ?? null) === '@language';
                $known[$key] = \is_array($value)             && !$is_map ? $this->withoutUnknown($value) : $value;
            }
        }
        return $known;
    }

    /**
     * The IRI, or keyword, of a term used as a key
     */
    private function property(string $term): ?string
    {
        if (\array_key_exists($term, $this->terms)) {
            return $this->iri($term);
        }
        return null;
    }

    private function iri(string $value, bool $is_term = true): string
    {
        if ($is_term && \array_key_exists($value, $this->terms)) {
            $definition = $this->terms[$value];
            $id         = \is_array($definition) ? $definition['@id'] : $definition;
            return $id === $value || str_starts_with($id, '@') ? $id : $this->iri($id);
        }
        if (preg_match('%^([a-zA-Z][\w\-]*):(?!//)(.*)$%Ds', $value, $matches) === 1 && \array_key_exists($matches[1], $this->terms)) {
            return $this->iri($matches[1]) . $matches[2];
        }
        return $value;
    }

    /**
     * An IRI as it's written in N-Quads
     */
    private static function node(string $iri): string
    {
        if (preg_match('%^[a-zA-Z][a-zA-Z0-9+.\-]*:[^\x00-\x20<>"{}|^`\\\]+$%D', $iri) !== 1) {
            throw new InvalidArgumentException("Not an absolute IRI: {$iri}");
        }
        return "<{$iri}>";
    }

    private static function literal(string $value, string $suffix): string
    {
        return '"' . strtr($value, ['\\' => '\\\\', '"' => '\"', "\n" => '\n', "\r" => '\r']) . '"' . $suffix;
    }

    /**
     * Add what's said about a node
     *
     * @return string how to refer to it
     */
    private function add(array $node): string
    {
        $id_key  = \array_key_exists('@id', $node) ? '@id' : 'id';
        $subject = \is_string($node[$id_key] ?? null) ? self::node($node[$id_key]) : '_:b' . $this->blank_nodes++;
        foreach ($node as $key => $value) {
            if (\in_array($key, ['@context', 'id', '@id'])) {
                continue;
            }
            $property = $this->property($key) ?? throw new InvalidArgumentException("Unknown term {$key}.");
            if ($property === '@type') {
                foreach (self::list($value) as $type) {
                    $this->triples[] = [$subject, '<' . self::RDF . 'type>', self::node($this->iri($type))];
                }
                continue;
            }
            $definition = $this->terms[$key];
            $container  = \is_array($definition) ? ($definition['@container'] ?? null) : null;
            $type       = \is_array($definition) ? ($definition['@type'] ?? null) : null;
            if ($container === '@language') {
                foreach ($value as $language => $text) {
                    $this->triples[] = [$subject, self::node($property), self::literal($text, "@{$language}")];
                }
                continue;
            }
            if (!\in_array($container, [null, '@set'])) {
                throw new InvalidArgumentException("Unsupported container {$container}.");
            }
            foreach (self::list($value) as $item) {
                $this->triples[] = [$subject, self::node($property), $this->object($item, $type)];
            }
        }
        return $subject;
    }

    private function object(mixed $value, ?string $type): string
    {
        if (\is_array($value)) {
            if (\array_key_exists('@value', $value) || array_is_list($value)) {
                throw new InvalidArgumentException('Unsupported JSON-LD value.');
            }
            return $this->add($value);
        }
        if ($type === '@id' && \is_string($value)) {
            return self::node($this->iri($value, is_term: false));
        }
        $type = \is_null($type) || $type === '@id' ? null : $this->iri($type);
        return match (true) {
            \is_bool($value)    => self::literal($value ? 'true' : 'false', '^^<' . ($type ?? self::XSD . 'boolean') . '>'),
            \is_int($value)     => self::literal((string) $value, '^^<' . ($type ?? self::XSD . 'integer') . '>'),
            !\is_string($value) => throw new InvalidArgumentException('Unsupported JSON-LD value.'),
            !\is_null($type)    => self::literal($value, "^^<{$type}>"),
            default             => self::literal($value, \is_null($this->language) ? '' : "@{$this->language}"),
        };
    }

    /**
     * The canonical N-Quads of a document, according to URDNA2015 (also known as RDFC-1.0)
     */
    private function canonicalise(array $document): string
    {
        $this->triples     = [];
        $this->blank_nodes = 0;
        $this->add($document);
        $triples = [];
        foreach ($this->triples as $triple) {
            $triples[implode(' ', $triple)] = $triple;
        }

        // Blank nodes are told apart by what's said with them. Others in there are just known to exist
        $hashes = [];
        for ($i = 0; $i < $this->blank_nodes; ++$i) {
            $node    = "_:b{$i}";
            $lines   = [];
            $related = false;
            foreach ($triples as [$subject, $predicate, $object]) {
                if ($subject !== $node && $object !== $node) {
                    continue;
                }
                $related = $related || (str_starts_with($subject, '_:') && $subject !== $node) || (str_starts_with($object, '_:') && $object !== $node);
                $mark    = fn (string $term): string => str_starts_with($term, '_:') ? ($term === $node ? '_:a' : '_:z') : $term;
                $lines[] = "{$mark($subject)} {$predicate} {$mark($object)} .\n";
            }
            sort($lines, \SORT_STRING);
            $hashes[hash('sha256', implode('', $lines))][$node] = $related;
        }
        ksort($hashes, \SORT_STRING);

        // First those with something that no other has, and then those which are the same
        $labels = [];
        foreach ([true, false] as $unique) {
            foreach ($hashes as $nodes) {
                if ((\count($nodes) === 1) !== $unique) {
                    continue;
                }
                if (!$unique && \in_array(true, $nodes, true)) {
                    // It'd depend on those related to them, which we have no use for
                    throw new InvalidArgumentException('Too many similar nodes.');
                }
                foreach (array_keys($nodes) as $node) {
                    $labels[$node] = '_:c14n' . \count($labels);
                }
            }
        }

        $lines = [];
        foreach ($triples as [$subject, $predicate, $object]) {
            $lines[] = ($labels[$subject] ?? $subject) . " {$predicate} " . ($labels[$object] ?? $object) . " .\n";
        }
        $lines = array_unique($lines);
        sort($lines, \SORT_STRING);
        return implode('', $lines);
    }
}
