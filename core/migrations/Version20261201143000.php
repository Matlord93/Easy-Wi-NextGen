<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201143000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Persist outgoing webhook deliveries between agent results and scheduled delivery.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $table = $schema->createTable('outbound_webhook_deliveries');
        $table->addColumn('id', 'string', ['length' => 32]);
        $table->addColumn('endpoint_revision', 'string', ['length' => 32]);
        $table->addColumn('event_name', 'string', ['length' => 20]);
        $table->addColumn('job_type', 'string', ['length' => 64]);
        $table->addColumn('occurred_at', 'datetime_immutable');
        $table->addColumn('created_at', 'datetime_immutable');
        $table->addColumn('available_at', 'datetime_immutable');
        $table->addColumn('status', 'string', ['length' => 12]);
        $table->addColumn('attempts', 'integer');
        $table->addColumn('outcome', 'string', ['length' => 40, 'notnull' => false]);
        $table->setPrimaryKey(['id']);
        $table->addIndex(['status', 'available_at'], 'idx_outbound_webhook_due');
        $table->addIndex(['created_at'], 'idx_outbound_webhook_retention');
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $schema->dropTable('outbound_webhook_deliveries');
    }
}
