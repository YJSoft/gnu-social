<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213020000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store which notifications were seen';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$schema->hasTable('local_user') || $schema->getTable('local_user')->hasColumn('notifications_seen'), 'Nothing to add');
        $schema->getTable('local_user')->addColumn('notifications_seen', 'integer', ['notnull' => false, 'comment' => 'last activity when they looked at their notifications']);
    }

    /**
     * Those from before this existed aren't new
     */
    public function postUp(Schema $schema): void
    {
        $this->connection->executeStatement('UPDATE local_user SET notifications_seen = (SELECT MAX(id) FROM activity)');
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('local_user')->dropColumn('notifications_seen');
    }
}
