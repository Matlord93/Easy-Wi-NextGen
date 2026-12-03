<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203130000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Associate customer subaccounts with the owning customer and store their delegated permissions.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $users = $schema->getTable('users');
        $users->addColumn('customer_owner_id', Types::INTEGER, ['notnull' => false]);
        $users->addColumn('customer_subaccount_permissions', Types::JSON, ['notnull' => false]);
        $users->addIndex(['customer_owner_id'], 'idx_users_customer_owner');
        $users->addForeignKeyConstraint('users', ['customer_owner_id'], ['id'], ['onDelete' => 'SET NULL'], 'fk_users_customer_owner');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->abortIf($this->connection->fetchOne('SELECT 1 FROM users WHERE type = ? LIMIT 1', ['customer_subaccount']) !== false, 'The previous version cannot read existing customer subaccounts.');

        $users = $schema->getTable('users');
        $users->removeForeignKey('fk_users_customer_owner');
        $users->dropIndex('idx_users_customer_owner');
        $users->dropColumn('customer_owner_id');
        $users->dropColumn('customer_subaccount_permissions');
    }
}
