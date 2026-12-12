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

/**
 * OAuth2 Client
 *
 * @package   GNUsocial
 *
 * @author    Hugo Sales <hugo@hsal.es>
 * @copyright 2022 Free Software Foundation, Inc http://www.fsf.org
 * @license   https://www.gnu.org/licenses/agpl.html GNU AGPL v3 or later
 */

namespace Plugin\OAuth2\Entity;

use App\Core\DB;
use App\Core\Entity;
use App\Util\Common;
use DateTime;
use DateTimeInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use Plugin\OAuth2\OAuth2;
use Plugin\OAuth2\Util\Scopes;

class Client extends Entity implements ClientEntityInterface
{
    // {{{ Autocode
    // @codeCoverageIgnoreStart
    private string $id;
    private string $secret;
    private bool $active;
    private bool $plain_pcke;
    private bool $is_confidential;
    private string $redirect_uris;
    private string $grants;
    private string $scopes;
    private string $client_name;
    private ?string $website = null;
    private ?int $actor_id   = null;
    private DateTimeInterface $created;
    private DateTimeInterface $modified;

    public function setId(string $id): self
    {
        $this->id = mb_substr($id, 0, 64);
        return $this;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function setSecret(string $secret): self
    {
        $this->secret = mb_substr($secret, 0, 64);
        return $this;
    }

    public function getSecret(): string
    {
        return $this->secret;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;
        return $this;
    }

    public function getActive(): bool
    {
        return $this->active;
    }

    public function setPlainPcke(bool $plain_pcke): self
    {
        $this->plain_pcke = $plain_pcke;
        return $this;
    }

    public function getPlainPcke(): bool
    {
        return $this->plain_pcke;
    }

    public function setIsConfidential(bool $is_confidential): self
    {
        $this->is_confidential = $is_confidential;
        return $this;
    }

    public function getIsConfidential(): bool
    {
        return $this->is_confidential;
    }

    public function setRedirectUris(string $redirect_uris): self
    {
        $this->redirect_uris = $redirect_uris;
        return $this;
    }

    public function getRedirectUris(): string
    {
        return $this->redirect_uris;
    }

    public function setGrants(string $grants): self
    {
        $this->grants = $grants;
        return $this;
    }

    public function getGrants(): string
    {
        return $this->grants;
    }

    public function setScopes(string $scopes): self
    {
        $this->scopes = $scopes;
        return $this;
    }

    public function getScopes(): string
    {
        return $this->scopes;
    }

    public function setClientName(string $client_name): self
    {
        $this->client_name = mb_substr($client_name, 0, 191);
        return $this;
    }

    public function getClientName(): string
    {
        return $this->client_name;
    }

    public function setWebsite(?string $website): self
    {
        $this->website = $website;
        return $this;
    }

    public function getWebsite(): ?string
    {
        return $this->website;
    }

    public function setActorId(?int $actor_id): self
    {
        $this->actor_id = $actor_id;
        return $this;
    }

    public function getActorId(): ?int
    {
        return $this->actor_id;
    }

    public function setCreated(DateTimeInterface $created): self
    {
        $this->created = $created;
        return $this;
    }

    public function getCreated(): DateTimeInterface
    {
        return $this->created;
    }

    public function setModified(DateTimeInterface $modified): self
    {
        $this->modified = $modified;
        return $this;
    }

    public function getModified(): DateTimeInterface
    {
        return $this->modified;
    }

    // @codeCoverageIgnoreEnd
    // }}} Autocode

    public function getIdentifier(): string
    {
        return $this->getId();
    }

    public function getName(): string
    {
        return $this->getClientName();
    }

    /**
     * Check what an application says about itself
     *
     * @param mixed $redirect_uris list, or text separated by spaces or lines
     *
     * @return null|array{redirect_uris: string, client_name: string, scopes: string, website: ?string} null if $invalid is set
     */
    public static function validate(mixed $client_name, mixed $redirect_uris, mixed $scopes, mixed $website, ?string &$invalid): ?array
    {
        $invalid       = null;
        $redirect_uris = \is_array($redirect_uris) ? array_values($redirect_uris) : preg_split('/\s+/', \is_string($redirect_uris) ? $redirect_uris : '', flags: \PREG_SPLIT_NO_EMPTY);
        if ($redirect_uris === []) {
            $invalid = 'redirect_uris';
        }
        foreach ($redirect_uris as $uri) {
            // Applications may use their own schemes, but not the ones a browser would execute. Fragments are forbidden by RFC 6749
            if (!\is_string($uri) || preg_match('/^([a-z][a-z0-9+.\-]*):[^\s#]+$/iD', $uri, $matches) !== 1 || \in_array(mb_strtolower($matches[1]), ['javascript', 'data', 'vbscript', 'file', 'blob', 'about'])) {
                $invalid = 'redirect_uris';
            }
        }
        if (!\is_string($client_name) || ($client_name = trim($client_name)) === '' || mb_strlen($client_name) > 191) {
            $invalid = 'client_name';
        }
        $scopes = \is_array($scopes) ? $scopes : (\is_string($scopes) ? Scopes::split($scopes) : []);
        if ($scopes === [] || array_filter($scopes, fn (mixed $scope) => !\in_array($scope, Scopes::all(), true)) !== []) {
            $invalid = 'scopes';
        }
        $website = $website ?: null;
        if (!\is_null($website) && (!\is_string($website) || !Common::isValidHttpUrl($website))) {
            $invalid = 'website';
        }
        return \is_null($invalid)
            ? ['client_name' => $client_name, 'redirect_uris' => implode(' ', $redirect_uris), 'scopes' => implode(' ', $scopes), 'website' => $website]
            : null;
    }

    /**
     * @param array<string, mixed> $args see validate
     */
    public static function register(array $args, ?int $actor_id = null): self
    {
        $client = self::create([
            'id'              => bin2hex(random_bytes(32)),
            'secret'          => bin2hex(random_bytes(32)),
            'active'          => true,
            'plain_pcke'      => false,
            'is_confidential' => true,
            'grants'          => 'authorization_code refresh_token client_credentials',
            'actor_id'        => $actor_id,
            ...$args,
        ]);
        DB::persist($client);
        return $client;
    }

    /**
     * Stop it from being used on behalf of someone, or of anyone
     */
    public function revokeTokens(?int $user_id = null): void
    {
        foreach ([AccessToken::class, AuthCode::class] as $type) {
            foreach (DB::findBy($type, ['client_id' => $this->getId(), 'revoked' => false, ...(\is_null($user_id) ? [] : ['user_id' => $user_id])]) as $token) {
                $token->setRevoked(true);
                DB::persist($token);
                if ($token instanceof AccessToken) {
                    foreach (DB::findBy(RefreshToken::class, ['access_token_id' => $token->getId()]) as $refresh_token) {
                        $refresh_token->setRevoked(true);
                        DB::persist($refresh_token);
                    }
                }
            }
        }
    }

    public function ownToken(): ?AccessToken
    {
        return \is_null($this->getActorId())
            ? null
            : DB::findBy(AccessToken::class, ['client_id' => $this->getId(), 'user_id' => $this->getActorId(), 'revoked' => false], order_by: ['created' => 'DESC'], limit: 1)[0] ?? null;
    }

    /**
     * One for whoever manages it to use directly, without having to ask for permission
     */
    public function createOwnToken(): AccessToken
    {
        $token = AccessToken::create([
            'id'           => bin2hex(random_bytes(32)),
            'expiry'       => new DateTime('now + ' . OAuth2::TOKEN_YEARS . ' years'),
            'user_id'      => $this->getActorId(),
            'client_id'    => $this->getId(),
            'token_scopes' => $this->getScopes(),
            'revoked'      => false,
        ]);
        DB::persist($token);
        return $token;
    }

    /**
     * @return string[]
     */
    public function getRedirectUri(): array
    {
        return explode(' ', $this->getRedirectUris());
    }

    public function isConfidential(): bool
    {
        return $this->getIsConfidential();
    }

    public static function schemaDef(): array
    {
        return [
            'name'   => 'oauth2_client',
            'fields' => [
                'id'              => ['type' => 'char', 'length' => 64, 'not null' => true, 'description' => 'client identifier'],
                'secret'          => ['type' => 'char', 'length' => 64, 'not null' => true, 'description' => 'client secret'],
                'active'          => ['type' => 'bool', 'not null' => true, 'description' => 'whether this client is active'],
                'plain_pcke'      => ['type' => 'bool', 'not null' => true, 'description' => 'whether to allow plaintext PKCE'],
                'is_confidential' => ['type' => 'bool', 'not null' => true, 'description' => 'whether this client needs to provide the secret'],
                'redirect_uris'   => ['type' => 'text', 'not null' => true, 'description' => 'application redirect uris, space separated'],
                'grants'          => ['type' => 'text', 'not null' => true, 'description' => 'application grants, space separated'],
                'scopes'          => ['type' => 'text', 'not null' => true, 'description' => 'application scopes, space separated'],
                'client_name'     => ['type' => 'varchar', 'length' => 191, 'not null' => true, 'description' => 'name of the application'],
                'website'         => ['type' => 'text', 'not null' => false, 'description' => 'application homepage - used for source link'],
                'actor_id'        => ['type' => 'int', 'foreign key' => true, 'target' => 'Actor.id', 'multiplicity' => 'many to one', 'description' => 'who manages it, null if it registered itself'],
                'created'         => ['type' => 'datetime', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was created'],
                'modified'        => ['type' => 'timestamp', 'not null' => true, 'default' => 'CURRENT_TIMESTAMP', 'description' => 'date this record was modified'],
            ],
            'primary key' => ['id'],
            'indexes'     => ['oauth2_client_actor_id_idx' => ['actor_id']],
        ];
    }
}
