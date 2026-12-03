<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Repository\QueryParameter;
use App\Infrastructure\Network\ConfiguredAgentTarget;
use App\Module\Core\Domain\Entity\Agent;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Repository\EntityQueryResult;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use App\Module\AgentOrchestrator\Domain\Enum\AgentJobStatus;
use App\Module\Core\Application\AgentReleaseChecker;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DiskUsageFormatter;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\NodeDiskProtectionService;
use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Core\Domain\Entity\AgentRegistrationToken;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\LogIndex;
use App\Module\Core\Domain\Entity\ShopProduct;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\JobStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\Update\ReleaseVersion;
use App\Module\Gameserver\Application\GameserverDepotCache;
use App\Module\PanelAdmin\UI\StaffInventoryView;
use App\Module\Ports\Domain\Entity\PortAllocation;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Module\Ports\Domain\Entity\PortRange;
use App\Module\Setup\Application\WebinterfaceUpdateSettingsService;
use App\Repository\AgentJobRepository;
use App\Repository\AgentRepositoryInterface;
use App\Repository\DdosStatusRepository;
use App\Repository\FirewallStateRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use App\Repository\MetricSampleRepository;
use App\Repository\Ts3InstanceRepository;
use App\Repository\Ts6InstanceRepository;
use App\Repository\UserRepositoryInterface;
use App\Repository\WebspaceRepository;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** @psalm-type NodeView = array{id: string, ...<string, mixed>} */
#[Route(path: '/admin/nodes')]
final class AdminNodeController
{
    private const ROLE_OPTIONS = ['Core', 'Web', 'Mail', 'DNS', 'Game', 'DB', 'TS3', 'TS6', 'Sinusbot', 'KVM'];
    private const ENCRYPTION_CONFIG_ERROR = 'Encryption key configuration is invalid: %s Ensure /etc/easywi/secret.key is readable and contains a base64 key (JSON with active_key_id/keys or "v1:<base64>").';

    public function __construct(
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly AgentJobRepository $agentJobRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly DdosStatusRepository $ddosStatusRepository,
        private readonly Environment $twig,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly AgentReleaseChecker $releaseChecker,
        private readonly WebinterfaceUpdateSettingsService $updateSettingsService,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly SecretsCryptoInterface $secretsCrypto,
        private readonly NodeDiskProtectionService $nodeDiskProtectionService,
        private readonly DiskUsageFormatter $diskUsageFormatter,
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly WebspaceRepository $webspaceRepository,
        private readonly Ts3InstanceRepository $ts3InstanceRepository,
        private readonly Ts6InstanceRepository $ts6InstanceRepository,
        private readonly MetricSampleRepository $metricSampleRepository,
        private readonly FirewallStateRepository $firewallStateRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly TranslatorInterface $translator,
        #[Autowire(param: 'app.admin_authorized_keys_path')]
        private readonly string $adminAuthorizedKeysPath,
        private readonly CsrfTokenManagerInterface $csrf,
    ) {
    }

    #[Route(path: '', name: 'admin_nodes', methods: ['GET'])]
    public function index(Request $request, StaffInventoryView $inventoryView): Response
    {
        $actor = RequestActor::panelAdmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if ($actor->getType() === UserType::AdminStaff) {
            return $this->staffInventory($request, $inventoryView);
        }

        $nodes = $this->agentRepository->findBy([], ['updatedAt' => 'DESC']);
        $selectedNodeId = trim($request->query->getString('node', ''));
        $channel = $this->updateSettingsService->getAgentChannel();
        $latestVersion = $this->releaseChecker->getLatestVersionForChannel($channel);
        $summary = $this->buildSummary($nodes, $latestVersion);
        $updateJobs = $this->buildUpdateJobIndex($nodes);
        $serverUpdateJobs = $this->buildServerUpdateJobIndex($nodes);
        $ddosStatuses = $this->buildDdosStatusIndex($nodes);
        $normalizedNodes = $this->normalizeNodes($nodes, $latestVersion, $updateJobs, $serverUpdateJobs, $ddosStatuses);
        $nodeIndex = [];
        foreach ($nodes as $node) {
            $nodeIndex[$node->getId()] = $node;
        }
        $now = new \DateTimeImmutable();
        $diskProtectActive = array_filter($nodes, fn ($node) => $this->nodeDiskProtectionService->isProtectionActive($node, $now));
        $selectedNode = $selectedNodeId !== ''
            ? current(array_filter($normalizedNodes, static fn (array $node): bool => $node['id'] === $selectedNodeId)) ?: ($normalizedNodes[0] ?? null)
            : ($normalizedNodes[0] ?? null);

        if ($selectedNode !== null) {
            $selectedNodeEntity = $nodeIndex[$selectedNode['id']] ?? null;
            if ($selectedNodeEntity !== null) {
                $selectedNode['logs'] = $this->normalizeAgentJobs(
                    $this->agentJobRepository->findLatestForNodeAndTypes($selectedNodeEntity->getId(), [], 8),
                );
                $usage = $this->buildNodeUsage($selectedNodeEntity);
                $selectedNode['delete'] = [
                    'allowed' => !$this->hasNodeUsage($usage),
                    'message' => $this->formatNodeUsageMessage($usage),
                ];
            }
        }

        return new Response($this->twig->render('admin/nodes/index.html.twig', [
            'nodes' => $normalizedNodes,
            'summary' => $summary,
            'selectedNode' => $selectedNode,
            'updateChannel' => $channel,
            'diskProtectCount' => count($diskProtectActive),
            'activeNav' => 'nodes',
        ]));
    }

    private function staffInventory(Request $request, StaffInventoryView $inventoryView): Response
    {
        $page = ApiReadPage::fromRequest($request);
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->entityManager->getRepository(Agent::class)->createQueryBuilder('agent')
            ->select(
                'agent.name AS name',
                'agent.lastHeartbeatVersion AS agent_version',
                'agent.lastHeartbeatAt AS last_heartbeat',
            )
            ->orderBy('agent.name', 'ASC')
            ->addOrderBy('agent.id', 'ASC')
            ->setFirstResult($page->offset)
            ->setMaxResults($page->limit + 1)
            ->getQuery()
            ->getScalarResult();

        return $inventoryView->render('admin_nodes', 'nodes', 'inventory.title.agents', [
            'name' => 'inventory.column.name',
            'agent_version' => 'inventory.column.agent_version',
            'last_heartbeat' => 'inventory.column.last_heartbeat',
        ], $rows, $page);
    }

    #[Route(path: '/{id}/roles', name: 'admin_nodes_roles_page', methods: ['GET'])]
    public function rolesPage(Request $request, string $id): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        return $this->renderRolesPage($node);
    }

    #[Route(path: '/register', name: 'admin_nodes_register', methods: ['GET'])]
    public function registerForm(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        return new Response($this->twig->render('admin/nodes/register.html.twig', [
            'activeNav' => 'nodes',
            'form' => [
                'agent_id' => '',
                'name' => '',
                'errors' => [],
            ],
            'config' => null,
        ]));
    }

    #[Route(path: '/register', name: 'admin_nodes_register_create', methods: ['POST'])]
    public function register(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $agentId = trim((string) $request->request->get('agent_id', ''));
        $name = trim((string) $request->request->get('name', ''));
        $errors = [];

        if ($agentId === '') {
            $agentId = sprintf('node-%s', bin2hex(random_bytes(4)));
        }

        if (mb_strlen($agentId) > 64) {
            $errors[] = 'Agent ID must be 64 characters or less.';
        }

        if ($this->agentRepository->find($agentId) !== null) {
            $errors[] = 'Agent ID is already registered.';
        }

        if ($errors !== []) {
            return new Response($this->twig->render('admin/nodes/register.html.twig', [
                'activeNav' => 'nodes',
                'form' => [
                    'agent_id' => $agentId,
                    'name' => $name,
                    'errors' => $errors,
                ],
                'config' => null,
            ]), Response::HTTP_BAD_REQUEST);
        }

        $secret = bin2hex(random_bytes(32));

        try {
            $secretPayload = $this->encryptionService->encrypt($secret);
        } catch (RuntimeException $exception) {
            $errors[] = sprintf(self::ENCRYPTION_CONFIG_ERROR, $exception->getMessage() . '.');

            return new Response($this->twig->render('admin/nodes/register.html.twig', [
                'activeNav' => 'nodes',
                'form' => [
                    'agent_id' => $agentId,
                    'name' => $name,
                    'errors' => $errors,
                ],
                'config' => null,
            ]), Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $agent = new \App\Module\Core\Domain\Entity\Agent($agentId, $secretPayload, $name !== '' ? $name : null);
        $this->entityManager->persist($agent);
        $this->auditLogger->log($actor, 'node.registered', [
            'agent_id' => $agentId,
            'name' => $name !== '' ? $name : null,
        ]);
        $this->entityManager->flush();

        $apiUrl = $request->getSchemeAndHttpHost();

        return new Response($this->twig->render('admin/nodes/register.html.twig', [
            'activeNav' => 'nodes',
            'form' => [
                'agent_id' => '',
                'name' => '',
                'errors' => [],
            ],
            'config' => [
                'agent_id' => $agentId,
                'name' => $name !== '' ? $name : null,
                'secret' => $secret,
                'api_url' => $apiUrl,
            ],
        ]));
    }

    #[Route(path: '/table', name: 'admin_nodes_table', methods: ['GET'])]
    public function table(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $nodes = $this->agentRepository->findBy([], ['updatedAt' => 'DESC']);
        $channel = $this->updateSettingsService->getAgentChannel();
        $latestVersion = $this->releaseChecker->getLatestVersionForChannel($channel);
        $updateJobs = $this->buildUpdateJobIndex($nodes);
        $serverUpdateJobs = $this->buildServerUpdateJobIndex($nodes);
        $ddosStatuses = $this->buildDdosStatusIndex($nodes);

        return new Response($this->twig->render('admin/nodes/_table.html.twig', [
            'nodes' => $this->normalizeNodes($nodes, $latestVersion, $updateJobs, $serverUpdateJobs, $ddosStatuses),
            'roleOptions' => self::ROLE_OPTIONS,
            'updateChannel' => $channel,
        ]));
    }

    #[Route(path: '/{id}/roles', name: 'admin_nodes_roles', methods: ['POST'])]
    public function updateRoles(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }
        if (!$this->csrf->isTokenValid(new CsrfToken('node-roles-'.$id, $request->request->getString('_token')))) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $submittedRoles = $request->request->all('roles');
        $normalizedRoles = $this->normalizeRoleSelection(JsonArray::orEmpty($submittedRoles));
        $existingRoles = $this->normalizeRoleSelection($node->getRoles());
        $unknownRoles = $this->extractUnknownRoles($node->getRoles());
        $existingStoredRoles = array_values(array_merge($existingRoles, $unknownRoles));
        $rolesToStore = array_values(array_merge($normalizedRoles, $unknownRoles));
        $metadata = $node->getMetadata() ?? [];
        $existingMetadata = $metadata;
        $notice = null;
        $error = null;
        $coreAccessMode = $request->request->get('core_access_mode');
        $normalizedCoreAccessMode = null;
        if (is_string($coreAccessMode)) {
            $coreAccessMode = trim($coreAccessMode);
            if (in_array($coreAccessMode, ['ssh_key_only', 'ssh_key_password'], true)) {
                $normalizedCoreAccessMode = $coreAccessMode;
            }
        }

        if ($normalizedRoles === [] && $unknownRoles === [] && !in_array('KVM', $existingRoles, true)) {
            $error = 'Select at least one role to assign.';
        }

        if ($error === null && in_array('Core', $rolesToStore, true)) {
            if ($normalizedCoreAccessMode === null) {
                $error = 'Select an SSH access mode for the Core role.';
            } elseif ($normalizedCoreAccessMode === 'ssh_key_only' && !$this->hasAdminSshKey()) {
                $error = 'At least one admin SSH key must be stored before enabling key-only access.';
            } else {
                $metadata['core_access_mode'] = $normalizedCoreAccessMode;
            }
        } elseif ($error === null) {
            unset($metadata['core_access_mode']);
        }

        $metadataChanged = $metadata !== $existingMetadata;
        $rolesChanged = $this->rolesChanged($existingStoredRoles, $rolesToStore);

        if ($error === null && ($rolesChanged || $metadataChanged)) {
            if ($rolesChanged) {
                $node->setRoles($rolesToStore);
            }
            if ($metadataChanged) {
                $node->setMetadata($metadata === [] ? null : $metadata);
            }

            foreach ($rolesToStore as $role) {
                if ('KVM' === $role && in_array('KVM', $existingRoles, true)) {
                    continue;
                }
                $job = new Job('role.ensure_base', [
                    'agent_id' => $node->getId(),
                    'role' => $role,
                ]);
                $this->entityManager->persist($job);
            }
            if ($normalizedCoreAccessMode !== null && in_array('Core', $rolesToStore, true)) {
                $job = new Job('core.ssh.policy.apply', [
                    'agent_id' => $node->getId(),
                    'access_mode' => $normalizedCoreAccessMode,
                    'authorized_keys_path' => $this->adminAuthorizedKeysPath,
                ]);
                $this->entityManager->persist($job);
            }

            $this->auditLogger->log($actor, 'node.roles_updated', [
                'node_id' => $node->getId(),
                'previous_roles' => $existingStoredRoles,
                'roles' => $rolesToStore,
                'core_access_mode' => $metadata['core_access_mode'] ?? null,
            ]);

            $this->entityManager->flush();
            $notice = 'Roles updated. The agent will apply changes on its next job poll.';
        } elseif ($error === null) {
            $notice = 'Roles are already up to date.';
        }

        if ($request->headers->get('HX-Request') !== null) {
            return $this->renderNodesTable($notice, $error);
        }

        return $this->renderRolesPage($node, $notice, $error);
    }

    #[Route(path: '/{id}/disk-settings', name: 'admin_nodes_disk_settings', methods: ['POST'])]
    public function updateDiskSettings(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $scanInterval = (int) $request->request->get('disk_scan_interval_seconds', $node->getDiskScanIntervalSeconds());
        $warningPercent = (int) $request->request->get('disk_warning_percent', $node->getDiskWarningPercent());
        $hardBlockPercent = (int) $request->request->get('disk_hard_block_percent', $node->getDiskHardBlockPercent());
        $protectionThreshold = (int) $request->request->get('node_disk_protection_threshold_percent', $node->getNodeDiskProtectionThresholdPercent());

        if ($scanInterval < 60) {
            return $this->renderNodesTable(null, 'Scan interval must be at least 60 seconds.');
        }
        if ($warningPercent < 1 || $warningPercent > 99) {
            return $this->renderNodesTable(null, 'Warning threshold must be between 1 and 99 percent.');
        }
        if ($hardBlockPercent < 100) {
            return $this->renderNodesTable(null, 'Hard block threshold must be 100 percent or higher.');
        }
        if ($protectionThreshold < 1 || $protectionThreshold > 20) {
            return $this->renderNodesTable(null, 'Protect mode threshold must be between 1 and 20 percent.');
        }

        $previous = [
            'disk_scan_interval_seconds' => $node->getDiskScanIntervalSeconds(),
            'disk_warning_percent' => $node->getDiskWarningPercent(),
            'disk_hard_block_percent' => $node->getDiskHardBlockPercent(),
            'node_disk_protection_threshold_percent' => $node->getNodeDiskProtectionThresholdPercent(),
        ];

        $node->setDiskScanIntervalSeconds($scanInterval);
        $node->setDiskWarningPercent($warningPercent);
        $node->setDiskHardBlockPercent($hardBlockPercent);
        $node->setNodeDiskProtectionThresholdPercent($protectionThreshold);
        $this->entityManager->persist($node);

        $this->auditLogger->log($actor, 'node.disk.settings_updated', [
            'node_id' => $node->getId(),
            'previous' => $previous,
            'settings' => [
                'disk_scan_interval_seconds' => $node->getDiskScanIntervalSeconds(),
                'disk_warning_percent' => $node->getDiskWarningPercent(),
                'disk_hard_block_percent' => $node->getDiskHardBlockPercent(),
                'node_disk_protection_threshold_percent' => $node->getNodeDiskProtectionThresholdPercent(),
            ],
        ]);

        $this->entityManager->flush();

        return $this->renderNodesTable('Disk settings updated.');
    }

    #[Route(path: '/{id}/mail-settings', name: 'admin_nodes_mail_settings', methods: ['POST'])]
    public function updateMailSettings(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $metadata = $node->getMetadata() ?? [];
        $existingMetadata = $metadata;
        $errors = [];

        $mailHost = $this->normalizeOptionalString($request->request->get('mail_host'));
        $mailImapHost = $this->normalizeOptionalString($request->request->get('mail_imap_host'));
        $mailSmtpHost = $this->normalizeOptionalString($request->request->get('mail_smtp_host'));

        $imapPort = $this->parseOptionalPort($request->request->get('mail_imap_port'), $errors, 'IMAP');
        $smtpPort = $this->parseOptionalPort($request->request->get('mail_smtp_port'), $errors, 'SMTP');

        $imapEncryption = $this->normalizeOptionalString($request->request->get('mail_imap_encryption'));
        $smtpEncryption = $this->normalizeOptionalString($request->request->get('mail_smtp_encryption'));
        $allowedEncryptions = ['ssl_tls', 'starttls', 'none'];
        if ($imapEncryption !== null && !in_array($imapEncryption, $allowedEncryptions, true)) {
            $errors[] = 'IMAP encryption must be SSL/TLS, STARTTLS, or None.';
        }
        if ($smtpEncryption !== null && !in_array($smtpEncryption, $allowedEncryptions, true)) {
            $errors[] = 'SMTP encryption must be SSL/TLS, STARTTLS, or None.';
        }

        if ($errors !== []) {
            return $this->renderNodesTable(null, implode(' ', $errors));
        }

        $this->applyMetadataValue($metadata, 'mail_host', $mailHost);
        $this->applyMetadataValue($metadata, 'mail_imap_host', $mailImapHost);
        $this->applyMetadataValue($metadata, 'mail_smtp_host', $mailSmtpHost);
        $this->applyMetadataValue($metadata, 'mail_imap_port', $imapPort === null ? null : (string) $imapPort);
        $this->applyMetadataValue($metadata, 'mail_smtp_port', $smtpPort === null ? null : (string) $smtpPort);
        $this->applyMetadataValue($metadata, 'mail_imap_encryption', $imapEncryption);
        $this->applyMetadataValue($metadata, 'mail_smtp_encryption', $smtpEncryption);

        if ($metadata !== $existingMetadata) {
            $node->setMetadata($metadata === [] ? null : $metadata);

            $this->auditLogger->log($actor, 'node.mail_settings_updated', [
                'node_id' => $node->getId(),
                'mail_host' => $mailHost,
                'mail_imap_host' => $mailImapHost,
                'mail_smtp_host' => $mailSmtpHost,
                'mail_imap_port' => $imapPort,
                'mail_smtp_port' => $smtpPort,
                'mail_imap_encryption' => $imapEncryption,
                'mail_smtp_encryption' => $smtpEncryption,
            ]);

            $this->entityManager->flush();
        }

        return $this->renderNodesTable('Mail settings updated.');
    }

    #[Route(path: '/{id}/agent-settings', name: 'admin_nodes_agent_settings', methods: ['POST'])]
    public function updateAgentSettings(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if (!$this->csrf->isTokenValid(new CsrfToken('node-agent-settings-'.$id, (string) $request->request->get('_token', '')))) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $agentBaseUrl = trim((string) $request->request->get('agent_base_url', ''));
        $agentApiToken = trim((string) $request->request->get('agent_api_token', ''));
        $jobConcurrency = (int) $request->request->get('job_concurrency', $node->getJobConcurrency());
        $clearToken = $request->request->getBoolean('clear_agent_token');
        $instanceBaseDirsRaw = (string) $request->request->get('instance_base_dirs', '');

        try {
            ConfiguredAgentTarget::validate($agentBaseUrl);
        } catch (\InvalidArgumentException $exception) {
            return $this->renderNodesTable(null, $exception->getMessage());
        }

        $node->setAgentBaseUrl($agentBaseUrl !== '' ? $agentBaseUrl : null);
        $node->setJobConcurrency($jobConcurrency);

        if ($clearToken) {
            $node->clearAgentApiToken();
        } elseif ($agentApiToken !== '') {
            $node->setAgentApiToken($agentApiToken, $this->secretsCrypto);
        }

        $metadata = $node->getMetadata();
        $metadata = JsonArray::orEmpty($metadata);
        $baseDirResult = $this->parseInstanceBaseDirs($instanceBaseDirsRaw);
        if ($baseDirResult['errors'] !== []) {
            return $this->renderNodesTable(null, implode(' ', $baseDirResult['errors']));
        }
        if ($baseDirResult['dirs'] === []) {
            unset($metadata['instance_base_dirs']);
        } else {
            $metadata['instance_base_dirs'] = $baseDirResult['dirs'];
        }
        $node->setMetadata($metadata);

        $this->entityManager->flush();
        $this->auditLogger->log($actor, 'node.agent.settings_updated', [
            'node_id' => $node->getId(),
            'agent_base_url' => $agentBaseUrl !== '' ? $agentBaseUrl : null,
            'agent_api_token_updated' => $agentApiToken !== '' ? true : null,
            'agent_api_token_cleared' => $clearToken ?: null,
            'job_concurrency' => $node->getJobConcurrency(),
            'instance_base_dirs' => $baseDirResult['dirs'] !== [] ? $baseDirResult['dirs'] : null,
        ]);

        $connectivityError = $this->checkAgentConnectivity($node);

        return $this->renderNodesTable('Agent settings updated.', $connectivityError);
    }


    #[Route(path: '/{id}/rotate-secret', name: 'admin_nodes_rotate_secret', methods: ['POST'])]
    public function rotateSecret(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $secret = bin2hex(random_bytes(32));

        try {
            $secretPayload = $this->encryptionService->encrypt($secret);
        } catch (RuntimeException $exception) {
            return $this->renderNodesTable(null, sprintf(self::ENCRYPTION_CONFIG_ERROR, $exception->getMessage() . '.'));
        }

        $node->setSecretPayload($secretPayload);
        $this->entityManager->flush();

        $this->auditLogger->log($actor, 'node.agent.secret_rotated', [
            'node_id' => $node->getId(),
        ]);

        return $this->renderNodesTable(sprintf('Agent secret rotated for %s. New secret (update /etc/easywi/agent.conf): %s', $node->getId(), $secret));
    }

    #[Route(path: '/{id}/disk-protection-override', name: 'admin_nodes_disk_protection_override', methods: ['POST'])]
    public function updateDiskProtectionOverride(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $minutes = (int) $request->request->get('override_minutes', 0);
        $previousOverride = $node->getNodeDiskProtectionOverrideUntil();
        $overrideUntil = null;
        $notice = 'Disk protection override cleared.';

        if ($minutes > 0) {
            $overrideUntil = (new \DateTimeImmutable())->modify(sprintf('+%d minutes', $minutes));
            $notice = sprintf('Disk protection override active for %d minutes.', $minutes);
        }

        $node->setNodeDiskProtectionOverrideUntil($overrideUntil);
        $this->entityManager->persist($node);
        $this->auditLogger->log($actor, 'node.disk.protection_override_updated', [
            'node_id' => $node->getId(),
            'previous_override_until' => $previousOverride?->format(DATE_RFC3339),
            'override_until' => $overrideUntil?->format(DATE_RFC3339),
            'override_minutes' => $minutes,
        ]);
        $this->entityManager->flush();

        return $this->renderNodesTable($notice);
    }

    #[Route(path: '/update', name: 'admin_nodes_update_all', methods: ['POST'])]
    public function updateAgents(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $nodes = $this->agentRepository->findBy([], ['updatedAt' => 'DESC']);
        $channel = $this->updateSettingsService->getAgentChannel();
        $latestVersion = $this->releaseChecker->getLatestVersionForChannel($channel);
        if ($this->agentUpdatesRequirePanelProxy($nodes, $latestVersion)) {
            return $this->renderNodesTable($this->translateUpdateMessage('admin_updates_agent_private_proxy_blocked', $request->getLocale()));
        }
        $updateJobs = $this->buildUpdateJobIndex($nodes);

        $queued = $this->queueAgentUpdates($nodes, $latestVersion, $updateJobs, $actor);

        return $this->renderAgentUpdateNotice($request, $queued);
    }

    #[Route(path: '/rollout', name: 'admin_nodes_rollout', methods: ['POST'])]
    public function rolloutAgents(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $stageSize = max(1, (int) $request->request->get('stage_size', 5));
        $targetVersion = trim((string) $request->request->get('target_version', ''));
        $rollbackVersion = trim((string) $request->request->get('rollback_version', ''));

        $allNodes = $this->agentRepository->findBy([], ['updatedAt' => 'DESC']);
        $nodes = array_values(array_filter($allNodes, static fn ($node): bool => $node->getStatus() !== \App\Module\Core\Domain\Entity\Agent::STATUS_DECOMMISSIONED));
        $targetForProxyCheck = $rollbackVersion !== '' ? $rollbackVersion : ($targetVersion !== '' ? $targetVersion : null);
        if ($this->agentUpdatesRequirePanelProxy($nodes, $targetForProxyCheck)) {
            return $this->renderNodesTable($this->translateUpdateMessage('admin_updates_agent_private_proxy_blocked', $request->getLocale()));
        }
        $updateJobs = $this->buildUpdateJobIndex($nodes);
        $chunks = array_chunk($nodes, $stageSize);

        $queuedStages = 0;
        foreach ($chunks as $stageIndex => $stageNodes) {
            $queued = $this->queueAgentUpdates($stageNodes, $targetVersion !== '' ? $targetVersion : null, $updateJobs, $actor, [
                'stage' => $stageIndex + 1,
                'rollback_version' => $rollbackVersion !== '' ? $rollbackVersion : null,
                'version_pinned' => $targetVersion !== '',
            ]);
            if ($queued > 0) {
                $queuedStages++;
            }
        }

        return $this->renderNodesTable(sprintf('Rollout queued in %d stage(s) with stage size %d.', $queuedStages, $stageSize));
    }

    #[Route(path: '/{id}/update', name: 'admin_nodes_update_one', methods: ['POST'])]
    public function updateAgent(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $channel = $this->updateSettingsService->getAgentChannel();
        $latestVersion = $this->releaseChecker->getLatestVersionForChannel($channel);
        if ($this->agentUpdatesRequirePanelProxy([$node], $latestVersion)) {
            return $this->renderNodesTable($this->translateUpdateMessage('admin_updates_agent_private_proxy_blocked', $request->getLocale()));
        }
        $updateJobs = $this->buildUpdateJobIndex([$node]);
        $queued = $this->queueAgentUpdates([$node], $latestVersion, $updateJobs, $actor);

        return $this->renderAgentUpdateNotice($request, $queued);
    }

    #[Route(path: '/{id}/update-check', name: 'admin_nodes_update_check', methods: ['POST'])]
    public function updateCheck(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $job = new Job('server.update.check', [
            'agent_id' => $node->getId(),
        ]);
        $this->entityManager->persist($job);
        $this->auditLogger->log($actor, 'node.server_update_check_queued', [
            'node_id' => $node->getId(),
            'job_id' => $job->getId(),
        ]);
        $this->entityManager->flush();

        return $this->renderNodesTable('Update check queued.');
    }

    #[Route(path: '/{id}/update-run', name: 'admin_nodes_update_run', methods: ['POST'])]
    public function updateRun(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $job = new Job('server.update.run', [
            'agent_id' => $node->getId(),
        ]);
        $this->entityManager->persist($job);
        $this->auditLogger->log($actor, 'node.server_update_run_queued', [
            'node_id' => $node->getId(),
            'job_id' => $job->getId(),
        ]);
        $this->entityManager->flush();

        return $this->renderNodesTable('Update run queued.');
    }

    #[Route(path: '/{id}/reboot', name: 'admin_nodes_reboot', methods: ['POST'])]
    public function reboot(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $job = new Job('server.reboot.run', [
            'agent_id' => $node->getId(),
        ]);
        $this->entityManager->persist($job);
        $this->auditLogger->log($actor, 'node.reboot_queued', [
            'node_id' => $node->getId(),
            'job_id' => $job->getId(),
        ]);
        $this->entityManager->flush();

        return $this->renderNodesTable('Reboot queued.');
    }

    #[Route(path: '/{id}/reboot-check', name: 'admin_nodes_reboot_check', methods: ['POST'])]
    public function rebootCheck(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $job = new Job('server.reboot.check_required', [
            'agent_id' => $node->getId(),
        ]);
        $this->entityManager->persist($job);
        $this->auditLogger->log($actor, 'node.reboot_check_queued', [
            'node_id' => $node->getId(),
            'job_id' => $job->getId(),
        ]);
        $this->entityManager->flush();

        return $this->renderNodesTable('Reboot check queued.');
    }

    #[Route(path: '/{id}/delete', name: 'admin_nodes_delete', methods: ['POST'])]
    public function deleteNode(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $usage = $this->buildNodeUsage($node);
        $usageMessage = $this->formatNodeUsageMessage($usage);
        if ($usageMessage !== null) {
            return $this->renderNodesTable(null, $usageMessage);
        }

        $confirmId = trim((string) $request->request->get('confirm_id', ''));
        if ($confirmId !== $node->getId()) {
            return $this->renderNodesTable(null, 'Deletion requires confirming the Agent ID.');
        }

        $this->decommissionNode($node);

        $this->auditLogger->log($actor, 'node.deleted', [
            'node_id' => $node->getId(),
            'name' => $node->getName(),
        ]);
        $this->entityManager->flush();

        return $this->renderNodesTable('Agent decommissioned. Tokens revoked and pending jobs cleaned up.');
    }

    #[Route(path: '/provision', name: 'admin_nodes_provision_all', methods: ['POST'])]
    public function provisionAll(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $nodes = $this->agentRepository->findBy([], ['updatedAt' => 'DESC']);
        $queued = $this->queueProvisionJobs($nodes, $actor);

        if ($queued['nodes'] === 0) {
            return $this->renderNodesTable(null, 'No nodes with assigned roles to provision.');
        }

        $notice = sprintf(
            'Provisioning queued for %d node%s (%d job%s).',
            $queued['nodes'],
            $queued['nodes'] === 1 ? '' : 's',
            $queued['jobs'],
            $queued['jobs'] === 1 ? '' : 's',
        );

        return $this->renderNodesTable($notice);
    }

    #[Route(path: '/{id}/provision', name: 'admin_nodes_provision_one', methods: ['POST'])]
    public function provisionNode(Request $request, string $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->agentRepository->find($id);
        if ($node === null) {
            return new Response('Node not found.', Response::HTTP_NOT_FOUND);
        }

        $queued = $this->queueProvisionJobs([$node], $actor);
        if ($queued['nodes'] === 0) {
            return $this->renderNodesTable(null, 'Assign at least one role before provisioning.');
        }

        $notice = sprintf(
            'Provisioning queued for %s (%d job%s).',
            $node->getName() ?? $node->getId(),
            $queued['jobs'],
            $queued['jobs'] === 1 ? '' : 's',
        );

        return $this->renderNodesTable($notice);
    }

    private function isAdmin(Request $request): bool
    {
        $actor = RequestActor::user($request);

        return $actor instanceof User && $actor->isAdmin();
    }

    /**
     * @param list<Agent> $nodes
     * @return array{total: int, online: int, stale: int, offline: int, decommissioned: int, updates: int,
     * latestVersion: null|string}
     */
    private function buildSummary(array $nodes, ?string $latestVersion): array
    {
        $summary = [
            'total' => count($nodes),
            'online' => 0,
            'stale' => 0,
            'offline' => 0,
            'decommissioned' => 0,
            'updates' => 0,
            'latestVersion' => $latestVersion,
        ];

        foreach ($nodes as $node) {
            $status = $this->resolveNodeStatus($node);
            if ($status === \App\Module\Core\Domain\Entity\Agent::STATUS_ACTIVE) {
                $summary['online']++;
            } elseif ($status === \App\Module\Core\Domain\Entity\Agent::STATUS_REGISTERED) {
                $summary['stale']++;
            } elseif ($status === \App\Module\Core\Domain\Entity\Agent::STATUS_DECOMMISSIONED) {
                $summary['decommissioned']++;
            } else {
                $summary['offline']++;
            }
            if ($status === \App\Module\Core\Domain\Entity\Agent::STATUS_DECOMMISSIONED) {
                continue;
            }

            if ($latestVersion !== null && $this->releaseChecker->isUpdateAvailable($node->getLastHeartbeatVersion(), $latestVersion) === true) {
                $summary['updates']++;
            }
        }

        return $summary;
    }

    private function renderAgentUpdateNotice(Request $request, int $queued): Response
    {
        if ($queued === 0) {
            return $this->renderNodesTable(error: $this->translateUpdateMessage('admin_updates_agents_nothing_queued', $request->getLocale()));
        }

        return $this->renderNodesTable($this->translateUpdateMessage('admin_updates_agents_notice_count', $request->getLocale(), ['%count%' => (string) $queued]));
    }

    private function renderNodesTable(?string $notice = null, ?string $error = null): Response
    {
        $nodes = $this->agentRepository->findBy([], ['updatedAt' => 'DESC']);
        $channel = $this->updateSettingsService->getAgentChannel();
        $latestVersion = $this->releaseChecker->getLatestVersionForChannel($channel);
        $updateJobs = $this->buildUpdateJobIndex($nodes);
        $serverUpdateJobs = $this->buildServerUpdateJobIndex($nodes);
        $ddosStatuses = $this->buildDdosStatusIndex($nodes);

        return new Response($this->twig->render('admin/nodes/_table.html.twig', [
            'nodes' => $this->normalizeNodes($nodes, $latestVersion, $updateJobs, $serverUpdateJobs, $ddosStatuses),
            'roleOptions' => self::ROLE_OPTIONS,
            'updateChannel' => $channel,
            'notice' => $notice,
            'error' => $error,
        ]));
    }

    private function renderRolesPage(\App\Module\Core\Domain\Entity\Agent $node, ?string $notice = null, ?string $error = null): Response
    {
        $channel = $this->updateSettingsService->getAgentChannel();
        $latestVersion = $this->releaseChecker->getLatestVersionForChannel($channel);
        $normalizedNodes = $this->normalizeNodes([$node], $latestVersion);
        $selectedNode = $normalizedNodes[0] ?? null;

        return new Response($this->twig->render('admin/nodes/roles.html.twig', [
            'selectedNode' => $selectedNode,
            'roleOptions' => self::ROLE_OPTIONS,
            'notice' => $notice,
            'error' => $error,
            'activeNav' => 'nodes',
        ]));
    }

    /**
     * @param \App\Module\Core\Domain\Entity\Agent[] $nodes
     * @return array{nodes: int, jobs: int}
     */
    private function queueProvisionJobs(array $nodes, User $actor): array
    {
        $queuedNodes = 0;
        $queuedJobs = 0;

        foreach ($nodes as $node) {
            $roles = $this->normalizeProvisionRoles($node->getRoles());
            if ($roles === []) {
                continue;
            }

            $queuedNodes++;
            foreach ($roles as $role) {
                $job = new Job('role.ensure_base', [
                    'agent_id' => $node->getId(),
                    'role' => $role,
                ]);
                $this->entityManager->persist($job);
                $queuedJobs++;
            }

            $this->auditLogger->log($actor, 'node.provision_queued', [
                'node_id' => $node->getId(),
                'roles' => $roles,
            ]);
        }

        if ($queuedJobs > 0) {
            $this->entityManager->flush();
        }

        return [
            'nodes' => $queuedNodes,
            'jobs' => $queuedJobs,
        ];
    }

    private function resolveNodeStatus(\App\Module\Core\Domain\Entity\Agent $node): string
    {
        return $node->resolveLifecycleStatus();
    }

    private function hasAdminSshKey(): bool
    {
        $qb = $this->userRepository->createQueryBuilder('user');
        $qb->select('COUNT(user.id)')
            ->andWhere('user.type IN (:types)')
            ->andWhere('user.adminSshPublicKey IS NOT NULL')
            ->andWhere('(user.adminSshKeyEnabled = true OR user.type = :superadmin)')
            ->setParameter('types', [UserType::Admin->value, UserType::Superadmin->value])
            ->setParameter('superadmin', UserType::Superadmin->value);

        return (int) $qb->getQuery()->getSingleScalarResult() > 0;
    }

    /**
     * @return array{dirs: array<int, string>, errors: array<int, string>}
     */
    private function parseInstanceBaseDirs(string $raw): array
    {
        $errors = [];
        $lines = preg_split('/\r?\n/', $raw) ?: [];
        $dirs = [];

        foreach ($lines as $line) {
            $candidate = trim($line);
            if ($candidate === '') {
                continue;
            }
            if (!str_starts_with($candidate, '/')) {
                $errors[] = sprintf('Instance base dir "%s" must be an absolute path.', $candidate);
                continue;
            }
            $dirs[$candidate] = true;
        }

        return [
            'dirs' => array_keys($dirs),
            'errors' => $errors,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function normalizeInstanceBaseDirs(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $dirs = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $candidate = trim($entry);
            if ($candidate === '' || !str_starts_with($candidate, '/')) {
                continue;
            }
            $dirs[$candidate] = true;
        }

        return array_keys($dirs);
    }

    /**
     * @param array<array-key, mixed> $metadata
     * @return array{available: bool, source1Available: bool, nativeTemplates: list<string>, directories: list<string>}
     */
    private function buildDepotCacheStatus(array $metadata): array
    {
        $directories = $this->normalizeDepotReflinkDirectories($metadata['gameserver_depot_reflink_dirs'] ?? null);
        $available = ($metadata[GameserverDepotCache::CAPABILITY] ?? false) === true && $directories !== [];

        return [
            'available' => $available,
            'source1Available' => $available && ($metadata[GameserverDepotCache::SOURCE1_CAPABILITY] ?? false) === true,
            'nativeTemplates' => $available ? GameserverDepotCache::reportedNativeTemplateKeys($metadata) : [],
            'directories' => $directories,
        ];
    }

    /** @return list<string> */
    private function normalizeDepotReflinkDirectories(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $directories = [];
        foreach (array_filter($value, 'is_string') as $directory) {
            $directory = trim($directory);
            if ($directory !== '' && !str_contains($directory, "\0") && !str_contains($directory, "\n") && !str_contains($directory, "\r")) {
                $directories[] = $directory;
            }
        }

        return array_values(array_unique($directories));
    }

    private function checkAgentConnectivity(Agent $node): ?string
    {
        try {
            $configuredTarget = ConfiguredAgentTarget::fromAgent($node);
        } catch (\InvalidArgumentException $exception) {
            return $exception->getMessage();
        }
        if ($configuredTarget === null) {
            return null;
        }
        $target = $configuredTarget->socketAddress();
        $agentBaseUrl = $node->getAgentBaseUrl();

        $errno = 0;
        $errstr = '';
        $connection = @stream_socket_client($target, $errno, $errstr, 2.0);

        if (!is_resource($connection)) {
            $details = $errstr !== '' ? $errstr : 'unknown error';
            return sprintf('Agent Base URL "%s" is not reachable from the panel (%s).', $agentBaseUrl, $details);
        }

        fclose($connection);

        return null;
    }

    /**
     * @return array{instances: int, webspaces: int, ts3_instances: int, ts6_instances: int, running_jobs:
     * int, running_agent_jobs: int}
     */
    private function buildNodeUsage(\App\Module\Core\Domain\Entity\Agent $node): array
    {
        return [
            'instances' => $this->instanceRepository->count(['node' => $node]),
            'webspaces' => $this->webspaceRepository->count(['node' => $node]),
            'ts3_instances' => $this->ts3InstanceRepository->count(['node' => $node]),
            'ts6_instances' => $this->ts6InstanceRepository->count(['node' => $node]),
            'running_jobs' => $this->jobRepository->countRunningByAgent($node->getId()),
            'running_agent_jobs' => $this->agentJobRepository->countRunningForNode($node->getId()),
        ];
    }

    /**
     * @param array{instances: int, webspaces: int, ts3_instances: int, ts6_instances: int, running_jobs: int, running_agent_jobs: int} $usage
     */
    private function hasNodeUsage(array $usage): bool
    {
        return array_sum($usage) > 0;
    }

    /**
     * @param array{instances: int, webspaces: int, ts3_instances: int, ts6_instances: int, running_jobs: int, running_agent_jobs: int} $usage
     */
    private function formatNodeUsageMessage(array $usage): ?string
    {
        $labels = [
            'instances' => 'game servers',
            'webspaces' => 'webspaces',
            'ts3_instances' => 'TS3 instances',
            'ts6_instances' => 'TS6 instances',
            'running_jobs' => 'running jobs',
            'running_agent_jobs' => 'running agent jobs',
        ];
        $parts = [];

        foreach ($usage as $key => $count) {
            if ($count > 0) {
                $label = $labels[$key] ?? $key;
                $parts[] = sprintf('%s (%d)', $label, $count);
            }
        }

        if ($parts === []) {
            return null;
        }

        return sprintf('Node cannot be deleted while it still has: %s.', implode(', ', $parts));
    }

    private function decommissionNode(\App\Module\Core\Domain\Entity\Agent $node): void
    {
        $node->markDecommissioned();
        $node->clearAgentApiToken();

        $this->cleanupNodeJobs($node);

        $firewallState = $this->firewallStateRepository->findOneBy(['node' => $node]);
        if ($firewallState !== null) {
            $this->entityManager->remove($firewallState);
        }

        $this->entityManager->createQueryBuilder()
            ->delete(AgentRegistrationToken::class, 'token')
            ->where('token.agentId = :agentId')
            ->setParameter('agentId', $node->getId())
            ->getQuery()
            ->execute();

        $this->entityManager->createQueryBuilder()
            ->delete(LogIndex::class, 'logIndex')
            ->where('logIndex.agent = :agent')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->getQuery()
            ->execute();

        $this->entityManager->createQueryBuilder()
            ->delete(PortAllocation::class, 'allocation')
            ->where('allocation.node = :agent')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->getQuery()
            ->execute();

        $this->entityManager->createQueryBuilder()
            ->delete(PortRange::class, 'range')
            ->where('range.node = :agent')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->getQuery()
            ->execute();

        $this->entityManager->createQueryBuilder()
            ->delete(PortBlock::class, 'block')
            ->where('block.pool IN (
                SELECT nodePool FROM ' . PortPool::class . ' nodePool WHERE nodePool.node = :agent
            )')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->getQuery()
            ->execute();

        $this->entityManager->createQueryBuilder()
            ->delete(PortPool::class, 'pool')
            ->where('pool.node = :agent')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->getQuery()
            ->execute();

        $this->entityManager->createQueryBuilder()
            ->delete(ShopProduct::class, 'product')
            ->where('product.node = :agent')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->getQuery()
            ->execute();

        $this->metricSampleRepository->createQueryBuilder('sample')
            ->delete()
            ->where('sample.agent = :agent')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->getQuery()
            ->execute();
    }

    private function cleanupNodeJobs(\App\Module\Core\Domain\Entity\Agent $node): void
    {
        $jobs = EntityQueryResult::all($this->jobRepository->createQueryBuilder('job')
            ->where('job.payload LIKE :agentPayload')
            ->andWhere('job.status IN (:statuses)')
            ->setParameter('agentPayload', '%"agent_id":"' . $node->getId() . '"%')
            ->setParameter('statuses', [JobStatus::Queued, JobStatus::Claimed, JobStatus::Running])
            ->getQuery(), Job::class);

        foreach ($jobs as $job) {
            $job->transitionTo(JobStatus::Cancelled);
            $job->recordFailure('agent_decommissioned', 'Agent decommissioned while job was still pending.');
        }

        $agentJobs = EntityQueryResult::all($this->agentJobRepository->createQueryBuilder('job')
            ->where('job.node = :agent')
            ->andWhere('job.status IN (:statuses)')
            ->setParameter('agent', QueryParameter::entityId($node->getId(), \App\Module\Core\Domain\Entity\Agent::class))
            ->setParameter('statuses', [AgentJobStatus::Queued, AgentJobStatus::Running])
            ->getQuery(), \App\Module\AgentOrchestrator\Domain\Entity\AgentJob::class);

        foreach ($agentJobs as $agentJob) {
            $agentJob->setErrorText('Agent decommissioned while job was pending.');
            $agentJob->markFinished(AgentJobStatus::Failed);
        }
    }

    /**
     * @param list<Agent> $nodes
     * @param array<string, Job> $updateJobs
     * @param array<string, Job> $serverUpdateJobs
     * @param array<string, \App\Module\Core\Domain\Entity\DdosStatus> $ddosStatuses
     * @return list<NodeView>
     */
    private function normalizeNodes(
        array $nodes,
        ?string $latestVersion,
        array $updateJobs = [],
        array $serverUpdateJobs = [],
        array $ddosStatuses = [],
    ): array {
        $now = new \DateTimeImmutable();

        return array_map(function (Agent $node) use ($latestVersion, $updateJobs, $serverUpdateJobs, $ddosStatuses, $now): array {
            $stats = $node->getLastHeartbeatStats() ?? [];
            $statStrings = JsonMap::strings($stats);
            $serviceStats = JsonArray::orEmpty($stats['services'] ?? null);
            $rebootRequired = self::optionalBoolean($stats['reboot_required'] ?? null);
            $osProvider = $statStrings['os_provider'] ?? null;
            $roles = $node->getRoles();
            $normalizedRoles = $this->normalizeRoles($roles);
            $currentVersion = $node->getLastHeartbeatVersion();
            if ($currentVersion === null || $currentVersion === '') {
                $statsVersion = $statStrings['version'] ?? null;
                if (is_string($statsVersion) && $statsVersion !== '') {
                    $currentVersion = $statsVersion;
                }
            }
            $updateJob = $updateJobs[$node->getId()] ?? null;
            $updateTarget = JsonMap::strings($updateJob?->getPayload() ?? [])['version'] ?? null;
            $serverUpdateJob = $serverUpdateJobs[$node->getId()] ?? null;
            $serverUpdateAvailable = null;
            $serverUpdateMessage = null;
            if ($serverUpdateJob instanceof Job) {
                $output = $serverUpdateJob->getResult()?->getOutput() ?? [];
                $outputStrings = JsonMap::strings($output);
                $serverUpdateMessage = $outputStrings['message'] ?? null;
                $updatesAvailableRaw = $outputStrings['updates_available'] ?? null;
                if (is_string($updatesAvailableRaw)) {
                    $normalized = strtolower($updatesAvailableRaw);
                    if (in_array($normalized, ['true', 'false'], true)) {
                        $serverUpdateAvailable = $normalized === 'true';
                    }
                }
            }

            $ddosStatus = $ddosStatuses[$node->getId()] ?? null;
            $diskStat = $this->nodeDiskProtectionService->getDiskStat($node);
            $diskProtectActive = $this->nodeDiskProtectionService->isProtectionActive($node, $now);
            $diskOverrideActive = $this->nodeDiskProtectionService->isOverrideActive($node, $now);
            $agentBaseUrl = $node->getAgentBaseUrl();
            $agentTokenConfigured = $node->getAgentApiTokenEncrypted() !== '';
            $metadata = $node->getMetadata() ?? [];
            $coreAccessMode = JsonMap::strings($metadata)['core_access_mode'] ?? null;
            $instanceBaseDirs = $this->normalizeInstanceBaseDirs($metadata['instance_base_dirs'] ?? null);
            $mailSettings = $this->normalizeMailSettings($metadata);
            $depotCache = $this->buildDepotCacheStatus($metadata);
            $usage = $this->buildNodeUsage($node);

            return [
                'id' => $node->getId(),
                'name' => $node->getName(),
                'roles' => $normalizedRoles,
                'roleKeys' => array_map('strtolower', $normalizedRoles),
                'depotCacheAvailable' => $depotCache['available'],
                'depotCacheSource1Available' => $depotCache['source1Available'],
                'depotCacheNativeTemplates' => $depotCache['nativeTemplates'],
                'depotReflinkDirectories' => $depotCache['directories'],
                'status' => $this->resolveNodeStatus($node),
                'health' => $this->resolveNodeStatus($node),
                'lastHeartbeatAt' => $node->getLastHeartbeatAt(),
                'lastSeenAt' => $node->getLastSeenAt(),
                'lastHeartbeatIp' => $node->getLastHeartbeatIp(),
                'lastHeartbeatVersion' => $currentVersion,
                'osProvider' => is_string($osProvider) ? $osProvider : null,
                'rebootRequired' => is_bool($rebootRequired) ? $rebootRequired : null,
                'services' => JsonArray::orEmpty($serviceStats),
                'serviceMapping' => [
                    'node' => $node->getName() ?? $node->getId(),
                    'agent_id' => $node->getId(),
                    'services' => [
                        'instances' => $usage['instances'],
                        'webspaces' => $usage['webspaces'],
                        'ts3_instances' => $usage['ts3_instances'],
                        'ts6_instances' => $usage['ts6_instances'],
                    ],
                ],
                'disk' => [
                    'free_bytes' => $diskStat['free_bytes'] ?? null,
                    'free_percent' => $diskStat['free_percent'] ?? null,
                    'free_human' => isset($diskStat['free_bytes']) ? $this->diskUsageFormatter->formatBytes($diskStat['free_bytes']) : null,
                    'checked_at' => $diskStat['checked_at'] ?? null,
                    'protect_active' => $diskProtectActive,
                    'override_active' => $diskOverrideActive,
                    'override_until' => $node->getNodeDiskProtectionOverrideUntil(),
                    'scan_interval' => $node->getDiskScanIntervalSeconds(),
                    'warning_percent' => $node->getDiskWarningPercent(),
                    'hard_block_percent' => $node->getDiskHardBlockPercent(),
                    'protect_threshold' => $node->getNodeDiskProtectionThresholdPercent(),
                ],
                'agent' => [
                    'base_url' => $agentBaseUrl !== '' ? $agentBaseUrl : null,
                    'token_configured' => $agentTokenConfigured,
                    'sftp_host_fingerprint' => $node->getSftpHostFingerprint(),
                    'job_concurrency' => $node->getJobConcurrency(),
                    'instance_base_dirs' => $instanceBaseDirs,
                ],
                'mail' => $mailSettings,
                'coreAccessMode' => is_string($coreAccessMode) ? $coreAccessMode : null,
                'updateAvailable' => $latestVersion === null ? null : $this->releaseChecker->isUpdateAvailable($currentVersion, $latestVersion),
                'latestVersion' => $latestVersion,
                'updatedAt' => $node->getUpdatedAt(),
                'ddos' => $ddosStatus === null ? null : [
                    'attackActive' => $ddosStatus->isAttackActive(),
                    'reportedAt' => $ddosStatus->getReportedAt(),
                    'mode' => $ddosStatus->getMode(),
                ],
                'updateJob' => $updateJob === null ? null : [
                    'id' => $updateJob->getId(),
                    'status' => $updateJob->getStatus()->value,
                    'createdAt' => $updateJob->getCreatedAt(),
                    'updatedAt' => $updateJob->getUpdatedAt(),
                    'resultStatus' => $updateJob->getResult()?->getStatus()->value,
                    'resultMessage' => $updateJob->getLastError() ?? $updateJob->getResult()?->getOutput()['message'] ?? null,
                    'targetVersion' => $updateTarget,
                    'versionConfirmed' => $updateJob->getStatus() === JobStatus::Succeeded && ReleaseVersion::compare($currentVersion, $updateTarget) === 0,
                ],
                'serverUpdate' => $serverUpdateJob === null ? null : [
                    'id' => $serverUpdateJob->getId(),
                    'type' => $serverUpdateJob->getType(),
                    'status' => $serverUpdateJob->getStatus()->value,
                    'createdAt' => $serverUpdateJob->getCreatedAt(),
                    'updatedAt' => $serverUpdateJob->getUpdatedAt(),
                    'resultStatus' => $serverUpdateJob->getResult()?->getStatus()->value,
                    'resultMessage' => $serverUpdateMessage,
                    'updatesAvailable' => $serverUpdateAvailable,
                ],
            ];
        }, $nodes);
    }

    /**
     * @param array<array-key, \App\Module\AgentOrchestrator\Domain\Entity\AgentJob> $jobs
     * @return array<int, array<string, mixed>>
     */
    private function normalizeAgentJobs(array $jobs): array
    {
        return array_map(static function (\App\Module\AgentOrchestrator\Domain\Entity\AgentJob $job): array {
            return [
                'id' => $job->getId(),
                'type' => $job->getType(),
                'status' => $job->getStatus()->value,
                'createdAt' => $job->getCreatedAt(),
                'startedAt' => $job->getStartedAt(),
                'finishedAt' => $job->getFinishedAt(),
                'logText' => $job->getLogText(),
                'errorText' => $job->getErrorText(),
                'retries' => $job->getRetries(),
            ];
        }, array_values($jobs));
    }

    private static function optionalBoolean(mixed $value): ?bool
    {
        return is_bool($value) ? $value : null;
    }

    private function normalizeOptionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        if ($value === '') {
            return null;
        }

        return $value;
    }

    /** @param list<string> $errors */
    private function parseOptionalPort(string|int|float|bool|null $value, array &$errors, string $label): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_numeric($value)) {
            $errors[] = sprintf('%s port must be numeric.', $label);
            return null;
        }

        $port = (int) $value;
        if ($port < 1 || $port > 65535) {
            $errors[] = sprintf('%s port must be between 1 and 65535.', $label);
            return null;
        }

        return $port;
    }

    private function applyMetadataValue(array &$metadata, string $key, ?string $value): void
    {
        if ($value === null || $value === '') {
            unset($metadata[$key]);
            return;
        }

        $metadata[$key] = $value;
    }

    /**
     * @return array{host: null|string, imap_host: null|string, smtp_host: null|string, imap_port: int|null,
     * smtp_port: int|null, imap_encryption: null|string, smtp_encryption: null|string}
     */
    private function normalizeMailSettings(array $metadata): array
    {
        $imapPort = is_numeric($metadata['mail_imap_port'] ?? null) ? (int) $metadata['mail_imap_port'] : null;
        $smtpPort = is_numeric($metadata['mail_smtp_port'] ?? null) ? (int) $metadata['mail_smtp_port'] : null;

        return [
            'host' => $this->normalizeOptionalString($metadata['mail_host'] ?? null),
            'imap_host' => $this->normalizeOptionalString($metadata['mail_imap_host'] ?? null),
            'smtp_host' => $this->normalizeOptionalString($metadata['mail_smtp_host'] ?? null),
            'imap_port' => $imapPort,
            'smtp_port' => $smtpPort,
            'imap_encryption' => $this->normalizeOptionalString($metadata['mail_imap_encryption'] ?? null),
            'smtp_encryption' => $this->normalizeOptionalString($metadata['mail_smtp_encryption'] ?? null),
        ];
    }

    /**
     * @param \App\Module\Core\Domain\Entity\Agent[] $nodes
     * @return array<string, \App\Module\Core\Domain\Entity\DdosStatus>
     */
    private function buildDdosStatusIndex(array $nodes): array
    {
        $statuses = $this->ddosStatusRepository->findByNodes($nodes);
        $index = [];
        foreach ($statuses as $status) {
            $index[$status->getNode()->getId()] = $status;
        }
        return $index;
    }

    /**
     * @param \App\Module\Core\Domain\Entity\Agent[] $nodes
     * @return array<string, Job>
     */
    private function buildUpdateJobIndex(array $nodes): array
    {
        if ($nodes === []) {
            return [];
        }

        $agentIds = array_map(static fn ($node): string => $node->getId(), $nodes);
        $limit = max(50, count($nodes) * 4);
        $jobs = array_merge(
            $this->jobRepository->findLatestByType('agent.update', $limit),
            $this->jobRepository->findLatestByType('agent.self_update', $limit),
        );
        usort($jobs, static function (Job $a, Job $b): int {
            return $b->getCreatedAt() <=> $a->getCreatedAt();
        });
        $index = [];

        foreach ($jobs as $job) {
            $payload = $job->getPayload();
            $agentId = is_string($payload['agent_id'] ?? null) ? $payload['agent_id'] : null;
            if ($agentId === null || $agentId === '') {
                continue;
            }

            if (!in_array($agentId, $agentIds, true)) {
                continue;
            }

            if (!array_key_exists($agentId, $index)) {
                $index[$agentId] = $job;
            }
        }

        return $index;
    }

    /**
     * @param \App\Module\Core\Domain\Entity\Agent[] $nodes
     * @return array<string, Job>
     */
    private function buildServerUpdateJobIndex(array $nodes): array
    {
        if ($nodes === []) {
            return [];
        }

        $agentIds = array_map(static fn ($node): string => $node->getId(), $nodes);
        $limit = max(50, count($nodes) * 4);
        $jobs = array_merge(
            $this->jobRepository->findLatestByType('server.update.check', $limit),
            $this->jobRepository->findLatestByType('server.update.run', $limit),
        );
        usort($jobs, static function (Job $a, Job $b): int {
            return $b->getCreatedAt() <=> $a->getCreatedAt();
        });

        $index = [];
        foreach ($jobs as $job) {
            $payload = $job->getPayload();
            $agentId = is_string($payload['agent_id'] ?? null) ? $payload['agent_id'] : null;
            if ($agentId === null || $agentId === '') {
                continue;
            }

            if (!in_array($agentId, $agentIds, true)) {
                continue;
            }

            if (!array_key_exists($agentId, $index)) {
                $index[$agentId] = $job;
            }
        }

        return $index;
    }

    /**
     * @param \App\Module\Core\Domain\Entity\Agent[] $nodes
     * @param array<string, Job> $existingJobs
     */
    private function queueAgentUpdates(array $nodes, ?string $latestVersion, array $existingJobs, User $actor, array $extraPayload = []): int
    {
        $queued = 0;
        $isVersionPinned = ($extraPayload['version_pinned'] ?? false) === true;

        foreach ($nodes as $node) {
            $existingJob = $existingJobs[$node->getId()] ?? null;
            $rollbackVersion = $this->normalizeOptionalString($extraPayload['rollback_version'] ?? null);
            $payload = $this->buildAgentUpdatePayload($node, $latestVersion, $rollbackVersion, $existingJob);
            if ($payload === null) {
                continue;
            }

            if ($extraPayload !== []) {
                $payload = array_merge($payload, $extraPayload);
            }

            if ($existingJob !== null) {
                if (in_array($existingJob->getStatus(), [JobStatus::Claimed, JobStatus::Running], true)) {
                    continue;
                }

                if ($existingJob->getStatus() === JobStatus::Queued) {
                    $existingPayload = $existingJob->getPayload();
                    $existingVersion = is_string($existingPayload['version'] ?? null) ? (string) $existingPayload['version'] : null;
                    $newVersion = is_string($payload['version'] ?? null) ? (string) $payload['version'] : null;

                    if ($isVersionPinned && $existingVersion !== $newVersion) {
                        $existingJob->transitionTo(JobStatus::Cancelled);
                    } elseif ($existingVersion !== null && $newVersion !== null
                        && $this->releaseChecker->isUpdateAvailable($existingVersion, $newVersion) === true) {
                        $existingJob->transitionTo(JobStatus::Cancelled);
                    } else {
                        continue;
                    }
                }
            }

            $job = new Job($this->resolveAgentUpdateJobType($node), $payload);
            $this->entityManager->persist($job);

            $this->auditLogger->log($actor, 'node.agent_update_queued', [
                'node_id' => $node->getId(),
                'job_id' => $job->getId(),
                'version' => $payload['version'],
                'asset_name' => $payload['asset_name'],
            ]);
            $queued++;
        }

        $this->entityManager->flush();
        return $queued;
    }

    /** @param array<int, \App\Module\Core\Domain\Entity\Agent> $nodes */
    private function agentUpdatesRequirePanelProxy(array $nodes, ?string $targetVersion): bool
    {
        foreach ($nodes as $node) {
            $releaseInfo = $this->resolveAgentReleaseInfo($node, $targetVersion);
            if ($releaseInfo !== null && $this->releaseChecker->releaseAssetRequiresPanelProxy($releaseInfo)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, string> $parameters */
    private function translateUpdateMessage(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'portal', $locale);
    }

    private function buildAgentUpdatePayload(\App\Module\Core\Domain\Entity\Agent $node, ?string $latestVersion, ?string $rollbackVersion = null, ?Job $existingJob = null): ?array
    {
        $currentVersion = $node->getLastHeartbeatVersion();

        $targetVersion = $rollbackVersion !== null && $rollbackVersion !== '' ? $rollbackVersion : $latestVersion;
        $releaseInfo = $this->resolveAgentReleaseInfo($node, $targetVersion);
        if ($releaseInfo === null) {
            return null;
        }

        $version = $releaseInfo['version'] ?? null;
        if (!is_string($version) || $version === '') {
            return null;
        }

        if ($rollbackVersion === null || $rollbackVersion === '') {
            if ($this->releaseChecker->isUpdateAvailable($currentVersion, $version) !== true) {
                return null;
            }
        }

        $lastFailedReason = null;
        if ($existingJob instanceof Job && $existingJob->getStatus() === JobStatus::Failed) {
            $lastFailedReason = $existingJob->getLastError() ?? $existingJob->getLastErrorCode();
        }

        return [
            'agent_id' => $node->getId(),
            'download_url' => $releaseInfo['download_url'],
            'checksums_url' => $releaseInfo['checksums_url'],
            'signature_url' => $releaseInfo['signature_url'] ?? null,
            'asset_name' => $releaseInfo['asset_name'],
            'version' => $version,
            'last_known_good_version' => $currentVersion,
            'previous_failed_reason' => $lastFailedReason,
            'rollout_pin' => $latestVersion !== null && $latestVersion !== '',
        ];
    }

    /** @return array<string, mixed>|null */
    private function resolveAgentReleaseInfo(\App\Module\Core\Domain\Entity\Agent $node, ?string $targetVersion): ?array
    {
        if ($node->getStatus() === Agent::STATUS_DECOMMISSIONED) {
            return null;
        }

        $stats = $node->getLastHeartbeatStats() ?? [];
        $os = strtolower(JsonMap::strings($stats)['os'] ?? '');
        $arch = strtolower(JsonMap::strings($stats)['arch'] ?? '');

        $assetName = $this->resolveAgentAssetName($os, $arch);
        if ($assetName === null) {
            return null;
        }

        return $this->releaseChecker->getReleaseAssetUrlsForChannel($assetName, $this->updateSettingsService->getAgentChannel(), $targetVersion);
    }

    private function resolveAgentAssetName(string $os, string $arch): ?string
    {
        if ($os === 'linux' && $arch === 'amd64') {
            return 'easywi-agent-linux-amd64.tar.gz';
        }

        if ($os === 'linux' && $arch === 'arm64') {
            return 'easywi-agent-linux-arm64.tar.gz';
        }

        if ($os === 'windows' && $arch === 'amd64') {
            return 'easywi-agent-windows-amd64.zip';
        }

        return null;
    }

    private function resolveAgentUpdateJobType(\App\Module\Core\Domain\Entity\Agent $node): string
    {
        $stats = $node->getLastHeartbeatStats() ?? [];
        $os = strtolower(JsonMap::strings($stats)['os'] ?? '');

        return $os === 'windows' ? 'agent.self_update' : 'agent.update';
    }

    /**
     * @param array<array-key, mixed> $roles
     * @return list<string>
     */
    private function normalizeRoles(array $roles): array
    {
        // Only show roles assigned in the panel. Heartbeat stats can contain
        // agent-local role files (for example TS3 after a service install), but
        // those must not be treated as configured node roles.
        return array_values(array_filter($roles, 'is_string'));
    }

    /**
     * @param array<array-key, mixed> $roles
     * @return string[]
     */
    private function normalizeRoleSelection(array $roles): array
    {
        $selected = array_fill_keys(array_map('strtolower', self::ROLE_OPTIONS), false);

        foreach ($roles as $role) {
            if (!is_string($role)) {
                continue;
            }

            $value = trim($role);
            if ($value === '') {
                continue;
            }

            $lower = strtolower($value);
            if (array_key_exists($lower, $selected)) {
                $selected[$lower] = true;
            }
        }

        $normalized = [];
        foreach (self::ROLE_OPTIONS as $option) {
            if ($selected[strtolower($option)] ?? false) {
                $normalized[] = $option;
            }
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $roles
     * @return string[]
     */
    private function normalizeProvisionRoles(array $roles): array
    {
        $normalized = array_values(array_unique(array_filter(array_map(static function ($role): ?string {
            if (!is_string($role)) {
                return null;
            }

            $value = trim($role);
            return $value !== '' ? $value : null;
        }, $roles))));

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $roles
     * @return string[]
     */
    private function extractUnknownRoles(array $roles): array
    {
        $allowed = array_map('strtolower', self::ROLE_OPTIONS);
        $unknown = [];

        foreach ($roles as $role) {
            if (!is_string($role)) {
                continue;
            }

            $value = trim($role);
            if ($value === '') {
                continue;
            }

            if (!in_array(strtolower($value), $allowed, true)) {
                $unknown[] = $value;
            }
        }

        return array_values(array_unique($unknown));
    }

    /**
     * @param string[] $current
     * @param string[] $next
     */
    private function rolesChanged(array $current, array $next): bool
    {
        $currentValues = array_values($current);
        $nextValues = array_values($next);
        sort($currentValues);
        sort($nextValues);

        return $currentValues !== $nextValues;
    }
}
