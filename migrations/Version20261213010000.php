<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213010000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store who manages each OAuth2 application';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$schema->hasTable('oauth2_client') || $schema->getTable('oauth2_client')->hasColumn('actor_id'), 'Nothing to add');
        $table = $schema->getTable('oauth2_client');
        $table->addColumn('actor_id', 'integer', ['notnull' => false, 'comment' => 'who manages it, null if it registered itself']);
        $table->addIndex(['actor_id']);
    }

    public function down(Schema $schema): void
    {
        $table = $schema->getTable('oauth2_client');
        foreach ($table->getIndexes() as $index) {
            if ($index->getColumns() === ['actor_id']) {
                $table->dropIndex($index->getName());
            }
        }
        $table->dropColumn('actor_id');
    }
}
