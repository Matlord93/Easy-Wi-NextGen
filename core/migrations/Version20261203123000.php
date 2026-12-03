<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203123000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Record the exclusive physical storage measured for gameserver instances.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $instances = $schema->getTable('instances');
        $instances->addColumn('disk_exclusive_bytes', Types::BIGINT, ['notnull' => false]);
        $instances->addColumn('disk_measured_with_reflink', Types::BOOLEAN, ['default' => false]);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $instances = $schema->getTable('instances');
        $instances->dropColumn('disk_exclusive_bytes');
        $instances->dropColumn('disk_measured_with_reflink');
    }
}
