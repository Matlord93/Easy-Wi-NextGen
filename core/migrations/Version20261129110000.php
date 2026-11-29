<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129110000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Store installed Gameserver addon versions and the opt-in for automatic updates.';
    }

    #[\Override]
    public function up(Schema $schema): void
    {
        $table = $schema->getTable('instances');
        $table->addColumn('addon_auto_update', 'boolean', ['default' => false]);
        $table->addColumn('addon_installations', 'json', ['notnull' => false]);
    }

    #[\Override]
    public function down(Schema $schema): void
    {
        $table = $schema->getTable('instances');
        $table->dropColumn('addon_auto_update');
        $table->dropColumn('addon_installations');
    }

    #[\Override]
    public function postUp(Schema $schema): void
    {
        $versions = [];
        $records = $this->connection->iterateAssociative("SELECT type, payload FROM jobs WHERE status = 'succeeded' AND type IN ('instance.addon.install', 'instance.addon.update', 'instance.addon.remove') ORDER BY created_at DESC, id DESC");
        foreach ($records as $record) {
            $payload = is_string($record['payload']) ? json_decode($record['payload'], true) : null;
            if (!is_array($payload)) {
                continue;
            }
            $instanceId = filter_var($payload['instance_id'] ?? null, FILTER_VALIDATE_INT);
            $addonId = filter_var($payload['plugin_id'] ?? null, FILTER_VALIDATE_INT);
            if ($instanceId === false || $instanceId < 1 || $addonId === false || $addonId < 1 || array_key_exists($addonId, $versions[$instanceId] ?? [])) {
                continue;
            }
            $version = $payload['plugin_version'] ?? null;
            $versions[$instanceId][$addonId] = $record['type'] === 'instance.addon.remove' ? null : (is_string($version) && $version !== '' ? $version : 'latest');
        }

        foreach ($versions as $instanceId => $addons) {
            $this->connection->executeStatement('UPDATE instances SET addon_installations = :addons WHERE id = :id AND addon_installations IS NULL', [
                'addons' => $addons,
                'id' => $instanceId,
            ], ['addons' => Types::JSON]);
        }
    }
}
