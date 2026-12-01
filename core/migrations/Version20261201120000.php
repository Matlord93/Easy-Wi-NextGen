<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201120000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Link gameserver rental contracts to their current advance invoice and track the applied term.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('shop_contracts');
        $table->getColumn('billing_mode')->setLength(24);
        $table->addColumn('prepayment_invoice_id', 'integer', ['notnull' => false]);
        $table->addColumn('prepayment_applied', 'boolean', ['default' => false]);
        $table->addColumn('prepayment_on_hold', 'boolean', ['default' => false]);
        $table->addForeignKeyConstraint('invoices', ['prepayment_invoice_id'], ['id'], ['onDelete' => 'SET NULL']);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $this->abortIf((int) $this->connection->fetchOne("SELECT COUNT(*) FROM shop_contracts WHERE billing_mode = 'monthly_prepaid'") > 0, 'Prepaid contracts must be retained.');
        $table = $schema->getTable('shop_contracts');
        foreach ($table->getForeignKeys() as $key) {
            if ($key->getLocalColumns() === ['prepayment_invoice_id']) {
                $table->removeForeignKey($key->getName());
            }
        }
        foreach ($table->getIndexes() as $index) {
            if ($index->getColumns() === ['prepayment_invoice_id']) {
                $table->dropIndex($index->getName());
            }
        }
        $table->dropColumn('prepayment_invoice_id');
        $table->dropColumn('prepayment_applied');
        $table->dropColumn('prepayment_on_hold');
        $table->getColumn('billing_mode')->setLength(12);
    }
}
