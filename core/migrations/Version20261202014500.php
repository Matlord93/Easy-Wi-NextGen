<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202014500 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Remember the booked storage mode for gameservers.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $schema->getTable('instances')->addColumn('storage_mode', 'string', ['length' => 16, 'default' => 'auto']);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $schema->getTable('instances')->dropColumn('storage_mode');
    }
}
