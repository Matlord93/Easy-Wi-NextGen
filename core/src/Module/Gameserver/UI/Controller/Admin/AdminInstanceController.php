<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Admin;

use App\Module\Gameserver\Application\GameserverGameSwitcher;
use App\Repository\QueryParameter;
use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Module\Core\Domain\Entity\InstanceMetricSample;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Application\DiskUsageFormatter;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InstanceSchedule;
use App\Module\Core\Domain\Entity\InstanceSftpCredential;
use App\Module\Core\Domain\Entity\InvoicePreferences;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\ShopOrder;
use App\Module\Core\Domain\Entity\ShopContract;
use App\Module\Gameserver\Application\GameserverMemoryBudget;
use App\Module\Core\Domain\Entity\ShopRental;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameServerInstallPathManager;
use App\Module\Gameserver\Application\GameserverDepotCache;
use App\Module\Gameserver\Application\GameserverSwitchCompatibility;
use App\Module\Gameserver\Application\GameserverSwitchPortReservation;
use App\Module\Gameserver\Application\InstanceInstallService;
use App\Module\Gameserver\Application\InstanceQueryService;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Gameserver\Infrastructure\Client\AgentGameServerClient;
use App\Module\Gameserver\Infrastructure\Client\AgentGameServerClientInterface;
use App\Module\Ports\Application\PortLeaseManagerInterface;
use App\Module\Ports\Domain\Entity\PortAllocation;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Module\Ports\Infrastructure\Repository\PortPoolRepositoryInterface;
use App\Repository\AgentRepositoryInterface;
use App\Repository\BackupScheduleRepository;
use App\Repository\InstanceMetricSampleRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InstanceScheduleRepository;
use App\Repository\InstanceSftpCredentialRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use App\Repository\TemplateRepository;
use App\Repository\UserRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/instances')]
final class AdminInstanceController
{
    private readonly ?GameServerInstallPathManager $installPathManager;
    private const DEFAULT_PORT_POOL_START = 27015;
    private const DEFAULT_PORT_POOL_END = 27115;
    private const DEFAULT_PORT_POOL_TAG = 'gameserver';
    private const DEFAULT_PORT_POOL_NAME = 'Gameserver Standard';

    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly InstanceMetricSampleRepository $instanceMetricSampleRepository,
        private readonly InstanceScheduleRepository $instanceScheduleRepository,
        private readonly BackupScheduleRepository $backupScheduleRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly TemplateRepository $templateRepository,
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly InstanceSftpCredentialRepositoryInterface $instanceSftpCredentialRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly DiskEnforcementService $diskEnforcementService,
        private readonly AppSettingsServiceInterface $appSettingsService,
        private readonly DiskUsageFormatter $diskUsageFormatter,
        private readonly InstanceInstallService $instanceInstallService,
        private readonly InstanceQueryService $instanceQueryService,
        private readonly AgentGameServerClientInterface $agentGameServerClient,
        private readonly PortPoolRepositoryInterface $portPoolRepository,
        private readonly PortLeaseManagerInterface $portLeaseManager,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly GameserverSwitchPortReservation $switchPorts,
        private readonly LockFactory $locks,
        private readonly GameserverDepotCache $depotCache,
        ?GameServerInstallPathManager $installPathManager = null,
        private readonly ?\App\Module\Gameserver\Application\MinecraftCatalogService $minecraftCatalog = null,
        private readonly ?\App\Module\Gameserver\Application\MinecraftPortReservations $minecraftReservations = null,
        private readonly ?\Symfony\Component\Security\Csrf\CsrfTokenManagerInterface $editorCsrf = null,
    ) {
        $this->installPathManager = $installPathManager;
    }

    #[Route(path: '', name: 'admin_instances', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $actor = RequestActor::panelAdmin($request);
        if ($actor === null) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        if ($actor->getType() === UserType::AdminStaff) {
            return $this->staffInventory($request);
        }

        $instances = $this->instanceRepository->findBy([], ['updatedAt' => 'DESC']);
        $filters = $this->extractTableFilters($request);
        $normalizedInstances = $this->normalizeInstances($instances, $this->buildSftpCredentialMap($instances));
        $normalizedInstances = $this->applyInstanceFilters($normalizedInstances, $filters);

        return new Response($this->twig->render('admin/instances/index.html.twig', [
            'instances' => $normalizedInstances,
            'summary' => $this->buildSummary($normalizedInstances),
            'ops' => $this->buildOpsSummary($normalizedInstances),
            'filters' => $filters,
            'activeNav' => 'game-instances',
            'createNotice' => $this->buildCreateNotice($request),
        ]));
    }

    private function staffInventory(Request $request): Response
    {
        $page = ApiReadPage::fromRequest($request);
        $rows = $this->instanceRepository->createQueryBuilder('gameInstance')
            ->select(
                'gameInstance.id AS id',
                'gameInstance.serverName AS server_name',
                'template.displayName AS game',
                'gameInstance.status AS status',
                'gameInstance.cpuLimit AS cpu_limit',
                'gameInstance.ramLimit AS ram_limit',
                'gameInstance.diskLimitBytes AS disk_limit_bytes',
            )
            ->join('gameInstance.template', 'template')
            ->orderBy('gameInstance.id', 'DESC')
            ->setFirstResult($page->offset)
            ->setMaxResults($page->limit + 1)
            ->getQuery()
            ->getScalarResult();

        return new Response($this->twig->render('admin/instances/staff-inventory.html.twig', [
            'instances' => array_slice($rows, 0, $page->limit),
            'limit' => $page->limit,
            'previous_offset' => $page->offset > 0 ? max(0, $page->offset - $page->limit) : null,
            'next_offset' => $page->nextOffset(count($rows)),
        ]), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    #[Route(path: '/new', name: 'admin_instances_new', methods: ['GET'])]
    public function new(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        return new Response($this->twig->render('admin/instances/new.html.twig', [
            'activeNav' => 'game-instances',
            'createNotice' => $this->buildCreateNotice($request),
        ]));
    }

    #[Route(path: '/provision', name: 'admin_instances_provision', methods: ['GET'])]
    public function provision(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        return new Response($this->twig->render('admin/instances/provision.html.twig', $this->provisionFormContext([
            'template_id' => $request->query->getInt('template_id'),
            'minecraft_version' => $request->query->getString('minecraft_version', ''),
        ]) + [
            'activeNav' => 'game-instances',
            'createNotice' => $this->buildCreateNotice($request),
        ]));
    }

    #[Route(path: '/table', name: 'admin_instances_table', methods: ['GET'])]
    public function table(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $instances = $this->instanceRepository->findBy([], ['updatedAt' => 'DESC']);
        $filters = $this->extractTableFilters($request);

        return $this->renderInstancesTable($instances, [], Response::HTTP_OK, $filters);
    }

    #[Route(path: '/form', name: 'admin_instances_form', methods: ['GET'])]
    public function form(Request $request): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        return new Response($this->twig->render('admin/instances/_form.html.twig', $this->provisionFormContext()));
    }

    #[Route(path: '', name: 'admin_instances_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) { return $this->createWithReservedPorts($request); }
        $input = $request->request->all();
        try { return $this->entityManager->wrapInTransaction(function () use ($request, $input): Response {
            // Serialize creation per node before reading free port ranges.
            if (trim((string) ($input['node_id'] ?? '')) === '') { return $this->createWithReservedPorts($request); }
            $this->entityManager->find(Agent::class, (string) ($input['node_id'] ?? ''), \Doctrine\DBAL\LockMode::PESSIMISTIC_WRITE);
            $response = $this->createWithReservedPorts($request);
            if ($response->getStatusCode() >= 400) { throw new \App\Module\Ports\Application\PortAllocationAborted($response); }
            return $response;
        }); }
        catch (\App\Module\Ports\Application\PortAllocationAborted $error) { return $error->response; }
        catch (\App\Module\Ports\Application\PortCheckUnavailable $error) {
            return new Response(
                htmlspecialchars($error->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
                Response::HTTP_SERVICE_UNAVAILABLE,
            );
        }
    }

    private function createWithReservedPorts(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $formData = $this->parsePayload($request);
        $customer = $formData['customer'];
        $template = $formData['template'];
        $node = $formData['node'];
        if ($customer === null || $template === null || $node === null) {
            if ($formData['errors'] === []) {
                $formData['errors'][] = 'Customer, template and node must exist.';
            }
            return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
        }

        if ($formData['errors'] !== []) {
            return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
        }

        $blockMessage = $this->diskEnforcementService->guardNodeProvisioning($node, new \DateTimeImmutable());
        if ($blockMessage !== null) {
            $formData['errors'][] = $blockMessage;
            return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
        }

        $formData['setup_vars'] = \App\Module\Gameserver\Application\MinecraftPortPlan::settings($template, $request->request->getBoolean('minecraft_rcon'), $request->request->getBoolean('minecraft_query'), $formData['setup_vars']);
        $requiredPorts = \App\Module\Gameserver\Application\MinecraftPortPlan::definitions($template, $formData['setup_vars'], $formData['gameserver_storage_mode']);
        $requiredCount = count($requiredPorts);
        $portBlock = $formData['port_block'];
        if ($portBlock !== null) {
            if (count($portBlock->getPorts()) < $requiredCount) {
                $formData['errors'][] = 'Port block does not contain enough ports.';

                return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
            }
            try { $this->portLeaseManager->assertAssignable($portBlock,$template); }
            catch (\App\Module\Ports\Application\PortCheckUnavailable $error) { throw $error; }
            catch (\RuntimeException $error) { $formData['errors'][]=$error->getMessage(); return $this->renderFormWithErrors($request,$formData,409); }
        }
        if ($portBlock === null && $requiredCount > 0) {
            $this->ensureDefaultPortPool($node, $actor);
            if ($formData['port_start'] !== null) {
                try {
                    $portBlock = $this->allocatePortBlockAt(
                        $node,
                        $customer,
                        $formData['port_start'],
                        $requiredCount,
                        $template,
                    );
                } catch (\RuntimeException | \InvalidArgumentException $exception) {
                    $formData['errors'][] = $exception->getMessage();
                    return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
                }
                if ($portBlock === null) {
                    $formData['errors'][] = 'Requested port does not match any enabled port pool.';
                    return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
                }
            } else {
                $portBlock = $this->allocatePortBlock($node, $customer, $requiredCount, $template);
            }
            if ($portBlock === null) {
                $formData['errors'][] = 'No free port blocks available on the selected node.';
                return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
            }
        }

        $instance = new Instance(
            $customer,
            $template,
            $node,
            $formData['cpu_limit'],
            $formData['ram_limit'],
            $formData['disk_limit'],
            $portBlock?->getId(),
            InstanceStatus::PendingSetup,
            InstanceUpdatePolicy::Manual,
        );

        try {
            $this->minecraftCatalog?->pinSelection($instance, trim((string) $request->request->get('minecraft_version', '')), trim((string) $request->request->get('minecraft_build', '')));
        } catch (\InvalidArgumentException $error) {
            $formData['errors'][] = $error->getMessage();
            return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
        }
        if ($this->minecraftCatalog?->channelFromResolver($instance) === 'bungeecord') {
            $backend = trim((string) $request->request->get('bungee_backend', ''));
            if (!preg_match('/^(?:[A-Za-z0-9.-]+|\[[0-9a-fA-F:]+\]):([0-9]{1,5})$/', $backend, $parts) || (int) $parts[1] < 1 || (int) $parts[1] > 65535) {
                $formData['errors'][] = 'BungeeCord requires a backend address (host:port).';
                return $this->renderFormWithErrors($request, $formData, Response::HTTP_BAD_REQUEST);
            }
            $formData['setup_vars']['BUNGEE_BACKEND'] = $backend;
        }
        $instance->setSlots($formData['current_slots']);
        $instance->setMaxSlots($formData['max_slots']);
        $instance->setCurrentSlots($formData['current_slots']);
        $instance->setServerName($formData['server_name'] !== '' ? $formData['server_name'] : null);
        $instance->setGslKey($formData['steam_gslt'] !== '' ? $formData['steam_gslt'] : null);
        $instance->setSteamAccount($formData['steam_login_mode'] === 'account' && $formData['steam_account'] !== '' ? $formData['steam_account'] : null);
        $instance->setInstanceBaseDir($formData['instance_base_dir']);
        $instance->setStorageMode($formData['gameserver_storage_mode']);
        if ($formData['setup_vars'] !== []) {
            $instance->setSetupVars($formData['setup_vars']);
        }

        $this->entityManager->persist($instance);
        if ($portBlock !== null && $this->minecraftCatalog?->channelFromResolver($instance) !== null) {
            $ports = $portBlock->getPorts(); $reservations = [];
            foreach ($requiredPorts as $index => $definition) {
                if (isset($ports[$index])) { $reservations[] = ['role' => $definition['name'], 'protocol' => $definition['protocol'], 'port' => $ports[$index]]; }
            }
            $this->minecraftReservations?->reserve($instance, $reservations);
        }

        if ($portBlock !== null) {
            $this->entityManager->persist($portBlock);
        }
        $this->entityManager->flush();

        $installPathDeferredReason = null;
        try {
            $this->installPathManager?->ensureInstallPath($instance);
        } catch (\Throwable $exception) {
            $installPathDeferredReason = 'INSTALL_PATH_SETUP_FAILED';
            $this->auditLogger->log($actor, 'instance.install_path_setup_failed', [
                'instance_id' => $instance->getId(),
                'customer_id' => $customer->getId(),
                'error' => $exception->getMessage(),
            ]);
        }

        if ($portBlock !== null) {
            $portBlock->assignInstance($instance);
            $this->entityManager->persist($portBlock);
            $this->auditLogger->log($actor, 'port_block.assigned', [
                'port_block_id' => $portBlock->getId(),
                'instance_id' => $instance->getId(),
                'customer_id' => $customer->getId(),
            ]);
        }

        $firewallJob = null;
        if ($portBlock !== null) {
            $ports = $portBlock->getPorts();
            if ($ports !== []) {
                $firewallJob = new Job('firewall.open_ports', [
                    'agent_id' => $node->getId(),
                    'instance_id' => (string) $instance->getId(),
                    'port_block_id' => $portBlock->getId(),
                    'ports' => implode(',', array_map('strval', $ports)),
                ]);
                $this->entityManager->persist($firewallJob);
            }
        }

        $installJob = null;
        $installDeferredReason = null;
        if ($installPathDeferredReason === null) {
            $installPreparation = $this->instanceInstallService->prepareInstall($instance);
        } else {
            $installPreparation = ['ok' => false, 'error_code' => $installPathDeferredReason];
        }
        if (($installPreparation['ok'] ?? false) === true) {
            $installPayload = [
                'instance_id' => (string) ($instance->getId() ?? ''),
                'customer_id' => (string) $customer->getId(),
                'node_id' => $node->getId(),
                'agent_id' => $node->getId(),
                'cpu_limit' => (string) $instance->getCpuLimit(),
                'ram_limit' => (string) $instance->getRamLimit(),
                'disk_limit' => (string) $instance->getDiskLimit(),
                'base_dir' => $instance->getInstanceBaseDir() ?? $this->appSettingsService->getInstanceBaseDir(),
            ];
            if ($instance->getInstallPath() !== null) {
                $installPayload['install_path'] = $instance->getInstallPath();
            }
            $installPayload = array_merge($installPayload, JsonArray::orEmpty($installPreparation['payload'] ?? null));

            $installJob = new Job('sniper.install', $installPayload);
            $this->entityManager->persist($installJob);
            $instance->setStatus(InstanceStatus::Provisioning);
            $this->entityManager->persist($instance);
        } else {
            $installDeferredReason = $installPreparation['error_code'] ?? 'INSTALL_PRECHECK_FAILED';
        }

        $this->auditLogger->log($actor, 'instance.created', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'template_id' => $template->getId(),
            'node_id' => $node->getId(),
            'cpu_limit' => $formData['cpu_limit'],
            'ram_limit' => $formData['ram_limit'],
            'disk_limit' => $formData['disk_limit'],
            'port_block_id' => $instance->getPortBlockId(),
            'firewall_job_id' => $firewallJob?->getId(),
            'install_job_id' => $installJob?->getId(),
            'install_deferred_reason' => $installDeferredReason,
        ]);

        $this->entityManager->flush();

        $redirectUrl = sprintf(
            '/admin/instances?created=%d&install=%s%s',
            EntityIdentifier::require($instance->getId()),
            $installJob !== null ? 'queued' : 'deferred',
            $installDeferredReason !== null ? '&install_reason=' . rawurlencode($installDeferredReason) : '',
        );

        if ($request->headers->get('HX-Request') === 'true') {
            $response = new Response('', Response::HTTP_NO_CONTENT);
            $response->headers->set('HX-Trigger', 'instances-changed');
            $response->headers->set('HX-Redirect', $redirectUrl);

            return $response;
        }

        return new Response('', Response::HTTP_SEE_OTHER, ['Location' => $redirectUrl]);
    }

    #[Route(path: '/customers', name: 'admin_instances_customers_create', methods: ['POST'])]
    public function createCustomer(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $formData = $this->parseCustomerPayload($request);
        if ($formData['errors'] !== []) {
            return $this->renderCustomerFormWithErrors($formData, Response::HTTP_BAD_REQUEST);
        }

        $customer = new User($formData['email'], UserType::Customer);
        $customer->setPasswordHash($this->passwordHasher->hashPassword($customer, $formData['password']));

        $this->entityManager->persist($customer);
        $preferences = new InvoicePreferences($customer, 'de_DE', true, true, 'manual', 'de');
        $this->entityManager->persist($preferences);
        $this->entityManager->flush();

        $this->auditLogger->log($actor, 'user.created', [
            'user_id' => $customer->getId(),
            'email' => $customer->getEmail(),
            'type' => $customer->getType()->value,
        ]);

        $this->entityManager->flush();

        $response = new Response($this->twig->render('admin/instances/_customer_form.html.twig', [
            'customerForm' => $this->buildCustomerFormContext([
                'success' => sprintf('Customer %s created.', $customer->getEmail()),
            ]),
        ]));
        $response->headers->set('HX-Trigger', 'instances-form-refresh');

        return $response;
    }

    #[Route(path: '/{id}/delete', name: 'admin_instances_delete_form', methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }
        if ($this->jobRepository->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
            return new Response($this->translator->trans('customer_game_switch_busy', [], 'portal'), Response::HTTP_CONFLICT);
        }

        $portBlock = null;
        if ($instance->getPortBlockId() !== null) {
            $portBlock = $this->portBlockRepository->find($instance->getPortBlockId());
            if ($portBlock !== null && $portBlock->getInstance()?->getId() === $instance->getId()) {
                $this->entityManager->remove($portBlock);
                $this->auditLogger->log($actor, 'port_block.deleted_with_instance', [
                    'port_block_id' => $portBlock->getId(),
                    'instance_id' => $instance->getId(),
                    'install_path' => $instance->getInstallPath(),
                    'customer_id' => $instance->getCustomer()->getId(),
                ]);
            }
        }

        $deleteJob = new Job('instance.delete', [
            'agent_id' => $instance->getNode()->getId(),
            'instance_id' => (string) $instance->getId(),
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'install_path' => $instance->getGameSwitchRoot() ?? $instance->getInstallPath(),
            'base_dir' => $instance->getInstanceBaseDir(),
        ]);
        $this->entityManager->persist($deleteJob);
        $this->removeDependentRecords($instance);
        $this->entityManager->remove($instance);

        $job = null;
        if ($portBlock !== null) {
            $ports = $portBlock->getPorts();
            if ($ports !== []) {
                $job = new Job('firewall.close_ports', [
                    'agent_id' => $instance->getNode()->getId(),
                    'instance_id' => (string) $instance->getId(),
                    'port_block_id' => $portBlock->getId(),
                    'ports' => implode(',', array_map('strval', $ports)),
                ]);
                $this->entityManager->persist($job);
            }
        }

        $this->auditLogger->log($actor, 'instance.deleted', [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'template_id' => $instance->getTemplate()->getId(),
            'node_id' => $instance->getNode()->getId(),
            'port_block_id' => $instance->getPortBlockId(),
            'firewall_job_id' => $job?->getId(),
            'delete_job_id' => $deleteJob->getId(),
        ]);

        $this->entityManager->flush();

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('HX-Trigger', 'instances-changed');

        return $response;
    }

    private function removeDependentRecords(Instance $instance): void
    {
        $this->entityManager->createQuery(sprintf('DELETE FROM %s schedule WHERE schedule.instance = :instance', InstanceSchedule::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();

        $this->entityManager->createQuery(sprintf('DELETE FROM %s allocation WHERE allocation.instance = :instance', PortAllocation::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();

        $this->entityManager->createQuery(sprintf('DELETE FROM %s rental WHERE rental.instance = :instance', ShopRental::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();

        $this->entityManager->createQuery(sprintf('UPDATE %s shopOrder SET shopOrder.instance = null WHERE shopOrder.instance = :instance', ShopOrder::class))
            ->setParameter('instance', QueryParameter::entityId($instance->getId(), \App\Module\Core\Domain\Entity\Instance::class))
            ->execute();
    }

    #[Route(path: '/{id}/sftp/provision', name: 'admin_instances_sftp_provision', methods: ['POST'])]
    public function provisionSftp(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }

        $credential = $this->instanceSftpCredentialRepository->findOneByInstance($instance);
        if ($credential === null) {
            $username = $this->buildSftpUsername($instance);
            $oneTimePassword = bin2hex(random_bytes(18));
            $credential = new InstanceSftpCredential($instance, $username, $this->encryptionService->encrypt($oneTimePassword));
            $credential->setRotatedAt(null);
            $credential->setExpiresAt((new \DateTimeImmutable('+15 minutes'))->setTimezone(new \DateTimeZone('UTC')));
            $credential->setRootPath($this->resolveSftpInstallPath($instance));
            $credential->markProvisioningPending();
            $this->entityManager->persist($credential);
            $this->entityManager->flush();

            $job = new Job('instance.sftp.credentials.reset', [
                'instance_id' => (string) $instance->getId(),
                'customer_id' => (string) $instance->getCustomer()->getId(),
                'agent_id' => $instance->getNode()->getId(),
                'node_id' => $instance->getNode()->getId(),
                'credential_id' => $credential->getId(),
                'username' => $username,
                'one_time_password_secret' => $this->encryptionService->encrypt($oneTimePassword),
                'install_path' => $this->resolveSftpInstallPath($instance),
                'base_dir' => $this->resolveSftpBaseDir($instance),
                'root_path' => $this->resolveSftpInstallPath($instance),
                'expires_at' => $credential->getExpiresAt()?->format(DATE_RFC3339),
                'os_type' => $this->resolveAgentOsType($instance),
                'preferred_backend' => $this->resolveAgentOsType($instance) === 'windows' ? 'WINDOWS_OPENSSH_SFTP' : 'PROFTPD_SFTP',
                'rotate' => true,
            ]);
            $this->entityManager->persist($job);

            $this->auditLogger->log($actor, 'instance.sftp.credentials.reset_requested', [
                'instance_id' => $instance->getId(),
                'customer_id' => $instance->getCustomer()->getId(),
                'job_id' => $job->getId(),
                'username' => $username,
                'credential_id' => $credential->getId(),
                'rotate' => true,
            ]);
            $this->entityManager->flush();
        }

        $response = new Response('', Response::HTTP_NO_CONTENT);
        $response->headers->set('HX-Trigger', 'instances-changed');

        return $response;
    }

    #[Route(path: '/{id}/edit', name: 'admin_instances_edit', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function edit(Request $request, int $id): Response
    {
        if (!$this->isAdmin($request)) {
            return new Response('Forbidden', Response::HTTP_FORBIDDEN);
        }
        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new Response('Instance not found.', Response::HTTP_NOT_FOUND);
        }
        return $this->renderEditor($instance, [], $request->query->getBoolean('saved'));
    }

    /** @param list<string> $errors */
    private function renderEditor(Instance $instance, array $errors = [], bool $saved = false): Response
    {
        return new Response($this->twig->render('admin/instances/edit.html.twig', [
            'activeNav' => 'game-instances', 'instance' => $instance, 'errors' => $errors, 'saved' => $saved,
            'compatible_game_templates' => array_values(array_filter(
                $this->templateRepository->findBy([], ['displayName' => 'ASC', 'id' => 'ASC']),
                static fn (Template $template): bool => $template->getId() !== $instance->getTemplate()->getId()
                    && GameserverSwitchCompatibility::templatesCompatible($instance->getTemplate(), $template),
            )),
        ]), $errors === [] ? 200 : 422);
    }

    #[Route(path: '/{id}/allowed-games', name: 'admin_instances_allowed_games_save', requirements: ['id' => '\\d+'], methods: ['POST'])]
    public function updateAllowedGames(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }
        if ($this->editorCsrf === null || !$this->editorCsrf->isTokenValid(new \Symfony\Component\Security\Csrf\CsrfToken('admin_instance_edit_'.$id, $request->request->getString('_token')))) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $lock = $this->locks->createLock('gameserver.game_switch.'.$id);
        if (!$lock->acquire()) {
            return $this->renderEditor($instance, [$this->translator->trans('customer_game_switch_busy', [], 'portal')]);
        }
        try {
            $this->entityManager->refresh($instance);

            return $this->saveAllowedGames($request, $instance, $actor, $id);
        } finally {
            $lock->release();
        }
    }

    private function saveAllowedGames(Request $request, Instance $instance, User $actor, int $id): Response
    {
        if ($this->jobRepository->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $id) !== null) {
            return $this->renderEditor($instance, [$this->translator->trans('customer_game_switch_busy', [], 'portal')]);
        }

        $rawIds = $request->request->all()['allowed_game_template_ids'] ?? [];
        $ids = [];
        if (!is_array($rawIds)) {
            return $this->renderEditor($instance, [$this->translator->trans('allowed_games_invalid', [], 'panel_modules')]);
        }
        foreach ($rawIds as $rawId) {
            if ((!is_string($rawId) && !is_int($rawId)) || filter_var($rawId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                return $this->renderEditor($instance, [$this->translator->trans('allowed_games_invalid', [], 'panel_modules')]);
            }
            $ids[] = (int) $rawId;
        }
        $currentId = $instance->getTemplate()->getId();
        $ids = array_values(array_unique(array_filter($ids, static fn (int $templateId): bool => $templateId !== $currentId)));
        $templates = [];
        if ($ids !== []) {
            $stats = JsonMap::strings($instance->getNode()->getLastHeartbeatStats());
            $metadata = JsonMap::strings($instance->getNode()->getMetadata());
            if (strtolower($stats['os'] ?? $metadata['platform_family'] ?? $metadata['os'] ?? $metadata['os_type'] ?? 'linux') !== 'linux') {
                return $this->renderEditor($instance, [$this->translator->trans('allowed_games_linux_only', [], 'panel_modules')]);
            }
            $templates = $this->templateRepository->findBy(['id' => $ids]);
            if (count($templates) !== count($ids)) {
                return $this->renderEditor($instance, [$this->translator->trans('allowed_games_invalid', [], 'panel_modules')]);
            }
            $runtimeBudget = $this->rentalRuntimeBudget($instance);
            foreach ($templates as $template) {
                if ($runtimeBudget !== null && GameserverMemoryBudget::runtimeMiB($instance->getRamLimit(), JsonMap::strings($template->getInstallResolver())['type'] ?? '') > $runtimeBudget) {
                    return $this->renderEditor($instance, [$this->translator->trans('allowed_games_runtime_budget', [], 'panel_modules')]);
                }
                if (!GameserverSwitchCompatibility::templatesCompatible($instance->getTemplate(), $template)) {
                    return $this->renderEditor($instance, [$this->translator->trans('allowed_games_incompatible', [], 'panel_modules')]);
                }
            }
            if ($currentId === null) {
                return $this->renderEditor($instance, [$this->translator->trans('allowed_games_invalid', [], 'panel_modules')]);
            }
            $ids[] = $currentId;
            sort($ids, SORT_NUMERIC);
        }
        try {
            $this->entityManager->getConnection()->transactional(function () use ($instance, $actor, $templates, $ids): void {
                if ($templates !== []) {
                    $this->switchPorts->reserveForGames($instance, $templates);
                }
                $instance->setAllowedGameTemplateIds($ids);
                $this->entityManager->persist($instance);
                $this->auditLogger->log($actor, 'instance.allowed_games.updated', [
                    'instance_id' => $instance->getId(),
                    'allowed_game_template_ids' => $instance->getAllowedGameTemplateIds(),
                ]);
                $this->entityManager->flush();
            });
        } catch (\DomainException $exception) {
            return $this->renderEditor($instance, [$this->translator->trans($exception->getMessage(), [], 'portal')]);
        }

        return new \Symfony\Component\HttpFoundation\RedirectResponse('/admin/instances/'.$id.'/edit?saved=1');
    }

    private function rentalRuntimeBudget(Instance $instance): ?int
    {
        $order = $this->entityManager->getRepository(ShopOrder::class)->findOneBy(['instance' => $instance]);
        if ($order === null) {
            return null;
        }
        $contract = $this->entityManager->getRepository(ShopContract::class)->findOneBy(['order' => $order]);
        if ($contract === null) {
            return null;
        }
        $quote = $contract->getConfiguration();
        $recorded = filter_var($quote['runtime_ram_mib'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($recorded !== false) {
            return $recorded;
        }
        $originalId = filter_var($quote['template_id'] ?? $instance->getOriginalGameTemplateId(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $original = $originalId !== false ? $this->templateRepository->find($originalId) : null;
        $bookedRam = filter_var($quote['ram_mib'] ?? $instance->getRamLimit(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return GameserverMemoryBudget::runtimeMiB($bookedRam !== false ? $bookedRam : $instance->getRamLimit(), $original !== null ? (JsonMap::strings($original->getInstallResolver())['type'] ?? '') : '');
    }

    #[Route(path: '/{id}/edit', name: 'admin_instances_edit_save', requirements: ['id' => '\d+'], defaults: ['_panel_editor' => true], methods: ['POST'])]
    #[Route(path: '/{id}/resources', name: 'admin_instances_update_resources', methods: ['POST'])]
    public function updateResources(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }

        if ($request->attributes->getBoolean('_panel_editor') && ($this->editorCsrf === null || !$this->editorCsrf->isTokenValid(new \Symfony\Component\Security\Csrf\CsrfToken('admin_instance_edit_'.$id, $request->request->getString('_token'))))) {
            return new Response('Invalid CSRF token.', Response::HTTP_FORBIDDEN);
        }

        $errors = [];
        $cpuLimitValue = $request->request->get('cpu_limit');
        $ramLimitValue = $request->request->get('ram_limit');
        $diskLimitValue = $request->request->get('disk_limit');

        if (!is_numeric($cpuLimitValue) || !is_numeric($ramLimitValue) || !is_numeric($diskLimitValue)) {
            $errors[] = 'CPU, RAM, and disk limits must be numeric.';
        }

        $cpuLimit = is_numeric($cpuLimitValue) ? (int) $cpuLimitValue : 0;
        $ramLimit = is_numeric($ramLimitValue) ? (int) $ramLimitValue : 0;
        $diskLimit = is_numeric($diskLimitValue) ? (int) $diskLimitValue : 0;

        if ($cpuLimit <= 0 || $ramLimit <= 0 || $diskLimit <= 0) {
            $errors[] = 'CPU, RAM, and disk limits must be positive.';
        }

        if ($cpuLimit < $instance->getCpuLimit()) {
            $errors[] = 'CPU limit cannot be decreased from its current value.';
        }

        if ($ramLimit < $instance->getRamLimit()) {
            $errors[] = 'RAM limit cannot be decreased from its current value.';
        }

        if ($diskLimit < $instance->getDiskLimit()) {
            $errors[] = 'Disk limit cannot be decreased from its current value.';
        }

        $diskUsedMb = (int) ceil((float) $instance->getDiskUsedBytes() / 1024.0 / 1024.0);
        if ($diskLimit < $diskUsedMb) {
            $errors[] = sprintf('Disk limit cannot be set below current usage (%d MB).', $diskUsedMb);
        }

        if ($errors !== []) {
            if ($request->attributes->getBoolean('_panel_editor')) {
                return $this->renderEditor($instance, $errors);
            }
            $instances = $this->instanceRepository->findBy([], ['updatedAt' => 'DESC']);
            $filters = $this->resolveTableFilters($request);

            return $this->renderInstancesTable($instances, $errors, Response::HTTP_BAD_REQUEST, $filters);
        }

        $instance->setCpuLimit($cpuLimit);
        $instance->setRamLimit($ramLimit);
        $instance->setDiskLimit($diskLimit);
        $this->entityManager->persist($instance);

        $this->auditLogger->log($actor, 'instance.resources.updated', [
            'instance_id' => $instance->getId(),
            'customer_id' => $instance->getCustomer()->getId(),
            'cpu_limit' => $instance->getCpuLimit(),
            'ram_limit' => $instance->getRamLimit(),
            'disk_limit' => $instance->getDiskLimit(),
        ]);

        $this->entityManager->flush();
        if ($request->attributes->getBoolean('_panel_editor')) {
            return new \Symfony\Component\HttpFoundation\RedirectResponse('/admin/instances/'.$id.'/edit?saved=1');
        }


        $instances = $this->instanceRepository->findBy([], ['updatedAt' => 'DESC']);
        $filters = $this->resolveTableFilters($request);

        return $this->renderInstancesTable($instances, [], Response::HTTP_OK, $filters);
    }

    #[Route(path: '/{id}/shared-update', name: 'admin_instances_shared_update', methods: ['POST'])]
    public function sharedUpdate(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }
        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            return new Response($this->translator->trans('error_not_found'), Response::HTTP_NOT_FOUND);
        }
        if (!$instance->isSharedStorageEnabled()) {
            return new Response('Shared storage disabled for this instance.', Response::HTTP_BAD_REQUEST);
        }
        $template = $instance->getTemplate();
        $sharedKey = $this->resolveSharedKeyForInstance($instance);
        $updateCommand = $template->getUpdateCommand();
        if ($sharedKey === '' || trim($updateCommand) === '') {
            return new Response('Shared update is not available for this instance/template.', Response::HTTP_BAD_REQUEST);
        }
        $payload = [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) $instance->getCustomer()->getId(),
            'template_id' => (string) ($template->getId() ?? ''),
            'template_key' => $template->getGameKey(),
            'template_slug' => $template->getDisplayName(),
            'shared_key' => $sharedKey,
            'base_dir' => ($instance->getInstanceBaseDir() ?? ''),
            'update_command' => $updateCommand,
            'required_ports' => implode(',', $template->getRequiredPortLabels()),
        ];
        $job = new Job('sniper.shared_update', $payload);
        $this->entityManager->persist($job);
        $this->entityManager->flush();
        return new Response('', Response::HTTP_NO_CONTENT);
    }

    private function resolveSharedKeyForInstance(Instance $instance): string
    {
        $id = ($instance->getId() ?? 0);
        if ($id <= 0) {
            return '';
        }
        foreach ($this->jobRepository->findLatest(400) as $job) {
            $jobInstanceId = (int) ($job->getPayload()['instance_id'] ?? 0);
            if ($jobInstanceId !== $id) {
                continue;
            }
            $output = $job->getResult()?->getOutput() ?? [];
            $outputKey = trim((string) ($output['shared_key'] ?? ''));
            if ($outputKey !== '') {
                return $outputKey;
            }
            $payloadKey = trim((string) ($job->getPayload()['shared_key'] ?? ''));
            if ($payloadKey !== '') {
                return $payloadKey;
            }
        }

        return '';
    }

    /**
     * @return array{errors: list<string>, customer: \App\Module\Core\Domain\Entity\User|null, template:
     * \App\Module\Core\Domain\Entity\Template|null, node: \App\Module\Core\Domain\Entity\Agent|null,
     * cpu_limit: int, ram_limit: int, disk_limit: int, port_block:
     * \App\Module\Ports\Domain\Entity\PortBlock|null, max_slots: int, current_slots: int, customer_id:
     * null|scalar, template_id: null|scalar, node_id: string, port_block_id: scalar, port_start: int|null,
     * server_name: string, server_password: string, rcon_password: string, steam_gslt: string,
     * steam_login_mode: string, steam_account: string, steam_password: string, setup_vars:
     * array{SERVER_PASSWORD?: string, RCON_PASSWORD?: string, STEAM_PASSWORD?: string}, minecraft_version:
     * string, minecraft_build: string, minecraft_rcon: bool, minecraft_query: bool, bungee_backend: string,
     * instance_base_dir: string, gameserver_storage_mode: GameserverStorageMode}
     */
    private function parsePayload(Request $request): array
    {
        $errors = [];

        $customerId = $request->request->get('customer_id');
        $templateId = $request->request->get('template_id');
        $nodeId = (string) $request->request->get('node_id', '');
        $cpuLimitValue = $request->request->get('cpu_limit');
        $ramLimitValue = $request->request->get('ram_limit');
        $diskLimitValue = $request->request->get('disk_limit');
        $portBlockId = $request->request->get('port_block_id');
        $portStartValue = $request->request->get('port_start');
        $maxSlotsValue = $request->request->get('max_slots');
        $currentSlotsValue = $request->request->get('current_slots');
        $serverName = trim((string) $request->request->get('server_name', ''));
        $serverPassword = (string) $request->request->get('server_password', '');
        $rconPassword = (string) $request->request->get('rcon_password', '');
        $steamGslt = trim((string) $request->request->get('steam_gslt', ''));
        $steamLoginMode = (string) $request->request->get('steam_login_mode', 'anonymous');
        $steamAccount = trim((string) $request->request->get('steam_account', ''));
        $steamPassword = (string) $request->request->get('steam_password', '');
        $instanceBaseDir = trim((string) $request->request->get('instance_base_dir', ''));
        /** @var mixed $rawStorageMode */
        $rawStorageMode = $request->request->all()['gameserver_storage_mode'] ?? GameserverStorageMode::Auto->value;
        if (!in_array($rawStorageMode, [GameserverStorageMode::Auto->value, GameserverStorageMode::Shared->value], true)) {
            $errors[] = $this->translator->trans('admin_instances_shared_storage_invalid', [], 'portal');
        }
        $storageMode = $rawStorageMode === GameserverStorageMode::Shared->value ? GameserverStorageMode::Shared : GameserverStorageMode::Auto;

        if ($customerId === null || $templateId === null || $nodeId === '' || $cpuLimitValue === null || $ramLimitValue === null || $diskLimitValue === null) {
            $errors[] = 'Customer, template, node, and resource limits are required.';
        }

        if (!is_numeric($cpuLimitValue) || !is_numeric($ramLimitValue) || !is_numeric($diskLimitValue)) {
            $errors[] = 'CPU, RAM, and disk limits must be numeric.';
        }

        $cpuLimit = is_numeric($cpuLimitValue) ? (int) $cpuLimitValue : 0;
        $ramLimit = is_numeric($ramLimitValue) ? (int) $ramLimitValue : 0;
        $diskLimit = is_numeric($diskLimitValue) ? (int) $diskLimitValue : 0;

        if ($cpuLimit <= 0 || $ramLimit <= 0 || $diskLimit <= 0) {
            $errors[] = 'CPU, RAM, and disk limits must be positive.';
        }

        $minSlots = $this->appSettingsService->getGameserverMinSlots();
        $maxSlotsLimit = $this->appSettingsService->getGameserverMaxSlots();
        $defaultSlots = $this->appSettingsService->getGameserverDefaultSlots();
        $defaultSlots = max($minSlots, min($defaultSlots, $maxSlotsLimit));

        $maxSlots = $maxSlotsLimit;
        if ($maxSlotsValue !== null && $maxSlotsValue !== '') {
            if (!is_numeric($maxSlotsValue)) {
                $errors[] = 'Max slots must be numeric.';
            } else {
                $maxSlots = (int) $maxSlotsValue;
            }
        }

        $currentSlots = $defaultSlots;
        if ($currentSlotsValue !== null && $currentSlotsValue !== '') {
            if (!is_numeric($currentSlotsValue)) {
                $errors[] = 'Current slots must be numeric.';
            } else {
                $currentSlots = (int) $currentSlotsValue;
            }
        }

        if ($maxSlots < $minSlots) {
            $errors[] = 'Max slots must be greater than or equal to the minimum slots.';
        }

        if ($maxSlots > $maxSlotsLimit) {
            $errors[] = 'Max slots exceeds the allowed maximum.';
        }

        if ($currentSlots < $minSlots || $currentSlots > $maxSlots) {
            $errors[] = 'Current slots must be within the allowed range.';
        }

        $customer = $customerId !== null ? $this->userRepository->find($customerId) : null;
        if ($customer === null || $customer->getType() !== UserType::Customer) {
            $errors[] = 'Customer not found.';
        }

        $template = $templateId !== null ? $this->templateRepository->find($templateId) : null;
        if ($template === null) {
            $errors[] = 'Template not found.';
        }

        $node = $nodeId !== '' ? $this->agentRepository->find($nodeId) : null;
        if ($node === null) {
            $errors[] = 'Node not found.';
        }

        if ($instanceBaseDir === '' && $node !== null) {
            $instanceBaseDir = $this->resolveDefaultInstanceBaseDir($node);
        }
        if ($instanceBaseDir !== '' && !$this->isAbsolutePath($instanceBaseDir)) {
            $errors[] = 'Instance base dir must be an absolute path.';
        }

        if ($template !== null && $node !== null && !$this->isTemplateSupportedOnNode($template->getSupportedOs(), $node)) {
            $errors[] = 'Template does not support the selected node operating system.';
        }
        if ($storageMode === GameserverStorageMode::Shared && $template !== null && $node !== null
            && ($steamLoginMode === 'account' || !$this->depotCache->supportsNewSharedStorage($node, $template, $instanceBaseDir))) {
            $key = GameserverDepotCache::allowsNewSharedStorage($template)
                ? 'admin_instances_shared_storage_hint_unsupported'
                : 'admin_instances_shared_storage_size_unavailable';
            $errors[] = $this->translator->trans($key, [], 'portal');
        }

        $portBlock = null;
        if ($portBlockId !== null && $portBlockId !== '') {
            $portBlock = $this->portBlockRepository->find((string) $portBlockId);
            if ($portBlock === null) {
                $errors[] = 'Port block not found.';
            } elseif ($customer !== null && $portBlock->getCustomer()->getId() !== $customer->getId()) {
                $errors[] = 'Port block does not belong to customer.';
            } elseif ($portBlock->getInstance() !== null) {
                $errors[] = 'Port block is already assigned.';
            } elseif ($node !== null && $portBlock->getPool()->getNode()->getId() !== $node->getId()) {
                $errors[] = 'Port block does not belong to selected node.';
            }
        }

        $portStart = null;
        if ($portStartValue !== null && $portStartValue !== '') {
            if (!is_numeric($portStartValue)) {
                $errors[] = 'Port start must be numeric.';
            } else {
                $portStart = (int) $portStartValue;
                if ($portStart <= 0) {
                    $errors[] = 'Port start must be positive.';
                }
            }
        }

        if (!in_array($steamLoginMode, ['anonymous', 'account'], true)) {
            $steamLoginMode = 'anonymous';
        }

        if ($steamLoginMode === 'account') {
            if ($steamAccount === '') {
                $errors[] = 'Steam account username is required when using Steam login.';
            }
            if ($steamPassword === '') {
                $errors[] = 'Steam account password is required when using Steam login.';
            }
        }

        $setupVars = [];
        if ($serverPassword !== '') {
            $setupVars['SERVER_PASSWORD'] = $serverPassword;
        }
        if ($rconPassword !== '') {
            $setupVars['RCON_PASSWORD'] = $rconPassword;
        }
        if ($steamLoginMode === 'account' && $steamPassword !== '') {
            $setupVars['STEAM_PASSWORD'] = $steamPassword;
        }

        return [
            'errors' => $errors,
            'customer' => $customer,
            'template' => $template,
            'node' => $node,
            'cpu_limit' => $cpuLimit,
            'ram_limit' => $ramLimit,
            'disk_limit' => $diskLimit,
            'port_block' => $portBlock,
            'max_slots' => $maxSlots,
            'current_slots' => $currentSlots,
            'customer_id' => $customerId,
            'template_id' => $templateId,
            'node_id' => $nodeId,
            'port_block_id' => $portBlockId ?? '',
            'port_start' => $portStart,
            'server_name' => $serverName,
            'server_password' => $serverPassword,
            'rcon_password' => $rconPassword,
            'steam_gslt' => $steamGslt,
            'steam_login_mode' => $steamLoginMode,
            'steam_account' => $steamAccount,
            'steam_password' => $steamPassword,
            'setup_vars' => $setupVars,
            'minecraft_version' => trim((string) $request->request->get('minecraft_version', '')),
            'minecraft_build' => trim((string) $request->request->get('minecraft_build', '')),
            'minecraft_rcon' => $request->request->getBoolean('minecraft_rcon'),
            'minecraft_query' => $request->request->getBoolean('minecraft_query'),
            'bungee_backend' => trim((string) $request->request->get('bungee_backend', '')),
            'instance_base_dir' => $instanceBaseDir,
            'gameserver_storage_mode' => $storageMode,
        ];
    }

    private function buildFormContext(?array $override = null): array
    {
        $portPoolNotice = null;
        if ($this->portPoolRepository->count(['enabled' => true]) === 0) {
            $portPoolNotice = [
                'start' => self::DEFAULT_PORT_POOL_START,
                'end' => self::DEFAULT_PORT_POOL_END,
            ];
        }

        $data = [
            'customer_id' => '',
            'template_id' => '',
            'minecraft_version' => '', 'minecraft_build' => '', 'minecraft_rcon' => false, 'minecraft_query' => false, 'bungee_backend' => '',
            'node_id' => '',
            'cpu_limit' => 50,
            'ram_limit' => 4096,
            'disk_limit' => 20000,
            'port_block_id' => '',
            'port_start' => '',
            'current_slots' => $this->appSettingsService->getGameserverDefaultSlots(),
            'max_slots' => $this->appSettingsService->getGameserverMaxSlots(),
            'min_slots' => $this->appSettingsService->getGameserverMinSlots(),
            'max_slots_limit' => $this->appSettingsService->getGameserverMaxSlots(),
            'server_name' => '',
            'server_password' => '',
            'rcon_password' => '',
            'steam_gslt' => '',
            'steam_login_mode' => 'anonymous',
            'steam_account' => '',
            'steam_password' => '',
            'instance_base_dir' => $this->appSettingsService->getInstanceBaseDir(),
            'gameserver_storage_mode' => GameserverStorageMode::Auto->value,
            'instance_base_dirs' => $this->getKnownInstanceBaseDirs(),
            'errors' => [],
            'port_pool_notice' => $portPoolNotice,
            'action_url' => '/admin/instances',
            'submit_label' => 'admin_instances_submit',
        ];

        if ($override !== null) {
            $data = array_merge($data, $override);
        }

        $selectedNodeId = is_string($data['node_id'] ?? null) ? trim((string) $data['node_id']) : '';
        if ($selectedNodeId !== '' && trim((string) ($data['instance_base_dir'] ?? '')) === '') {
            $selectedNode = $this->agentRepository->find($selectedNodeId);
            if ($selectedNode instanceof Agent) {
                $data['instance_base_dir'] = $this->resolveDefaultInstanceBaseDir($selectedNode);
            }
        }

        $minimum = ScalarValue::integer($data['min_slots'], $this->appSettingsService->getGameserverMinSlots());
        $maximum = ScalarValue::integer($data['max_slots_limit'], $this->appSettingsService->getGameserverMaxSlots());
        $data['current_slots'] = max($minimum, min(ScalarValue::integer($data['current_slots'], $minimum), $maximum));
        $data['max_slots'] = max($minimum, min(ScalarValue::integer($data['max_slots'], $maximum), $maximum));

        return $data;
    }

    private function allocatePortBlockAt(Agent $node, User $customer, int $startPort, int $requiredCount, Template $template): ?PortBlock
    {
        $pools = \App\Module\Ports\Application\GamePortPoolPolicy::select($this->portPoolRepository->findBy(['node'=>$node]),$template);
        $endPort = $startPort + $requiredCount - 1;

        foreach ($pools as $pool) {
            if ($startPort < $pool->getStartPort() || $endPort > $pool->getEndPort()) {
                continue;
            }

            $blocks = $this->portLeaseManager->allocateBlocksInRange($pool, $customer, $startPort, $endPort, $requiredCount);
            return $blocks[0] ?? null;
        }

        return null;
    }

    /** @param array{gameserver_storage_mode: GameserverStorageMode, ...} $formData */
    private function renderFormWithErrors(Request $request, array $formData, int $status): Response
    {
        if ($request->headers->get('HX-Request') === 'true') {
            $status = Response::HTTP_OK;
        }

        return new Response($this->twig->render('admin/instances/_form.html.twig', $this->provisionFormContext([
                'customer_id' => $formData['customer_id'],
                'template_id' => $formData['template_id'],
                'minecraft_version' => $formData['minecraft_version'], 'minecraft_build' => $formData['minecraft_build'], 'minecraft_rcon' => $formData['minecraft_rcon'], 'minecraft_query' => $formData['minecraft_query'], 'bungee_backend' => $formData['bungee_backend'],
                'node_id' => $formData['node_id'],
                'cpu_limit' => $formData['cpu_limit'],
                'ram_limit' => $formData['ram_limit'],
                'disk_limit' => $formData['disk_limit'],
                'port_block_id' => $formData['port_block_id'],
                'port_start' => $formData['port_start'],
                'current_slots' => $formData['current_slots'],
                'max_slots' => $formData['max_slots'],
                'server_name' => $formData['server_name'],
                'server_password' => $formData['server_password'],
                'rcon_password' => $formData['rcon_password'],
                'steam_gslt' => $formData['steam_gslt'],
                'steam_login_mode' => $formData['steam_login_mode'],
                'steam_account' => $formData['steam_account'],
                'steam_password' => $formData['steam_password'],
                'instance_base_dir' => $formData['instance_base_dir'],
                'gameserver_storage_mode' => $formData['gameserver_storage_mode']->value,
                'errors' => $formData['errors'],
        ])), $status);
    }


    /**
     * @return array<int, \App\Module\Core\Domain\Entity\Template>
     */
    private function listDistinctTemplates(): array
    {
        $templates = $this->templateRepository->findBy([], ['displayName' => 'ASC', 'id' => 'ASC']);
        $distinct = [];

        foreach ($templates as $template) {
            $identity = strtolower(trim($template->getDisplayName())) . '::' . strtolower(trim($template->getGameKey()));
            if (!isset($distinct[$identity])) {
                $distinct[$identity] = $template;
                continue;
            }

            $current = $distinct[$identity];
            if (!$current->supportsSharedStorage() && $template->supportsSharedStorage()) {
                $distinct[$identity] = $template;
            }
        }

        return array_values($distinct);
    }

    private function provisionFormContext(?array $overrides = null): array
    {
        $templates = $this->listDistinctTemplates();
        $nodes = $this->agentRepository->findBy([], ['name' => 'ASC']);
        $defaultDirectories = [];
        foreach ($nodes as $node) {
            $defaultDirectories[$node->getId()] = $this->resolveDefaultInstanceBaseDir($node);
        }

        return [
            'customers' => $this->userRepository->findCustomers(),
            'nodes' => $nodes,
            'templates' => $templates,
            'minecraftCatalog' => $this->minecraftCatalog?->getUiCatalog() ?? [],
            'node_default_directories' => $defaultDirectories,
            'template_shared_directories' => $this->depotCache->sharedInstallationDirectories($nodes, $templates),
            'form' => $this->buildFormContext($overrides),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function getKnownInstanceBaseDirs(): array
    {
        $dirs = [$this->appSettingsService->getInstanceBaseDir()];
        $nodes = $this->agentRepository->findBy([], ['name' => 'ASC']);
        foreach ($nodes as $node) {
            $dirs = array_merge($dirs, $this->extractInstanceBaseDirs($node));
        }

        $unique = [];
        foreach ($dirs as $dir) {
            $normalized = trim($dir);
            if ($normalized === '' || isset($unique[$normalized])) {
                continue;
            }
            $unique[$normalized] = true;
        }

        return array_keys($unique);
    }

    /**
     * @return array<int, string>
     */
    private function extractInstanceBaseDirs(Agent $node): array
    {
        $metadata = $node->getMetadata();
        $dirs = is_array($metadata) ? ($metadata['instance_base_dirs'] ?? []) : [];
        if (!is_array($dirs)) {
            return [];
        }

        $normalized = [];
        foreach ($dirs as $dir) {
            if (!is_string($dir)) {
                continue;
            }
            $dir = trim($dir);
            if ($dir === '' || !$this->isAbsolutePath($dir)) {
                continue;
            }
            $normalized[$dir] = true;
        }

        return array_keys($normalized);
    }

    private function resolveDefaultInstanceBaseDir(Agent $node): string
    {
        $dirs = $this->extractInstanceBaseDirs($node);
        if ($dirs !== []) {
            return $dirs[0];
        }

        $nodeOs = $this->resolveNodeOs($node);
        if ($nodeOs === 'windows') {
            return 'C:\\Gameserver';
        }
        if ($nodeOs === 'linux') {
            return '/home';
        }

        return $this->appSettingsService->getInstanceBaseDir();
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[a-zA-Z]:\\\\/', $path) === 1;
    }

    private function resolveNodeOs(Agent $node): ?string
    {
        $metadata = $node->getMetadata();
        $metadataOs = is_array($metadata) ? strtolower(trim((string) ($metadata['os'] ?? ''))) : '';
        if ($metadataOs !== '') {
            return $metadataOs;
        }

        $stats = $node->getLastHeartbeatStats();
        $statsOs = is_array($stats) ? strtolower(trim((string) ($stats['os'] ?? ''))) : '';

        return $statsOs !== '' ? $statsOs : null;
    }

    /**
     * @param array<array-key, mixed> $supportedOs
     */
    private function isTemplateSupportedOnNode(array $supportedOs, Agent $node): bool
    {
        $normalizedOs = array_values(array_filter(array_map(static fn (mixed $value): string => strtolower(trim((string) $value)), $supportedOs)));
        if ($normalizedOs === []) {
            return true;
        }

        $nodeOs = $this->resolveNodeOs($node);
        if ($nodeOs === null) {
            return true;
        }

        return in_array($nodeOs, $normalizedOs, true);
    }

    /** @return array{errors: list<string>, email: string, password: string} */
    private function parseCustomerPayload(Request $request): array
    {
        $errors = [];
        $email = trim((string) $request->request->get('email', ''));
        $password = (string) $request->request->get('password', '');

        if ($email === '' || $password === '') {
            $errors[] = 'Email and password are required.';
        }

        if ($email !== '' && $this->userRepository->findOneByEmail($email) !== null) {
            $errors[] = 'Email already exists.';
        }

        return [
            'errors' => $errors,
            'email' => $email,
            'password' => $password,
        ];
    }

    private function buildCustomerFormContext(?array $override = null): array
    {
        $data = [
            'email' => '',
            'success' => null,
            'errors' => [],
        ];

        if ($override !== null) {
            $data = array_merge($data, $override);
        }

        return $data;
    }

    private function renderCustomerFormWithErrors(array $formData, int $status): Response
    {
        return new Response($this->twig->render('admin/instances/_customer_form.html.twig', [
            'customerForm' => $this->buildCustomerFormContext([
                'email' => $formData['email'],
                'errors' => $formData['errors'],
            ]),
        ]), $status);
    }

    private function allocatePortBlock(Agent $node, User $customer, int $requiredCount, Template $template): ?PortBlock
    {
        if ($requiredCount <= 0) {
            return null;
        }

        $pools = \App\Module\Ports\Application\GamePortPoolPolicy::select($this->portPoolRepository->findBy(['node' => $node]),$template);
        foreach ($pools as $pool) {
            try {
                return $this->portLeaseManager->allocateBlock($pool, $customer, $requiredCount);
            } catch (\RuntimeException $error) {
                if ($error instanceof \App\Module\Ports\Application\PortCheckUnavailable) { throw $error; }
                continue;
            }
        }

        return null;
    }

    private function ensureDefaultPortPool(Agent $node, User $actor): void
    {
        $pools = $this->portPoolRepository->findEnabledByNode($node);
        if ($pools !== []) {
            return;
        }

        $pool = new \App\Module\Ports\Domain\Entity\PortPool(
            $node,
            self::DEFAULT_PORT_POOL_NAME,
            self::DEFAULT_PORT_POOL_TAG,
            self::DEFAULT_PORT_POOL_START,
            self::DEFAULT_PORT_POOL_END,
            true,
        );
        $this->entityManager->persist($pool);
        $this->auditLogger->log($actor, 'port_pool.created', [
            'port_pool_id' => $pool->getId(),
            'node_id' => $node->getId(),
            'name' => $pool->getName(),
            'tag' => $pool->getTag(),
            'start_port' => $pool->getStartPort(),
            'end_port' => $pool->getEndPort(),
        ]);
        $this->entityManager->flush();
    }

    /**
     * @param array<array-key, Instance> $instances
     * @param array<int, InstanceSftpCredential> $sftpCredentials
     * @return list<array<string, mixed>>
     */
    private function normalizeInstances(array $instances, array $sftpCredentials): array
    {
        $portBlocks = $this->portBlockRepository->findByInstances($instances);
        $latestLifecycleJobs = $this->buildLatestLifecycleJobMap();
        $portBlockIndex = [];
        foreach ($portBlocks as $portBlock) {
            $assignedId = $portBlock->getInstance()?->getId();
            if ($assignedId !== null) {
                $portBlockIndex[$assignedId] = $portBlock;
            }
        }

        return array_map(function (Instance $instance) use ($sftpCredentials, $portBlockIndex, $latestLifecycleJobs): array {
            $instanceId = EntityIdentifier::require($instance->getId());
            $credential = $sftpCredentials[$instanceId] ?? null;
            $installStatus = $this->instanceInstallService->getInstallStatus($instance);
            $portBlock = $portBlockIndex[$instanceId] ?? null;
            $querySnapshot = $this->instanceQueryService->getSnapshot($instance, $portBlock, true);
            $runtimeState = $this->resolveRuntimeState($instance, $querySnapshot);
            $instanceMetric = $this->instanceMetricSampleRepository->findLatestForInstance($instance);
            $metricsRuntimeStatus = $this->inferRuntimeStatusFromMetrics($instanceMetric);
            $runtimeStatus = $runtimeState['status'] ?? $metricsRuntimeStatus;
            if ($runtimeStatus === InstanceStatus::Stopped->value && $metricsRuntimeStatus === InstanceStatus::Running->value
                && !in_array($querySnapshot['runtime_status'] ?? null, ['offline', 'crashed'], true)) {
                $runtimeStatus = InstanceStatus::Running->value;
            }
            $displayStatus = $this->resolveDisplayStatus($instance, $runtimeStatus);
            $latestLifecycleJob = $latestLifecycleJobs[($instance->getId() ?? 0)] ?? null;
            $bookedRamBytes = $instance->getRamLimit() * 1024 * 1024;
            $usedRamBytes = $instanceMetric?->getMemUsedBytes();

            return [
                'id' => $instance->getId(),
                'customer_id' => $instance->getCustomer()->getId(),
                'customer_email' => $instance->getCustomer()->getEmail(),
                'template_name' => $instance->getTemplate()->getDisplayName(),
                'server_name' => $instance->getServerName(),
                'game_key' => $instance->getTemplate()->getGameKey(),
                'node' => $instance->getNode()->getName() ?? $instance->getNode()->getId(),
                'cpu_limit' => $instance->getCpuLimit(),
                'ram_limit' => $instance->getRamLimit(),
                'booked_cpu_cores' => (float) $instance->getCpuLimit(),
                'booked_ram_bytes' => $bookedRamBytes,
                'booked_ram_mb' => $instance->getRamLimit(),
                'disk_limit' => $instance->getDiskLimit(),
                ...$this->diskUsageFormatter->describeInstance($instance),
                'disk_state' => $instance->getDiskState()->value,
                'status' => $instance->getStatus()->value,
                'display_status' => $displayStatus,
                'runtime_status' => $runtimeStatus,
                'runtime_status_reason' => $runtimeState['reason'],
                'runtime_status_error_code' => $runtimeState['error_code'],
                'runtime_status_last_checked_at' => $runtimeState['checked_at'],
                'latest_lifecycle_job_id' => $latestLifecycleJob?->getId(),
                'latest_lifecycle_job_type' => $latestLifecycleJob?->getType(),
                'latest_lifecycle_job_status' => $latestLifecycleJob?->getStatus()->value,
                'latest_lifecycle_job_error_code' => $latestLifecycleJob?->getLastErrorCode(),
                'instance_cpu_percent' => $instanceMetric?->getCpuPercent(),
                'instance_mem_used_bytes' => $usedRamBytes,
                'instance_mem_percent' => ($usedRamBytes !== null && $bookedRamBytes > 0) ? (((float) $usedRamBytes / (float) $bookedRamBytes) * 100.0) : null,
                'current_slots' => $instance->getCurrentSlots(),
                'max_slots' => $instance->getMaxSlots(),
                'lock_slots' => $instance->isLockSlots(),
                'created_at' => $instance->getCreatedAt(),
                'updated_at' => $instance->getUpdatedAt(),
                'sftp_username' => $credential?->getUsername(),
                'sftp_host' => $credential?->getHost() ?? $this->resolveSftpHost($instance),
                'sftp_port' => $credential?->getPort() ?? $this->appSettingsService->getSftpPort(),
                'sftp_expires_at' => $credential?->getExpiresAt(),
                'sftp_status' => $credential?->getStatus() ?? 'not_provisioned',
                'sftp_last_error' => $credential?->getLastErrorMessage() ?? $credential?->getLastErrorCode(),
                'sftp_ready' => $credential?->isProvisioned() ?? false,
                'ftp_supported' => false,
                'install_ready' => $installStatus['is_ready'] ?? false,
                'install_error_code' => $installStatus['error_code'] ?? null,
                'storage_mode' => $instance->getStorageMode()->value,
                'shared_storage_enabled' => $instance->isSharedStorageEnabled(),
                'shared_storage_key' => (string) (($latestLifecycleJob?->getResult()?->getOutput()['shared_key'] ?? $latestLifecycleJob?->getPayload()['shared_key'] ?? '')),
                'shared_storage_status' => (string) (($latestLifecycleJob?->getResult()?->getOutput()['shared_status'] ?? $latestLifecycleJob?->getResult()?->getOutput()['shared_result'] ?? '')),
                'shared_storage_last_update_at' => (string) (($latestLifecycleJob?->getResult()?->getOutput()['last_successful_update_at'] ?? '')),
                'shared_update_available' => ($instance->isSharedStorageEnabled() && trim((string) ($latestLifecycleJob?->getResult()?->getOutput()['shared_key'] ?? $latestLifecycleJob?->getPayload()['shared_key'] ?? '')) !== '' && trim($instance->getTemplate()->getUpdateCommand()) !== ''),
            ];
        }, array_values($instances));
    }

    /**
     * @return array<int, Job>
     */
    private function buildLatestLifecycleJobMap(): array
    {
        $types = [
            'instance.start',
            'instance.stop',
            'instance.restart',
            GameserverGameSwitcher::JOB_TYPE,
            'instance.reinstall',
            'instance.backup.create',
            'instance.backup.restore',
            'instance.config.apply',
            'instance.settings.update',
            'instance.addon.install',
            'instance.addon.update',
            'instance.addon.remove',
            'sniper.update',
            'sniper.shared_update',
        ];

        $map = [];
        foreach ($this->jobRepository->findLatest(400) as $job) {
            if (!in_array($job->getType(), $types, true)) {
                continue;
            }
            $instanceId = (int) ($job->getPayload()['instance_id'] ?? 0);
            if ($instanceId <= 0 || isset($map[$instanceId])) {
                continue;
            }
            $map[$instanceId] = $job;
        }

        return $map;
    }

    private function resolveDisplayStatus(Instance $instance, ?string $runtimeStatus): string
    {
        $status = $instance->getStatus();
        if (in_array($status, [InstanceStatus::PendingSetup, InstanceStatus::Provisioning, InstanceStatus::Suspended, InstanceStatus::Error], true)) {
            return $status->value;
        }

        if ($runtimeStatus === InstanceStatus::Running->value) {
            return InstanceStatus::Running->value;
        }

        if ($runtimeStatus === InstanceStatus::Stopped->value) {
            return InstanceStatus::Stopped->value;
        }

        return $status->value;
    }


    private function inferRuntimeStatusFromMetrics(?InstanceMetricSample $instanceMetric): ?string
    {
        if ($instanceMetric === null || $instanceMetric->getCollectedAt() < new \DateTimeImmutable('-90 seconds')) {
            return null;
        }
        $tasksCurrent = $instanceMetric->getTasksCurrent();
        $memUsedBytes = $instanceMetric->getMemUsedBytes();
        $cpuPercent = $instanceMetric->getCpuPercent();
        if (($tasksCurrent !== null && $tasksCurrent > 0)
            || ($memUsedBytes !== null && $memUsedBytes > 0)
            || ($cpuPercent !== null && $cpuPercent > 0.15)) {
            return InstanceStatus::Running->value;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $querySnapshot
     * @return array{status: ?string, reason: ?string, error_code: ?string, checked_at: string}
     */
    private function resolveRuntimeState(Instance $instance, array $querySnapshot): array
    {
        $checkedAt = (new \DateTimeImmutable())->format(DATE_ATOM);
        $observedRuntime = match ($querySnapshot['runtime_status'] ?? null) {
            'running', 'lan' => InstanceStatus::Running->value,
            'offline', 'crashed' => InstanceStatus::Stopped->value,
            default => null,
        };
        if ($observedRuntime !== null) {
            return ['status' => $observedRuntime, 'reason' => null, 'error_code' => null, 'checked_at' => $checkedAt];
        }

        $queryStatus = $this->normalizeQueryStatus($querySnapshot['status'] ?? null, $querySnapshot['result']['online'] ?? null);
        $hasFreshQueryStatus = $queryStatus === InstanceStatus::Running->value && $this->hasFreshQueryRuntimeStatus($querySnapshot);

        if ($hasFreshQueryStatus) {
            return [
                'status' => $queryStatus,
                'reason' => null,
                'error_code' => null,
                'checked_at' => $checkedAt,
            ];
        }

        try {
            $status = $this->agentGameServerClient->getInstanceStatus($instance);
        } catch (\Throwable $exception) {
            $message = strtolower(trim($exception->getMessage()));
            if (str_contains($message, 'not valid json') || str_contains($message, 'not a json object') || str_contains($message, 'syntax error')) {
                return [
                    'status' => null,
                    'reason' => null,
                    'error_code' => null,
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'status' => null,
                'reason' => sprintf('Agent status probe failed: %s', $exception->getMessage()),
                'error_code' => 'agent_status_probe_failed',
                'checked_at' => $checkedAt,
            ];
        }

        $runtimePayload = AgentGameServerClient::unwrapAgentEnvelope($status);
        $runtimeStatus = $this->normalizeRuntimeStatus(
            $runtimePayload['status'] ?? $runtimePayload['runtime_status'] ?? $runtimePayload['state'] ?? $runtimePayload['running_state'] ?? null,
            $runtimePayload['running'] ?? null,
            $runtimePayload['online'] ?? null,
        );
        if ($runtimeStatus === null) {
            if ($instance->getStatus() === InstanceStatus::Stopped) {
                return [
                    'status' => InstanceStatus::Stopped->value,
                    'reason' => null,
                    'error_code' => null,
                    'checked_at' => $checkedAt,
                ];
            }

            return [
                'status' => null,
                'reason' => 'Agent status response missing recognizable runtime status field.',
                'error_code' => 'agent_status_missing_field',
                'checked_at' => $checkedAt,
            ];
        }

        return [
            'status' => $runtimeStatus,
            'reason' => null,
            'error_code' => null,
            'checked_at' => $checkedAt,
        ];
    }


    /**
     * @param array<string, mixed> $querySnapshot
     */
    private function hasFreshQueryRuntimeStatus(array $querySnapshot): bool
    {
        $checkedAtRaw = $querySnapshot['checked_at'] ?? null;
        if (!is_string($checkedAtRaw) || trim($checkedAtRaw) === '') {
            return false;
        }

        try {
            $checkedAt = new \DateTimeImmutable($checkedAtRaw);
        } catch (\Throwable) {
            return false;
        }

        return $checkedAt >= new \DateTimeImmutable('-90 seconds');
    }

    private function normalizeRuntimeStatus(mixed $status, mixed $running = null, mixed $online = null): ?string
    {
        if (is_string($status)) {
            return match (strtolower(trim($status))) {
                'online', 'running', 'up' => InstanceStatus::Running->value,
                'offline', 'stopped', 'down' => InstanceStatus::Stopped->value,
                default => null,
            };
        }

        if (is_bool($running)) {
            return $running ? InstanceStatus::Running->value : InstanceStatus::Stopped->value;
        }

        if (is_bool($online)) {
            return $online ? InstanceStatus::Running->value : InstanceStatus::Stopped->value;
        }

        return null;
    }

    private function normalizeQueryStatus(mixed $value, mixed $onlineHint = null): ?string
    {
        if (is_string($value)) {
            $normalized = match (strtolower(trim($value))) {
                'online', 'running', 'up' => InstanceStatus::Running->value,
                'offline', 'stopped', 'down' => InstanceStatus::Stopped->value,
                default => null,
            };
            if ($normalized !== null) {
                return $normalized;
            }
        }

        if (is_bool($onlineHint)) {
            return $onlineHint ? InstanceStatus::Running->value : InstanceStatus::Stopped->value;
        }

        return null;
    }

    /**
     * @param Instance[] $instances
     *
     * @return array<int, InstanceSftpCredential>
     */
    private function buildSftpCredentialMap(array $instances): array
    {
        $credentials = $this->instanceSftpCredentialRepository->findByInstances($instances);
        $map = [];

        foreach ($credentials as $credential) {
            $instanceId = $credential->getInstance()->getId();
            if ($instanceId !== null) {
                $map[$instanceId] = $credential;
            }
        }

        return $map;
    }


    private function resolveSftpBaseDir(Instance $instance): string
    {
        $baseDir = trim(($instance->getInstanceBaseDir() ?? ''));
        if ($baseDir !== '') {
            return rtrim($baseDir, '/\\');
        }

        return rtrim($this->appSettingsService->getInstanceBaseDir(), '/\\') ?: '/srv';
    }

    private function resolveSftpInstallPath(Instance $instance): string
    {
        $installPath = trim((string) $instance->getInstallPath());
        if ($installPath !== '') {
            return $installPath;
        }

        return $this->resolveSftpBaseDir($instance) . '/gs' . (preg_replace('/[^a-z0-9]/i', '', (string) ($instance->getId() ?? 'instance')) ?? '');
    }

    private function resolveAgentOsType(Instance $instance): string
    {
        $stats = $instance->getNode()->getLastHeartbeatStats();
        $os = is_array($stats) && is_string($stats['os'] ?? null) ? strtolower((string) $stats['os']) : '';
        if ($os === 'windows') {
            return 'windows';
        }

        $metadata = $instance->getNode()->getMetadata();
        $metaOs = is_array($metadata) && is_string($metadata['os_type'] ?? null) ? strtolower((string) $metadata['os_type']) : '';

        return $metaOs !== '' ? $metaOs : 'linux';
    }

    private function resolveSftpHost(Instance $instance): ?string
    {
        $metadata = $instance->getNode()->getMetadata();
        $host = is_array($metadata) && is_string($metadata['sftp_host'] ?? null) ? trim((string) $metadata['sftp_host']) : '';
        if ($host !== '') {
            return $host;
        }

        $configuredHost = $this->appSettingsService->getSftpHost();
        return $configuredHost !== null && $configuredHost !== '' ? $configuredHost : $instance->getNode()->getLastHeartbeatIp();
    }

    private function buildSftpUsername(Instance $instance): string
    {
        return sprintf('sftp%d', EntityIdentifier::require($instance->getId()));
    }


    /**
     * @param list<array<string, mixed>> $instances
     * @return array{total: int, running: int, pending_setup: int, stopped: int, suspended: int,
     * provisioning: int, error: int}
     */
    private function buildSummary(array $instances): array
    {
        $summary = [
            'total' => count($instances),
            'running' => 0,
            'pending_setup' => 0,
            'stopped' => 0,
            'suspended' => 0,
            'provisioning' => 0,
            'error' => 0,
        ];

        foreach ($instances as $instance) {
            $fields = JsonMap::strings($instance);
            $status = $fields['display_status'] ?? $fields['status'] ?? null;
            if ($status === InstanceStatus::Running->value) {
                $summary['running']++;
            } elseif ($status === InstanceStatus::PendingSetup->value) {
                $summary['pending_setup']++;
            } elseif ($status === InstanceStatus::Stopped->value) {
                $summary['stopped']++;
            } elseif ($status === InstanceStatus::Suspended->value) {
                $summary['suspended'] = ($summary['suspended'] ?? 0) + 1;
            } elseif ($status === InstanceStatus::Provisioning->value) {
                $summary['provisioning']++;
            } elseif ($status === InstanceStatus::Error->value) {
                $summary['error']++;
            }
        }

        return $summary;
    }


    private function buildCreateNotice(Request $request): ?array
    {
        $created = $request->query->get('created');
        if ($created === null) {
            return null;
        }

        $installState = $request->query->getString('install', 'queued');
        $installReason = $request->query->getString('install_reason', '');

        if ($installState === 'queued') {
            return [
                'type' => 'success',
                'message' => sprintf('Instanz #%s wurde erstellt. Installation wurde automatisch gestartet.', $created),
            ];
        }

        $reasonHint = $installReason !== '' ? sprintf(' Grund: %s.', $installReason) : '';

        return [
            'type' => 'warning',
            'message' => sprintf('Instanz #%s wurde erstellt, aber die automatische Installation wartet auf Eingaben.%s', $created, $reasonHint),
        ];
    }

    /**
     * @param list<array<string, mixed>> $instances
     * @return array{offline_agents: int, disk_problem_instances: int, runtime_unknown_instances: int,
     * failed_jobs_by_error: array<string, int>, blocked_schedules: int}
     */
    private function buildOpsSummary(array $instances): array
    {
        $offlineAgents = [];
        $diskProblemCount = 0;
        $runtimeUnknownCount = 0;

        foreach ($instances as $instance) {
            if (($instance['disk_state'] ?? 'ok') !== 'ok') {
                $diskProblemCount++;
            }

            $runtimeStatus = (string) ($instance['runtime_status'] ?? '');
            if ($runtimeStatus === '' || $runtimeStatus === 'unknown') {
                $runtimeUnknownCount++;
            }

            if ((string) ($instance['runtime_status_error_code'] ?? '') === 'agent_status_probe_failed') {
                $offlineAgents[(string) ($instance['node'] ?? 'unknown')] = true;
            }
        }

        $failedJobs = [];
        foreach ($this->jobRepository->findLatest(300) as $job) {
            if ($job->getStatus()->value !== 'failed') {
                continue;
            }

            $errorCode = $job->getLastErrorCode() ?? 'unknown';
            $failedJobs[$errorCode] = ($failedJobs[$errorCode] ?? 0) + 1;
        }
        arsort($failedJobs);

        $blockedSchedules = 0;
        foreach ($this->instanceScheduleRepository->findBy([], ['updatedAt' => 'DESC'], 500) as $schedule) {
            if (!in_array($schedule->getLastStatus(), ['blocked', 'skipped'], true)) {
                continue;
            }
            $blockedSchedules++;
        }
        foreach ($this->backupScheduleRepository->findBy([], ['updatedAt' => 'DESC'], 500) as $schedule) {
            if (!in_array($schedule->getLastStatus(), ['blocked', 'skipped'], true)) {
                continue;
            }
            $blockedSchedules++;
        }

        return [
            'offline_agents' => count($offlineAgents),
            'disk_problem_instances' => $diskProblemCount,
            'runtime_unknown_instances' => $runtimeUnknownCount,
            'failed_jobs_by_error' => array_slice($failedJobs, 0, 5, true),
            'blocked_schedules' => $blockedSchedules,
        ];
    }

    private function isAdmin(Request $request): bool
    {
        $actor = RequestActor::user($request);
        return $actor instanceof User && $actor->isAdmin();
    }

    /**
     * @param array<array-key, Instance> $instances
     * @param array{q: string, status: string, node: string}|array{} $filters
     */
    private function renderInstancesTable(array $instances, array $errors = [], int $status = Response::HTTP_OK, array $filters = []): Response
    {
        $activeFilters = ['q' => $filters['q'] ?? '', 'status' => $filters['status'] ?? '', 'node' => $filters['node'] ?? ''];
        $normalized = $this->normalizeInstances($instances, $this->buildSftpCredentialMap($instances));
        $normalized = $this->applyInstanceFilters($normalized, $activeFilters);

        return new Response($this->twig->render('admin/instances/_table.html.twig', [
            'instances' => $normalized,
            'errors' => $errors,
            'filters' => $activeFilters,
        ]), $status);
    }

    /**
     * @return array{q: string, status: string, node: string}
     */
    private function extractTableFilters(Request $request): array
    {
        $status = strtolower(trim($request->query->getString('status', '')));
        $allowedStatus = array_map(static fn (InstanceStatus $value): string => $value->value, InstanceStatus::cases());
        if (!in_array($status, $allowedStatus, true)) {
            $status = '';
        }

        return [
            'q' => trim($request->query->getString('q', '')),
            'status' => $status,
            'node' => trim($request->query->getString('node', '')),
        ];
    }

    /**
     * @return array{q: string, status: string, node: string}
     */
    private function resolveTableFilters(Request $request): array
    {
        $filters = $this->extractTableFilters($request);
        if ($filters['q'] !== '' || $filters['status'] !== '' || $filters['node'] !== '') {
            return $filters;
        }

        $status = strtolower(trim((string) $request->request->get('status', '')));
        $allowedStatus = array_map(static fn (InstanceStatus $value): string => $value->value, InstanceStatus::cases());
        if (!in_array($status, $allowedStatus, true)) {
            $status = '';
        }

        return [
            'q' => trim((string) $request->request->get('q', '')),
            'status' => $status,
            'node' => trim((string) $request->request->get('node', '')),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $instances
     * @param array{q: string, status: string, node: string} $filters
     * @return list<array<string, mixed>>
     */
    private function applyInstanceFilters(array $instances, array $filters): array
    {
        $needle = strtolower(trim($filters['q']));
        $status = strtolower(trim($filters['status']));
        $node = strtolower(trim($filters['node']));

        return array_values(array_filter($instances, static function (array $instance) use ($needle, $status, $node): bool {
            if ($status !== '') {
                $displayStatus = strtolower((string) ($instance['display_status'] ?? $instance['status'] ?? ''));
                if ($displayStatus !== $status) {
                    return false;
                }
            }

            if ($node !== '' && !str_contains(strtolower((string) ($instance['node'] ?? '')), $node)) {
                return false;
            }

            if ($needle === '') {
                return true;
            }

            $haystacks = [
                strtolower((string) ($instance['id'] ?? '')),
                strtolower((string) ($instance['customer_email'] ?? '')),
                strtolower((string) ($instance['template_name'] ?? '')),
                strtolower((string) ($instance['server_name'] ?? '')),
                strtolower((string) ($instance['game_key'] ?? '')),
                strtolower((string) ($instance['node'] ?? '')),
            ];
            foreach ($haystacks as $haystack) {
                if ($haystack !== '' && str_contains($haystack, $needle)) {
                    return true;
                }
            }

            return false;
        }));
    }
}
