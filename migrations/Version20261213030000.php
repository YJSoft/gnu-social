<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213030000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Let people choose how new notes are shown';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$schema->hasTable('local_user') || $schema->getTable('local_user')->hasColumn('is_feed_live'), 'Nothing to add');
        $schema->getTable('local_user')->addColumn('is_feed_live', 'boolean', ['notnull' => false, 'default' => true, 'comment' => 'whether new notes are shown right away, rather than a button to do so']);
    }

    public function down(Schema $schema): void
    {
        $schema->getTable('local_user')->dropColumn('is_feed_live');
    }
}
