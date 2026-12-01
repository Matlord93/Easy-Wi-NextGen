<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Store permitted game templates and gameserver switch paths.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $schema->getTable('instances')->addColumn('game_switch_settings', 'json', ['notnull' => false]);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $schema->getTable('instances')->dropColumn('game_switch_settings');
    }
}
