<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the tables for ActivityPub relays and quotes';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($schema->hasTable('activitypub_relay'), 'Nothing to add');

        $now   = ['default' => 'CURRENT_TIMESTAMP'];
        $relay = $schema->createTable('activitypub_relay');
        if ($this->platform instanceof PostgreSQLPlatform) {
            $schema->createSequence('activitypub_relay_id_seq');
            $relay->addColumn('id', 'integer');
        } else {
            $relay->addColumn('id', 'integer', ['autoincrement' => true]);
        }
        $relay->addColumn('inbox_url', 'text', ['comment' => 'where the relay gets activities']);
        $relay->addColumn('state', 'string', ['length' => 16, 'default' => 'idle', 'comment' => 'idle, pending, accepted or rejected']);
        $relay->addColumn('follow_uri', 'text', ['notnull' => false, 'comment' => 'URI of the activity with which we asked to use it']);
        $relay->addColumn('actor_id', 'integer', ['notnull' => false, 'comment' => 'who answered']);
        $relay->addColumn('created', 'datetime', [...$now, 'comment' => 'date this record was created']);
        $relay->addColumn('modified', 'datetime', [...$now, 'comment' => 'date this record was modified']);
        $relay->setPrimaryKey(['id']);
        $relay->addUniqueIndex(['inbox_url']);

        $quote = $schema->createTable('activitypub_quote');
        $quote->addColumn('note_id', 'integer', ['comment' => 'the one with the quote']);
        $quote->addColumn('quoted_uri', 'text', ['comment' => 'URI of what is quoted']);
        $quote->addColumn('quoted_id', 'integer', ['notnull' => false, 'comment' => 'the note that is quoted, if we have it. It may have been deleted']);
        $quote->addColumn('authorization_uri', 'text', ['notnull' => false, 'comment' => 'URI of what shows that it was allowed by who is quoted']);
        $quote->addColumn('state', 'string', ['length' => 16, 'default' => 'pending', 'comment' => 'pending, accepted or rejected']);
        $quote->addColumn('rendered', 'text', ['notnull' => false, 'comment' => 'the note without the link for who does not support quotes']);
        $quote->addColumn('created', 'datetime', [...$now, 'comment' => 'date this record was created']);
        $quote->addColumn('modified', 'datetime', [...$now, 'comment' => 'date this record was modified']);
        $quote->setPrimaryKey(['note_id']);
        $quote->addIndex(['quoted_id']);
        $quote->addIndex(['authorization_uri']);

        $authorization = $schema->createTable('activitypub_quote_authorization');
        $authorization->addColumn('uuid', 'guid', ['comment' => 'what identifies it']);
        $authorization->addColumn('note_id', 'integer', ['comment' => 'the note that is quoted']);
        $authorization->addColumn('quoting_uri', 'text', ['comment' => 'URI of the note with the quote']);
        $authorization->addColumn('created', 'datetime', [...$now, 'comment' => 'date this record was created']);
        $authorization->setPrimaryKey(['uuid']);
        $authorization->addIndex(['note_id']);
    }

    public function down(Schema $schema): void
    {
        foreach (['activitypub_relay', 'activitypub_quote', 'activitypub_quote_authorization'] as $table) {
            $schema->dropTable($table);
        }
        if ($this->platform instanceof PostgreSQLPlatform) {
            $schema->dropSequence('activitypub_relay_id_seq');
        }
    }
}
