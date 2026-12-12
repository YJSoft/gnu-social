<?php

declare(strict_types = 1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store the additional information in remote profiles';
    }

    public function up(Schema $schema): void
    {
        $this->skipIf(!$schema->hasTable('activitypub_actor') || $schema->getTable('activitypub_actor')->hasColumn('fields'), 'Nothing to add');
        $this->addSql('ALTER TABLE activitypub_actor ADD fields ' . ($this->platform instanceof PostgreSQLPlatform ? 'TEXT' : 'LONGTEXT') . ' DEFAULT NULL');
        if ($this->platform instanceof PostgreSQLPlatform) {
            $this->addSql("COMMENT ON COLUMN activitypub_actor.fields IS 'JSON list of the additional information in the profile: name, value and maybe href'");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE activitypub_actor DROP fields');
    }
}
