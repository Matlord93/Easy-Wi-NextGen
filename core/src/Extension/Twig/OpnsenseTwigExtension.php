<?php

declare(strict_types=1);

namespace App\Extension\Twig;

use App\Module\Core\Domain\Entity\Instance;
use App\Module\Gameserver\Application\OpnsenseEndpoints;
use App\Module\Gameserver\Application\OpnsenseSettings;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class OpnsenseTwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly OpnsenseSettings $settings,
        private readonly OpnsenseEndpoints $endpoints,
    ) {
    }

    #[\Override]
    public function getFunctions(): array
    {
        return [
            new TwigFunction('opnsense_enabled', $this->enabled(...)),
            new TwigFunction('opnsense_internal_endpoint', $this->internalEndpoint(...)),
        ];
    }

    public function enabled(): bool
    {
        return $this->settings->readConfig()['enabled'] ?? false;
    }

    public function internalEndpoint(Instance $instance): ?string
    {
        return $this->endpoints->internalEndpoint($instance);
    }
}
