<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201144000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Store API credential hashes without recoverable secrets and bind them to account credential versions.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $schema->getTable('api_tokens')->getColumn('encrypted_token')->setNotnull(false);
        $schema->getTable('api_tokens')->addColumn('credentials_version', 'integer', ['notnull' => false]);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        // Hash-only tokens cannot be converted back to encrypted secrets.
        $this->abortIf(true, 'API credential storage cannot be safely downgraded.');
    }
}
