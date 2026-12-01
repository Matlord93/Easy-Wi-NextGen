<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129121000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Keep gameserver backups associated with their game template.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $schema->getTable('backups')->addColumn('game_template_id', 'integer', ['notnull' => false]);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $schema->getTable('backups')->dropColumn('game_template_id');
    }
}
