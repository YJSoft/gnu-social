<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store what moderators decided about accounts, why, and where our accounts are used from';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('actor_moderation')) {
            $table = $schema->createTable('actor_moderation');
            $table->addColumn('actor_id', 'integer', ['comment' => 'who it is about']);
            $table->addColumn('silenced', 'boolean', ['default' => false, 'comment' => 'only those who follow them see what they write']);
            $table->addColumn('suspended', 'boolean', ['default' => false, 'comment' => 'can not log in, and nothing of theirs is shown or accepted']);
            $table->addColumn('deleted', 'boolean', ['default' => false, 'comment' => 'what they had is gone, and so is the account. The name stays taken']);
            $table->addColumn('note', 'text', ['notnull' => false, 'comment' => 'what the moderators know about them']);
            $table->addColumn('created', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'date this record was created']);
            $table->addColumn('modified', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'date this record was modified']);
            $table->setPrimaryKey(['actor_id']);
        }
        if (!$schema->hasTable('actor_ip')) {
            $table = $schema->createTable('actor_ip');
            $table->addColumn('actor_id', 'integer', ['comment' => 'whose it is']);
            $table->addColumn('ip', 'string', ['length' => 45, 'comment' => 'IPv4 or IPv6 address']);
            $table->addColumn('first_use', 'string', ['length' => 16, 'comment' => 'what it was first used for: register, login or use']);
            $table->addColumn('uses', 'integer', ['default' => 1, 'comment' => 'how many times it was seen, at most once every few minutes']);
            $table->addColumn('first_seen', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'when it was first used']);
            $table->addColumn('last_seen', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'when it was last used']);
            $table->setPrimaryKey(['actor_id', 'ip']);
            $table->addIndex(['ip'], 'actor_ip_ip_idx');
        }
        if (!$schema->hasTable('moderation_log')) {
            $table = $schema->createTable('moderation_log');
            $table->addColumn('id', 'integer', ['autoincrement' => true]);
            $table->addColumn('moderator_id', 'integer', ['notnull' => false, 'comment' => 'who did it, null if it was done from the command line']);
            $table->addColumn('target_id', 'integer', ['comment' => 'to whom']);
            $table->addColumn('action', 'string', ['length' => 32, 'comment' => 'silence, unsilence, suspend, unsuspend, delete or note']);
            $table->addColumn('reason', 'text', ['notnull' => false, 'comment' => 'why']);
            $table->addColumn('created', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'date this record was created']);
            $table->setPrimaryKey(['id']);
            $table->addIndex(['target_id', 'created'], 'moderation_log_target_idx');
            $table->addIndex(['created'], 'moderation_log_created_idx');
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['moderation_log', 'actor_ip', 'actor_moderation'] as $table) {
            if ($schema->hasTable($table)) {
                $schema->dropTable($table);
            }
        }
    }
}
