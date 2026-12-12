<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store custom emojis';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf($schema->hasTable('custom_emoji'), 'Nothing to add');
        $table = $schema->createTable('custom_emoji');
        $table->addColumn('host', 'string', ['length' => 255, 'default' => '', 'comment' => 'the server it belongs to, empty if it is ours']);
        $table->addColumn('shortcode', 'string', ['length' => 128, 'comment' => 'its name, without the colons']);
        $table->addColumn('category', 'string', ['length' => 64, 'notnull' => false, 'comment' => 'to group them when choosing one']);
        $table->addColumn('url', 'text', ['notnull' => false, 'comment' => 'where the image was downloaded from']);
        $table->addColumn('filename', 'string', ['length' => 64, 'comment' => 'SHA-256 of the image, which is the name of our copy']);
        $table->addColumn('mimetype', 'string', ['length' => 64, 'comment' => 'type of the image']);
        $table->addColumn('created', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'date this record was created']);
        $table->addColumn('modified', 'datetime', ['default' => 'CURRENT_TIMESTAMP', 'comment' => 'date this record was modified']);
        $table->setPrimaryKey(['host', 'shortcode']);
        $table->addIndex(['filename']);
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('custom_emoji');
    }
}
