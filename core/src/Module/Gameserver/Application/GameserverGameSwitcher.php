<?php

declare(strict_types=1);

namespace App\Module\Gameserver\Application;

use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Repository\JobRepositoryInterface;
use App\Repository\TemplateRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Lock\LockFactory;

final readonly class GameserverGameSwitcher
{
    public const string JOB_TYPE = 'instance.game.switch';

    private const array BLOCKING_JOBS = [
        self::JOB_TYPE, 'instance.create', 'instance.start', 'instance.stop', 'instance.restart',
        'instance.reinstall', 'instance.delete', 'sniper.install', 'sniper.update', 'sniper.rollback',
        'instance.backup.create', 'instance.backup.restore', 'instance.config.apply', 'instance.settings.update',
        'instance.addon.install', 'instance.addon.update', 'instance.addon.remove', 'instance.sftp.credentials.reset',
    ];

    public function __construct(
        private TemplateRepository $templates,
        private JobRepositoryInterface $jobs,
        private GameServerPathResolver $paths,
        private InstanceJobPayloadBuilder $payloads,
        private InstanceInstallService $installer,
        private GameserverSwitchPortReservation $ports,
        private DiskEnforcementService $disk,
        private EntityManagerInterface $entityManager,
        private LockFactory $locks,
    ) {
    }

    /** @return list<array{id: int, name: string, current: bool}> */
    public function games(Instance $instance): array
    {
        $current = $instance->getTemplate();
        $games = [];
        foreach ($this->templates->findBy(['id' => $instance->getAllowedGameTemplateIds()], ['displayName' => 'ASC']) as $template) {
            $id = $template->getId();
            if ($id !== null && ($id === $current->getId() || (self::permitsNewTarget($instance, $template)
                && GameserverSwitchCompatibility::templatesCompatible($current, $template)))) {
                $games[] = ['id' => $id, 'name' => $template->getDisplayName(), 'current' => $id === $current->getId()];
            }
        }

        return $games;
    }

    public function availabilityError(Instance $instance): ?string
    {
        if (count($instance->getAllowedGameTemplateIds()) < 2) {
            return 'customer_game_switch_not_configured';
        }
        if (!in_array($instance->getStatus(), [InstanceStatus::Running, InstanceStatus::Stopped, InstanceStatus::Error], true)) {
            return 'customer_game_switch_status_blocked';
        }
        if ($instance->isSharedStorageEnabled()) {
            return 'customer_game_switch_shared_storage';
        }
        if ($instance->getStorageMode() === GameserverStorageMode::Shared && count($this->games($instance)) < 2) {
            return 'customer_game_switch_no_shared_targets';
        }
        if (($instance->getNode()->getMetadata()['gameserver_game_switch'] ?? false) !== true) {
            return 'customer_game_switch_agent_required';
        }
        if ($this->jobs->findLatestForInstance($instance->getId() ?? 0, 1, self::BLOCKING_JOBS, [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running]) !== []) {
            return 'customer_game_switch_busy';
        }

        return null;
    }

    public function queue(Instance $instance, int $templateId): Job
    {
        $id = $instance->getId() ?? throw new \LogicException('The gameserver is not persisted.');
        $lock = $this->locks->createLock('gameserver.game_switch.'.$id);
        if (!$lock->acquire()) {
            throw new \DomainException('customer_game_switch_busy');
        }

        try {
            $this->entityManager->refresh($instance);
            $template = $this->templates->find($templateId);
            $sourceId = $instance->getTemplate()->getId();
            $originalId = $instance->getOriginalGameTemplateId();
            if ($template === null || $sourceId === null || $originalId === null || $templateId === $sourceId
                || !in_array($templateId, $instance->getAllowedGameTemplateIds(), true)
                || !GameserverSwitchCompatibility::templatesCompatible($instance->getTemplate(), $template)) {
                throw new \DomainException('customer_game_switch_invalid_game');
            }
            if (!self::permitsNewTarget($instance, $template)) {
                throw new \DomainException('customer_game_switch_shared_size');
            }
            if (($error = $this->availabilityError($instance)) !== null) {
                throw new \DomainException($error);
            }
            if ($this->disk->guardNodeProvisioning($instance->getNode(), new \DateTimeImmutable()) !== null) {
                throw new \DomainException('customer_game_switch_disk_full');
            }
            try {
                $sourcePath = $this->paths->resolveRoot($instance);
            } catch (\RuntimeException $error) {
                throw new \DomainException('customer_game_switch_invalid_path', previous: $error);
            }
            $sourcePath = rtrim(preg_replace('#/+#', '/', $sourcePath) ?? $sourcePath, '/');
            $root = $instance->getGameSwitchRoot() ?? $sourcePath;
            $initialPath = $sourceId === $originalId && $sourcePath === $root;
            if ($root === '' || preg_match('#/(?:\.{1,2})(?:/|$)|[\x00\r\n]#', $sourcePath) !== 0
                || (!$initialPath && $sourcePath !== self::pathFor($root, $sourceId))) {
                throw new \DomainException('customer_game_switch_invalid_path');
            }
            $targetPath = self::pathFor($root, $templateId);
            if (strlen($targetPath) > 1024) {
                throw new \DomainException('customer_game_switch_invalid_path');
            }
            $draft = $instance->draftForGame($template, $targetPath);
            $this->validateTarget($instance, $draft);
            $payload = $this->payloads->buildSniperInstallPayload($draft, allowDepotCache: true);
            $job = new Job(self::JOB_TYPE, array_replace($payload, [
                'game_switch_root' => $root,
                'game_switch_original_template_id' => (string) $originalId,
                'source_install_path' => $sourcePath,
                'source_template_id' => (string) $sourceId,
                'delete_previous_game' => true,
            ]));

            // A failed installation can still leave a partial profile that belongs to this server.
            $instance->setInstallPath($sourcePath);
            $instance->rememberGameSwitchRoot($root, $originalId);
            $this->entityManager->persist($job);
            $this->entityManager->flush();

            return $job;
        } finally {
            $lock->release();
        }
    }

    private static function permitsNewTarget(Instance $instance, Template $template): bool
    {
        return $instance->getStorageMode() !== GameserverStorageMode::Shared || GameserverDepotCache::allowsNewSharedStorage($template);
    }

    private static function pathFor(string $root, int $templateId): string
    {
        return sprintf('%s/.easywi-games/%d', $root, $templateId);
    }

    private function validateTarget(Instance $instance, Instance $draft): void
    {
        $this->ports->assertSwitchPorts($instance, $draft);

        if (!$this->installer->getInstallStatus($draft)['is_ready']) {
            throw new \DomainException('customer_game_switch_requirements');
        }
    }
}
