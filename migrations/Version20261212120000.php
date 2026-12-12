<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use App\Util\Common;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

/**
 * Identify notes by UUID. Those that already exist keep the URL that other servers know them by
 */
final class Version20261212120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the UUID of notes and remember the one of those that are deleted';
    }

    /**
     * Each statement has to see the result of the one before, so this doesn't use $schema
     */
    public function up(Schema $schema): void
    {
        $this->skipIf($schema->getTable('note')->hasColumn('uuid'), 'This database was created with UUIDs.');

        $guid = $this->platform->getGuidTypeDeclarationSQL([]);
        $this->connection->executeStatement("ALTER TABLE note ADD uuid {$guid} DEFAULT NULL");
        foreach ($this->connection->fetchFirstColumn('SELECT id FROM note') as $id) {
            $this->connection->update('note', ['uuid' => Common::uuid()], ['id' => $id]);
        }
        $this->connection->executeStatement(
            $this->platform instanceof PostgreSQLPlatform
            ? 'ALTER TABLE note ALTER uuid SET NOT NULL'
            : "ALTER TABLE note MODIFY uuid {$guid} NOT NULL",
        );
        $this->connection->executeStatement('CREATE UNIQUE INDEX UNIQ_CFBDFA14D17F50A6 ON note (uuid)');

        $this->connection->executeStatement("CREATE TABLE deleted_note (note_id INT NOT NULL, uuid {$guid} NOT NULL, url TEXT DEFAULT NULL, PRIMARY KEY(note_id))");
        $this->connection->executeStatement('CREATE UNIQUE INDEX UNIQ_9A664701D17F50A6 ON deleted_note (uuid)');
        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->connection->executeStatement("COMMENT ON COLUMN note.uuid IS 'what identifies it outside of the database, as it can not be guessed'");
            $this->connection->executeStatement("COMMENT ON COLUMN deleted_note.note_id IS 'the id it had'");
            $this->connection->executeStatement("COMMENT ON COLUMN deleted_note.uuid IS 'the uuid it had'");
            $this->connection->executeStatement("COMMENT ON COLUMN deleted_note.url IS 'the URL it had, if it was local'");
        }
        // The URLs of the remaining ones say how those of the others were
        $sample = $this->connection->fetchAssociative('SELECT id, url FROM note WHERE is_local = :local AND url IS NOT NULL LIMIT 1', ['local' => true], ['local' => Types::BOOLEAN]);
        $server = Common::config('site', 'server');
        $base   = $sample !== false ? mb_substr($sample['url'], 0, -mb_strlen((string) $sample['id'])) : 'https://' . $server . '/object/note/';
        foreach ($this->connection->fetchFirstColumn("SELECT DISTINCT object_id FROM activity WHERE verb = 'delete' AND object_type = 'note' AND object_id NOT IN (SELECT id FROM note)") as $id) {
            $this->connection->insert('deleted_note', ['note_id' => $id, 'uuid' => Common::uuid(), 'url' => $base . $id]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE deleted_note');
        $this->addSql('ALTER TABLE note DROP uuid');
    }
}
