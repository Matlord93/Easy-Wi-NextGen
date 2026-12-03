<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Extension\Event\JobAfterResultEvent;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Application\NotificationService;
use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Module\Core\Application\PortalLocale;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobResultStatus;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InvoicePreferencesRepository;
use App\Repository\JobRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Runs inside the authenticated Core job-result persistence cycle; never flushes independently. */
final readonly class GameserverDepotRefreshResult implements EventSubscriberInterface
{
    public function __construct(private InstanceRepositoryInterface $instances, private JobRepositoryInterface $jobs, private InstanceJobPayloadBuilder $payloads, private EntityManagerInterface $em, private NotificationService $notifications, private InvoicePreferencesRepository $preferences, private TranslatorInterface $translator, private UrlGeneratorInterface $urls, private AppSettingsServiceInterface $settings)
    {
    }

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return ['extension.job.after_result' => 'completed'];
    }

    public function completed(JobAfterResultEvent $event): void
    {
        if ($event->job->getType() !== 'sniper.depot.refresh' || $event->jobResult->getStatus() !== JobResultStatus::Succeeded) {
            return;
        }
        $instance = $this->matchingInstance($event->job, $event->agent->getId());
        $build = $this->buildId($event->jobResult->getOutput());
        if ($instance === null || $build === null || $build === $instance->getInstalledBuildId()) {
            return;
        }
        $instanceId = EntityIdentifier::require($instance->getId());
        $payload = $event->job->getPayload();
        $runningNotice = $instance->getStatus() === InstanceStatus::Running ? match ($instance->getTemplate()->getGameKey()) {
            'palworld' => 'update_ready_palworld_body',
            'satisfactory' => 'update_ready_save_body',
            'project_zomboid' => 'update_ready_zomboid_body',
            'ark' => 'update_ready_ark_body',
            'seven_days_to_die' => 'update_ready_seven_days_body',
            'squad', 'conan_exiles', 'factorio', 'terraria', 'fivem',
            'dayz', 'arma3', 'hytale', 'windrose', 'v_rising', 'enshrouded' => 'update_ready_stop_body',
            default => null,
        } : null;
        $autoApplied = false;
        if ($runningNotice === null && ($payload['game_depot_auto_apply'] ?? false) === true
            && ($this->settings->getSettings()[AppSettingsService::KEY_GAMESERVER_DEPOT_AUTO_APPLY] ?? false) === true && $this->jobs->findLatestActiveByTypesAndInstanceId([
            'sniper.install', 'sniper.update', 'instance.start', 'instance.stop', 'instance.restart', 'instance.reinstall', 'instance.game.switch',
        ], $instanceId) === null) {
            try {
                $update = $this->payloads->buildSniperUpdatePayload($instance);
            } catch (\DomainException) {
                // Capability or credentials may have changed since scheduling.
                $update = null;
            }
            if ($update !== null && ($update['steam_app_id'] ?? null) === ($payload['steam_app_id'] ?? null)
                && $this->recipesMatch(
                    JsonArray::orEmpty($payload[GameserverDepotCache::PAYLOAD_KEY] ?? null),
                    JsonArray::orEmpty($update[GameserverDepotCache::PAYLOAD_KEY] ?? null),
                )) {
                $update['game_depot_expected_build_id'] = $build;
                $update['game_depot_expected_installed_build_id'] = $instance->getInstalledBuildId();
                $update['game_depot_refresh_job'] = $event->job->getId();
                $this->em->persist(new Job('sniper.update', $update));
                $autoApplied = true;
            }
        }
        $locale = PortalLocale::normalize($this->preferences->findOneByCustomer($instance->getCustomer())?->getPortalLanguage()) ?? PortalLocale::DEFAULT;
        $parameters = ['%id%' => (string) $instanceId, '%build%' => $build];
        $body = $runningNotice ?? ($autoApplied ? 'update_applying_body' : 'update_ready_body');
        $this->notifications->notify(
            $instance->getCustomer(),
            'gameserver.depot.ready.'.$instanceId.'.'.hash('sha256', $build),
            $this->translator->trans('update_ready_title', domain: 'gameserver_depot', locale: $locale),
            $this->translator->trans($body, $parameters, 'gameserver_depot', $locale),
            'gameserver',
            $this->urls->generate('customer_instance_overview_page', ['id' => $instanceId]),
        );
    }

    private function matchingInstance(Job $job, string $agentId): ?Instance
    {
        $payload = $job->getPayload();
        $fields = JsonMap::strings($payload);
        $id = filter_var($fields['instance_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) return null;
        $instance = $this->instances->find($id);
        if ($instance === null || $instance->getStorageMode() !== GameserverStorageMode::Shared
            || !in_array($instance->getStatus(), [InstanceStatus::Running, InstanceStatus::Stopped], true)
            || $instance->getNode()->getId() !== $agentId || ($fields['agent_id'] ?? null) !== $agentId
            || ($fields['node_id'] ?? null) !== $agentId
            || ($fields['customer_id'] ?? null) !== (string) $instance->getCustomer()->getId()
            || ($fields['template_id'] ?? null) !== (string) $instance->getTemplate()->getId()
            || ($fields['game_key'] ?? null) !== $instance->getTemplate()->getGameKey()
            || ($fields['install_path'] ?? null) !== $instance->getInstallPath()
            || ($fields['base_dir'] ?? null) !== ($instance->getInstanceBaseDir() ?? '')
            || ($fields['gameserver_storage_mode'] ?? null) !== 'shared'
            || !array_key_exists('installed_build_id', $payload)
            || $payload['installed_build_id'] !== $instance->getInstalledBuildId()) {
            return null;
        }
        $current = $this->payloads->buildDepotRefreshPayload($instance);
        if ($current === null || ($payload['steam_app_id'] ?? null) !== $current['steam_app_id']) {
            return null;
        }

        return $this->recipesMatch(
            JsonArray::orEmpty($payload[GameserverDepotCache::PAYLOAD_KEY] ?? null),
            $current[GameserverDepotCache::PAYLOAD_KEY],
        ) ? $instance : null;
    }

    /**
     * @param array<array-key, mixed> $candidate
     * @param array<array-key, mixed> $reference
     */
    private function recipesMatch(array $candidate, array $reference): bool
    {
        // The database may reorder object keys, but the depot platform list is ordered.
        ksort($candidate);
        ksort($reference);

        return ($reference['require_reflink'] ?? false) === true && $candidate === $reference;
    }

    /** @param array<array-key, mixed> $output */
    private function buildId(array $output): ?string
    {
        $build = JsonMap::strings($output)['build_id'] ?? '';

        return preg_match('/^[0-9]{1,32}$/D', $build) === 1 ? $build : null;
    }
}
