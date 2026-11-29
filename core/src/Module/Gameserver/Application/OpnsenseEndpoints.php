<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Infrastructure\Config\JsonArray;
use App\Module\Core\Domain\Entity\Instance;

final readonly class OpnsenseEndpoints
{
    public function __construct(
        private OpnsenseSettings $settings,
        private OpnsenseInstancePorts $instancePorts,
    ) {
    }

    public function manages(Instance $instance): bool
    {
        $config = $this->settings->read();
        $nodes = JsonArray::orEmpty($config['nodes'] ?? null);

        // Keep customer addresses hidden until the configured forwarding has been confirmed.
        return !empty($config['enabled']) && isset($nodes[$instance->getNode()->getId()]);
    }

    /**
     * @return array{host: string|null, port: int|null}|null Null indicates a node outside the integration.
     */
    public function customerEndpoint(Instance $instance): ?array
    {
        if (!$this->manages($instance)) {
            return null;
        }
        $pending = ['host' => null, 'port' => null];
        $config = $this->settings->readConfig();
        $state = $this->settings->readState();
        $target = $config['nodes'][$instance->getNode()->getId()] ?? null;
        if (!isset($config['revision'], $config['public_ip']) || ($state['revision'] ?? null) !== $config['revision'] || $target === null) {
            return $pending;
        }
        $ports = $this->instancePorts->forInstance($instance);
        $primary = $instance->getAssignedPort() ?? ($ports[0]['port'] ?? null);
        foreach ($state['rules'] ?? [] as $rule) {
            if ($rule['instance'] !== $instance->getId() || $rule['target'] !== $target || $rule['port'] !== $primary) {
                continue;
            }
            foreach ($ports as $port) {
                if ($port['port'] === $primary && $port['protocol'] === $rule['protocol'] && in_array($port['role'], $config['roles'] ?? [], true)) {
                    return ['host' => $config['public_ip'], 'port' => $primary];
                }
            }
        }

        return $pending;
    }

    public function internalEndpoint(Instance $instance): ?string
    {
        $config = $this->settings->readConfig();
        if (!($config['enabled'] ?? false)) {
            return null;
        }
        $host = $config['nodes'][$instance->getNode()->getId()] ?? $instance->getNode()->getLastHeartbeatIp();
        $port = $instance->getAssignedPort() ?? ($this->instancePorts->forInstance($instance)[0]['port'] ?? null);
        if ($host === null || $port === null || $port <= 0) {
            return null;
        }

        return sprintf('%s:%d', filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? '['.$host.']' : $host, $port);
    }
}
