<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store reports about accounts, made here or sent by other servers';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($schema->hasTable('report'), 'Nothing to add');
        $table = $schema->createTable('report');
        $table->addColumn('id', 'integer', ['autoincrement' => true]);
        $table->addColumn('reporter_id', 'integer', ['comment' => 'who reported it; for those from other servers, what sent it, usually the server itself']);
        $table->addColumn('target_id', 'integer', ['comment' => 'who it is about']);
        $table->addColumn('note_ids', 'text', ['notnull' => false, 'comment' => 'the notes it is about, separated by commas']);
        $table->addColumn('comment', 'text', ['notnull' => false, 'comment' => 'what the reporter said']);
        $table->addColumn('uri', 'text', ['notnull' => false, 'comment' => 'the id of the Flag, sent or received']);
        $table->addColumn('is_local', 'boolean', ['default' => true, 'comment' => 'whether it was made here']);
        $table->addColumn('forwarded', 'boolean', ['default' => false, 'comment' => 'whether it was sent to the server of who it is about']);
        $table->addColumn('status', 'string', ['length' => 16, 'default' => 'open', 'comment' => 'open or resolved']);
        $table->addColumn('resolved_by', 'integer', ['notnull' => false, 'comment' => 'the moderator who resolved it']);
        $table->addColumn('resolution', 'text', ['notnull' => false, 'comment' => 'what the moderators said about it']);
        $table->addColumn('created', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'date this record was created']);
        $table->addColumn('modified', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'date this record was modified']);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['status', 'id'], 'report_status_idx');
        $table->addIndex(['target_id'], 'report_target_idx');
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('report');
    }
}
