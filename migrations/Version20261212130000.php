<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use App\Util\Common;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Identify everything else that had its number in a URL by UUID
 */
final class Version20261212130000 extends AbstractMigration
{
    /**
     * The name of the index is the one that Doctrine gives to it
     */
    private const TABLES = [
        'activity'              => 'UNIQ_AC74095AD17F50A6',
        'conversation'          => 'UNIQ_8A8E26E9D17F50A6',
        'actor_circle'          => 'UNIQ_23F1B6CFD17F50A6',
        'poll'                  => 'UNIQ_84BCFA45D17F50A6',
        'bundle_collection'     => 'UNIQ_210C59C4D17F50A6',
        'attachment_collection' => 'UNIQ_5E5CCC12D17F50A6',
    ];

    public function getDescription(): string
    {
        return 'Add the UUID of activities, conversations, circles, polls and collections';
    }

    /**
     * Each statement has to see the result of the one before, so this doesn't use $schema
     */
    public function up(Schema $schema): void
    {
        $guid     = $this->platform->getGuidTypeDeclarationSQL([]);
        $postgres = $this->platform instanceof PostgreSQLPlatform;
        foreach (self::TABLES as $table => $index) {
            if (!$schema->hasTable($table) || $schema->getTable($table)->hasColumn('uuid')) {
                continue; // From a plugin that isn't in use, or created with it
            }
            $this->connection->executeStatement("ALTER TABLE {$table} ADD uuid {$guid} DEFAULT NULL");
            // Undoing these refers to them by the URL that other servers got, so they have to keep it
            $except = $table === 'activity'
                ? " WHERE NOT (verb IN ('subscribe', 'favourite', 'repeat') AND (source IS NULL OR source <> 'ActivityPub')"
                    . " AND id NOT IN (SELECT object_id FROM activity WHERE verb = 'undo' AND object_type = 'activity'))"
                : '';
            foreach ($this->connection->fetchFirstColumn("SELECT id FROM {$table}{$except}") as $id) {
                $this->connection->update($table, ['uuid' => Common::uuid()], ['id' => $id]);
            }
            if ($table !== 'activity') {
                $this->connection->executeStatement($postgres ? "ALTER TABLE {$table} ALTER uuid SET NOT NULL" : "ALTER TABLE {$table} MODIFY uuid {$guid} NOT NULL");
            }
            $this->connection->executeStatement("CREATE UNIQUE INDEX {$index} ON {$table} (uuid)");
            if ($postgres) {
                $comment = 'what identifies it in URLs' . ($table === 'activity' ? ', null if it is known by its id' : '');
                $this->connection->executeStatement("COMMENT ON COLUMN {$table}.uuid IS '{$comment}'");
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            if ($schema->hasTable($table)) {
                $this->addSql("ALTER TABLE {$table} DROP uuid");
            }
        }
    }
}
