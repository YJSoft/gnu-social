<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use App\Util\Common;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Identify actors by UUID, except for the local ones there already are, as other servers know them by their number
 */
final class Version20261212140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the UUID of actors';
    }

    /**
     * Each statement has to see the result of the one before, so this doesn't use $schema
     */
    public function up(Schema $schema): void
    {
        if ($schema->getTable('actor')->hasColumn('uuid')) {
            return;
        }
        $this->connection->executeStatement('ALTER TABLE actor ADD uuid ' . $this->platform->getGuidTypeDeclarationSQL([]) . ' DEFAULT NULL');
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM actor WHERE is_local = ?', [false], [ParameterType::BOOLEAN]) as $id) {
            $this->connection->update('actor', ['uuid' => Common::uuid()], ['id' => $id]);
        }
        $this->connection->executeStatement('CREATE UNIQUE INDEX UNIQ_447556F9D17F50A6 ON actor (uuid)');
        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement("COMMENT ON COLUMN actor.uuid IS 'what identifies it in URLs, null if it is known by its id'");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE actor DROP uuid');
    }
}
