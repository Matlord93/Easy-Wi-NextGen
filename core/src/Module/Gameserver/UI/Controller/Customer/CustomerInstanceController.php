<?php

declare(strict_types=1);

namespace App\Module\Gameserver\UI\Controller\Customer;

use App\Infrastructure\Config\ScalarValue;
use App\Infrastructure\Config\JsonArray;
use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Domain\Entity\InstanceMetricSample;

use App\Infrastructure\Doctrine\EntityIdentifier;
use App\Infrastructure\Http\RequestActor;

use App\Infrastructure\Http\FlashMessages;

use App\Module\Core\Application\AppSettingsService;
use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Application\DiskUsageFormatter;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\SetupChecker;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InstanceSchedule;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\BackupTargetType;
use App\Module\Core\Domain\Enum\InstanceScheduleAction;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Core\UI\Api\ResponseEnvelopeFactory;
use App\Module\Core\UI\Api\ResponseEnvelopeFactoryInterface;
use App\Module\Gameserver\Application\Configuration\ValheimServerSetup;
use App\Module\Gameserver\Application\OpnsenseEndpoints;
use App\Module\Gameserver\Application\InstanceInstallService;
use App\Module\Gameserver\Application\InstanceJobPayloadBuilder;
use App\Module\Gameserver\Application\InstanceQueryService;
use App\Module\Gameserver\Application\GameServerPathResolver;
use App\Module\Gameserver\Application\MinecraftCatalogService;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Gameserver\Infrastructure\Client\AgentGameServerClient;
use App\Module\Gameserver\Infrastructure\Client\AgentGameServerClientInterface;
use App\Module\Ports\Infrastructure\Repository\PortAllocationRepository;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Repository\BackupDefinitionRepository;
use App\Repository\BackupRepository;
use App\Repository\BackupTargetRepository;
use App\Repository\GamePluginRepository;
use App\Repository\InstanceMetricSampleRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\InstanceScheduleRepository;
use App\Repository\JobRepositoryInterface;
use App\Security\CustomerSubaccountPolicy;
use App\Module\Gameserver\Application\GameserverGameSwitcher;
use Cron\CronExpression;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use App\Module\Core\Attribute\RequiresModule;

/**
 * @psalm-type CustomerRequirement = array{key: string, label: string, type: string, required: bool, scope: string, validation: mixed, helptext: string}
 * @psalm-type SetupMessages = array{vars?: array{errors?: array<string, string>, success?: string}, secrets?: array{errors?: array<string, string>, success?: string}}
 * @psalm-type NormalizedPort = array{name: string, port: int, protocol: string, bind_ip: string|null, is_auto: bool, purpose: string|null, created_at: string}
 */
#[Route(path: '/instances')]
#[RequiresModule('game')]
final class CustomerInstanceController
{
    public function __construct(
        private readonly InstanceRepositoryInterface $instanceRepository,
        private readonly InstanceScheduleRepository $instanceScheduleRepository,
        private readonly InstanceMetricSampleRepository $instanceMetricSampleRepository,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly PortAllocationRepository $portAllocationRepository,
        private readonly BackupDefinitionRepository $backupDefinitionRepository,
        private readonly BackupRepository $backupRepository,
        private readonly BackupTargetRepository $backupTargetRepository,
        private readonly JobRepositoryInterface $jobRepository,
        private readonly GamePluginRepository $gamePluginRepository,
        private readonly InstanceJobPayloadBuilder $instanceJobPayloadBuilder,
        private readonly InstanceQueryService $instanceQueryService,
        private readonly GameServerPathResolver $gameServerPathResolver,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly DiskEnforcementService $diskEnforcementService,
        private readonly DiskUsageFormatter $diskUsageFormatter,
        private readonly InstanceInstallService $instanceInstallService,
        private readonly MinecraftCatalogService $minecraftCatalogService,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly AgentGameServerClientInterface $agentGameServerClient,
        private readonly SetupChecker $setupChecker,
        private readonly AppSettingsServiceInterface $appSettingsService,
        private readonly ResponseEnvelopeFactoryInterface $responseEnvelopeFactory,
        private readonly EntityManagerInterface $entityManager,
        private readonly Environment $twig,
        private readonly OpnsenseEndpoints $opnsenseEndpoints,
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly \Symfony\Component\Security\Csrf\CsrfTokenManagerInterface $csrf,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '', name: 'customer_instances', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $customer = $this->requireCustomer($request);
        $instances = $this->instanceRepository->findByCustomer($customer);

        return new Response($this->twig->render('customer/instances/index.html.twig', [
            'instances' => $this->normalizeInstances($instances),
            'activeNav' => 'instances',
            'minecraftCatalog' => $this->minecraftCatalogService->getUiCatalog(),
        ]));
    }

    #[Route(path: '/disk-usage', name: 'customer_instances_disk_usage', methods: ['GET'], priority: 1)]
    public function listDiskUsage(Request $request): Response
    {
        $customer = $this->requireCustomer($request);
        $instances = $this->instanceRepository->findByCustomer($customer);
        $measurements = array_map(fn (Instance $instance): array => [
            'id' => $instance->getId(),
            'disk_state' => $instance->getDiskState()->value,
        ] + $this->diskUsageFormatter->describeInstance($instance), $instances);

        return new Response($this->twig->render('customer/instances/_disk_usage_summaries.html.twig', [
            'instances' => $measurements,
        ]), headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route(path: '/{id}', name: 'customer_instance_detail', methods: ['GET'])]
    public function show(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        $activeTab = $this->resolveTab($request->query->getString('tab', 'overview'));
        if (!CustomerSubaccountPolicy::allowsGameserverTab(RequestActor::user($request), $activeTab)) {
            throw new AccessDeniedHttpException();
        }
        $tabNotice = $this->resolveNoticeKey($request->query->getString('notice', ''));
        $tabError = $this->resolveErrorKey($request->query->getString('error', ''));

        return $this->renderInstanceDetail($instance, $customer, $activeTab, $tabNotice, $tabError, [], Response::HTTP_OK);
    }

    #[Route(path: '/{id}/overview', name: 'customer_instance_overview_page', methods: ['GET'])]
    public function overviewPage(Request $request, int $id): Response
    {
        return $this->renderNamedTabPage($request, $id, 'overview');
    }

    #[Route(path: '/{id}/disk-usage', name: 'customer_instance_disk_usage', methods: ['GET'])]
    public function diskUsage(Request $request, int $id): Response
    {
        $instance = $this->findCustomerInstance($this->requireCustomer($request), $id);

        return new Response($this->twig->render('customer/instances/_disk_usage.html.twig', [
            'instance' => ['id' => $id] + $this->diskUsageFormatter->describeInstance($instance),
        ]), headers: ['Cache-Control' => 'private, no-store']);
    }

    #[Route(path: '/{id}/console', name: 'customer_instance_console_page', methods: ['GET'])]
    public function consolePage(Request $request, int $id): Response
    {
        return $this->renderNamedTabPage($request, $id, 'console');
    }

    #[Route(path: '/{id}/backups', name: 'customer_instance_backups_page', methods: ['GET'])]
    public function backupsPage(Request $request, int $id): Response
    {
        return $this->renderNamedTabPage($request, $id, 'backups');
    }

    #[Route(path: '/{id}/tasks', name: 'customer_instance_tasks_page', methods: ['GET'])]
    public function tasksPage(Request $request, int $id): Response
    {
        return $this->renderNamedTabPage($request, $id, 'tasks');
    }

    #[Route(path: '/{id}/settings', name: 'customer_instance_settings_page', methods: ['GET'])]
    public function settingsPage(Request $request, int $id): Response
    {
        return $this->renderNamedTabPage($request, $id, 'settings');
    }

    #[Route(path: '/{id}/addons', name: 'customer_instance_addons_page', methods: ['GET'])]
    public function addonsPage(Request $request, int $id): Response
    {
        return $this->renderNamedTabPage($request, $id, 'addons');
    }

    #[Route(path: '/{id}/reinstall', name: 'customer_instance_reinstall_page', methods: ['GET'])]
    public function reinstallPage(Request $request, int $id): Response
    {
        return $this->renderNamedTabPage($request, $id, 'reinstall');
    }

    #[Route(path: '/{id}/setup/vars', name: 'customer_instance_setup_vars', methods: ['POST'])]
    public function saveSetupVars(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        if ($this->gameSwitchInProgress($id)) {
            return $this->redirectToTab($id, 'setup', null, 'customer_game_switch_busy');
        }

        if (\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::hasNativeStartup($instance->getTemplate()) && !$this->csrf->isTokenValid(new \Symfony\Component\Security\Csrf\CsrfToken('source-setup-'.$id, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('Ungültiger Formular-Token. Bitte die Seite neu laden.');
        }
        $requirements = $this->buildCustomerSetupRequirements($instance->getTemplate());
        $input = $request->request->all('vars');
        foreach (array_keys($input) as $key) {
            if (\App\Module\Gameserver\Application\Configuration\GameConfigurationFields::managed((string) $key)) {
                throw new AccessDeniedHttpException('IP-Adresse, Ports und gebuchte Ressourcen werden vom Panel verwaltet.');
            }
        }

        $errors = [];
        $setupVars = $instance->getSetupVars();
        $requestedSlots = null;

        foreach ($requirements['vars'] as $entry) {
            $key = $entry['key'];
            if (!array_key_exists($key, $input)) {
                continue;
            }

            if (!is_scalar($input[$key])) {
                $errors[$key] = 'Bitte einen einzelnen Wert eingeben.';
                continue;
            }
            $value = (string) $input[$key];
            if ($value === '' && !$entry['required']) {
                if ((\App\Module\Gameserver\Application\Configuration\SourceServerSetup::supports($instance->getTemplate()) && array_key_exists($key, \App\Module\Gameserver\Application\Configuration\SourceServerSetup::optionalArguments($instance->getTemplate()))) || array_key_exists($key, \App\Module\Gameserver\Application\Configuration\ValheimServerSetup::fields($instance->getTemplate()))) {
                    // An explicit empty optional argument disables inherited
                    // Steam/Workshop settings instead of restoring the default.
                    $setupVars[$key] = '';
                    if ('STEAM_GSLT' === $key) {
                        $instance->setGslKey(null);
                    }
                } else {
                    unset($setupVars[$key]);
                }
                continue;
            }

            if (\App\Module\Gameserver\Application\Configuration\GameConfigurationFields::slots($key)) {
                $slots = filter_var($value, FILTER_VALIDATE_INT);
                if (!is_int($slots) || $slots < 1 || $slots > $instance->getMaxSlots() || ($instance->isLockSlots() && $slots !== $instance->getCurrentSlots())) {
                    $errors[$key] = 'Spielerzahl überschreitet das gebuchte Limit.';
                    continue;
                }
                $requestedSlots = $slots;
            }

            if ($key === 'STEAM_LOGIN_MODE') {
                $value = strtolower(trim($value));
                if (!in_array($value, ['anonymous', 'account'], true)) {
                    $errors[$key] = 'customer_instances_setup_invalid_steam_login_mode';
                    continue;
                }
                $setupVars[$key] = $value;
                if ($value === 'anonymous') {
                    unset($setupVars['STEAM_PASSWORD']);
                    $instance->setSteamAccount(null);
                }
                continue;
            }

            $validationError = $this->setupChecker->validateRequirementValue($entry, $value);
            if ($validationError !== null) {
                $errors[$key] = $validationError;
                continue;
            }
            $native = array_replace(\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::startup($instance->getTemplate()->getGameKey(), $key), \App\Module\Gameserver\Application\Configuration\GameSetupProfiles::nativeStartupFields($instance->getTemplate())[$key] ?? []);
            $nativeValidation = JsonMap::fromValue($native['validation'] ?? null);
            if (null !== $nativeValidation && $nativeValidation !== $entry['validation']) {
                $nativeError = $this->setupChecker->validateRequirementValue(array_replace($entry, ['validation' => $nativeValidation, 'type' => $native['type'] ?? $entry['type']]), $value);
                if (null !== $nativeError) {
                    $errors[$key] = $nativeError;
                    continue;
                }
            }

            $setupVars[$key] = $entry['type'] === 'number' ? $value : $value;

            switch ($key) {
                case 'SERVER_NAME':
                    $instance->setServerName($value !== '' ? $value : null);
                    break;
                case 'STEAM_GSLT':
                    $instance->setGslKey($value !== '' ? $value : null);
                    break;
                case 'STEAM_ACCOUNT':
                    $instance->setSteamAccount($value !== '' ? $value : null);
                    break;
            }
        }

        if ($errors !== []) {
            return $this->renderSetupTab($instance, $customer, [
                'vars' => [
                    'errors' => $errors,
                ],
            ], Response::HTTP_BAD_REQUEST);
        }

        if (null !== $requestedSlots) {
            $instance->setCurrentSlots($requestedSlots);
        }
        $instance->setSetupVars($setupVars);
        $this->entityManager->persist($instance);
        $this->entityManager->flush();

        return $this->renderSetupTab($instance, $customer, [
            'vars' => [
                'success' => 'Variablen gespeichert.',
            ],
        ]);
    }

    #[Route(path: '/{id}/setup/secrets', name: 'customer_instance_setup_secrets', methods: ['POST'])]
    public function saveSetupSecrets(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        if ($this->gameSwitchInProgress($id)) {
            return $this->redirectToTab($id, 'setup', null, 'customer_game_switch_busy');
        }

        if (\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::hasNativeStartup($instance->getTemplate()) && !$this->csrf->isTokenValid(new \Symfony\Component\Security\Csrf\CsrfToken('source-setup-'.$id, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('Ungültiger Formular-Token. Bitte die Seite neu laden.');
        }
        $requirements = $this->buildCustomerSetupRequirements($instance->getTemplate());
        $input = $request->request->all('secrets');

        $errors = [];
        foreach ($requirements['secrets'] as $entry) {
            $key = $entry['key'];
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = is_scalar($input[$key]) ? (string) $input[$key] : '';
            if ($value === '') {
                if ($entry['required'] && !$instance->hasSetupSecret($key)) {
                    $errors[$key] = 'Value is required.';
                }
                continue;
            }

            $validationError = $this->setupChecker->validateRequirementValue($entry, $value);
            if ($validationError !== null) {
                $errors[$key] = $validationError;
                continue;
            }

            $nativeValidation = \App\Module\Gameserver\Application\Configuration\GameSetupProfiles::nativeStartupFields($instance->getTemplate())[$key]['validation'] ?? null;
            if (null !== $nativeValidation) {
                $nativeError = $this->setupChecker->validateRequirementValue(array_replace($entry, ['validation' => $nativeValidation]), $value);
                if (null !== $nativeError) {
                    $errors[$key] = $nativeError;
                    continue;
                }
            }

            $payload = $this->encryptionService->encrypt($value);
            $instance->setSetupSecret($key, $payload);
        }

        if ($errors !== []) {
            return $this->renderSetupTab($instance, $customer, [
                'secrets' => [
                    'errors' => $errors,
                ],
            ], Response::HTTP_BAD_REQUEST);
        }

        $this->entityManager->persist($instance);
        $this->entityManager->flush();

        return $this->renderSetupTab($instance, $customer, [
            'secrets' => [
                'success' => 'Secrets gespeichert.',
            ],
        ]);
    }

    #[Route(path: '/{id}/restart-planner', name: 'customer_instance_restart_planner', methods: ['POST'])]
    public function updateRestartPlanner(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);

        $cronExpression = trim((string) $request->request->get('cron_expression', ''));
        $timeZone = trim((string) $request->request->get('time_zone', 'UTC'));
        $enabled = $request->request->getBoolean('enabled');

        if ($enabled && $cronExpression === '') {
            return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'restart_planner', null, 'customer_instance_restart_planner_error_cron_required');
        }

        if ($enabled && !CronExpression::isValidExpression($cronExpression)) {
            return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'restart_planner', null, 'customer_instance_restart_planner_error_cron_invalid');
        }

        $timeZone = $timeZone === '' ? 'UTC' : $timeZone;
        try {
            new \DateTimeZone($timeZone);
        } catch (\Exception) {
            return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'restart_planner', null, 'customer_instance_restart_planner_error_timezone');
        }

        $schedule = $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, InstanceScheduleAction::Restart);
        if ($enabled) {
            if ($schedule === null) {
                $schedule = new InstanceSchedule(
                    $instance,
                    $customer,
                    InstanceScheduleAction::Restart,
                    $cronExpression,
                    $timeZone,
                    true,
                );
            } else {
                $schedule->update(InstanceScheduleAction::Restart, $cronExpression, $timeZone, true);
            }
            $this->entityManager->persist($schedule);
        } elseif ($schedule !== null) {
            $schedule->update(InstanceScheduleAction::Restart, $schedule->getCronExpression(), $schedule->getTimeZone(), false);
            $this->entityManager->persist($schedule);
        }

        $this->auditLogger->log(RequestActor::user($request), 'instance.restart.schedule_updated', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'cron_expression' => $schedule?->getCronExpression(),
            'time_zone' => $schedule?->getTimeZone(),
            'enabled' => $schedule?->isEnabled(),
        ]);

        $this->entityManager->flush();

        return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'restart_planner', 'customer_instance_restart_planner_saved', null);
    }

    #[Route(path: '/{id}/install', name: 'customer_instance_install', methods: ['POST'])]
    public function install(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        if ($this->gameSwitchInProgress($id)) {
            return $this->redirectToTab($id, 'setup', null, 'customer_game_switch_busy');
        }


        $blocked = $this->guardSetupRequirements($instance, SetupChecker::ACTION_INSTALL);
        if ($blocked !== null) {
            if ($this->prefersJsonResponse($request)) {
                return new JsonResponse(['error' => $blocked], JsonResponse::HTTP_CONFLICT);
            }
            return $this->renderInstanceCard($instance, null, $blocked);
        }

        $install = $this->instanceInstallService->prepareInstall($instance, $instance->isSharedStorageEnabled());
        if (!$install['ok']) {
            $installError = $this->resolveInstallErrorMessage($install['error_code'] ?? null);
            if ($this->prefersJsonResponse($request)) {
                return new JsonResponse([
                    'error' => $installError,
                    'error_code' => $install['error_code'] ?? 'INSTALL_FAILED',
                ], JsonResponse::HTTP_CONFLICT);
            }
            return $this->renderInstanceCard($instance, null, $installError);
        }

        $installPayload = [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) $customer->getId(),
            'node_id' => $instance->getNode()->getId(),
            'agent_id' => $instance->getNode()->getId(),
            'cpu_limit' => (string) $instance->getCpuLimit(),
            'ram_limit' => (string) $instance->getRamLimit(),
            'disk_limit' => (string) $instance->getDiskLimit(),
            'base_dir' => $instance->getInstanceBaseDir() ?? $this->appSettingsService->getInstanceBaseDir(),
        ];
        if ($instance->getInstallPath() !== null) {
            $installPayload['install_path'] = $instance->getInstallPath();
        }

        $installPayload = array_merge($installPayload, $install['payload'] ?? []);
        $job = new Job('sniper.install', $installPayload);
        $this->entityManager->persist($job);

        $legacySharedStorage = ($installPayload['use_shared_storage'] ?? null) === 'true';
        $instance->setSharedStorageEnabled($legacySharedStorage);
        $instance->setStatus(InstanceStatus::Provisioning);
        $this->entityManager->persist($instance);

        $this->auditLogger->log(RequestActor::user($request), 'instance.install.queued', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'job_id' => $job->getId(),
            'use_shared_storage' => $legacySharedStorage,
        ]);

        $this->entityManager->flush();

        if ($this->prefersJsonResponse($request)) {
            return new JsonResponse([
                'job_id' => $job->getId(),
                'status' => 'queued',
                'message' => 'Install queued.',
            ], JsonResponse::HTTP_ACCEPTED);
        }

        return $this->renderInstanceCard($instance, 'Install queued.', null);
    }

    #[Route(path: '/{id}/reinstall', name: 'customer_instance_reinstall', methods: ['POST'])]
    public function reinstall(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);

        if ($instance->getStatus() === InstanceStatus::Suspended) {
            return $this->redirectToTab($id, 'reinstall', null, 'customer_instance_suspended');
        }

        if (!$request->request->getBoolean('confirm')) {
            return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'reinstall', null, 'customer_instance_reinstall_error_confirm');
        }

        if ($this->gameSwitchInProgress($id)) {
            return $this->redirectToTab($id, 'reinstall', null, 'customer_game_switch_busy');
        }

        $blocked = $this->guardSetupRequirements($instance, SetupChecker::ACTION_INSTALL);
        if ($blocked !== null) {
            return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'reinstall', null, 'customer_instance_reinstall_error_blocked');
        }

        $blockMessage = $this->diskEnforcementService->guardInstanceAction($instance, new \DateTimeImmutable());
        if ($blockMessage !== null) {
            return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'reinstall', null, 'customer_instance_reinstall_error_blocked');
        }

        try {
            $payload = $this->instanceJobPayloadBuilder->buildSniperInstallPayload($instance, $instance->isSharedStorageEnabled(), allowDepotCache: true);
        } catch (\RuntimeException $exception) {
            if ($exception->getMessage() !== 'GAMESERVER_SHARED_STORAGE_UNAVAILABLE') {
                throw $exception;
            }

            return $this->redirectToTab($id, 'reinstall', null, 'customer_instance_reinstall_unavailable');
        }
        $payload['base_dir'] = $instance->getInstanceBaseDir() ?? $this->appSettingsService->getInstanceBaseDir();
        $payload['autostart'] = 'false';

        $job = new Job('instance.reinstall', $payload);
        $this->entityManager->persist($job);

        $this->auditLogger->log(RequestActor::user($request), 'instance.reinstall.queued', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'job_id' => $job->getId(),
            'use_shared_storage' => $instance->isSharedStorageEnabled(),
        ]);

        $this->entityManager->flush();

        return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'reinstall', 'customer_instance_reinstall_queued', null);
    }

    #[Route(path: '/{id}/update', name: 'customer_instance_update', methods: ['POST'])]
    public function updateInstance(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        if ($instance->getStatus() === InstanceStatus::Suspended) {
            return $this->renderInstanceCard($instance, null, $this->translator->trans('customer_instance_suspended', [], 'portal'));
        }

        if ($this->gameSwitchInProgress($id)) {
            return $this->redirectToTab($id, 'overview', null, 'customer_game_switch_busy');
        }

        $template = $instance->getTemplate();

        $blocked = $this->guardSetupRequirements($instance, SetupChecker::ACTION_UPDATE);
        if ($blocked !== null) {
            return $this->renderInstanceCard($instance, null, $blocked);
        }

        $blockMessage = $this->diskEnforcementService->guardInstanceAction($instance, new \DateTimeImmutable());
        if ($blockMessage !== null) {
            return $this->renderInstanceCard($instance, null, $blockMessage);
        }

        if ($template->getSniperProfile() === null && $template->getUpdateCommand() === '') {
            return $this->renderInstanceCard($instance, null, 'No update command configured for this template.');
        }

        $targetBuildId = $instance->getLockedBuildId();
        $targetVersion = $instance->getLockedVersion();

        $jobType = 'sniper.update';
        try {
            $updatePayload = $this->instanceJobPayloadBuilder->buildSniperUpdatePayload($instance, $targetBuildId, $targetVersion)
                + $this->buildCs2MetamodPatchForUpdate($instance);
        } catch (\DomainException $exception) {
            if ($exception->getMessage() !== 'GAMESERVER_SHARED_STORAGE_UNAVAILABLE') {
                throw $exception;
            }

            return $this->renderInstanceCard($instance, null, $this->translator->trans('customer_instance_update_unavailable', domain: 'portal'));
        }

        if ($instance->isSharedStorageEnabled()) {
            $sharedKey = $this->resolveSharedKeyForInstance($instance);
            if ($sharedKey === '') {
                return $this->renderInstanceCard($instance, null, $this->translator->trans('customer_instance_update_unavailable', domain: 'portal'));
            }

            $updatePayload['shared_key'] = $sharedKey;
            $updatePayload['selected_instance_id'] = (string) ($instance->getId() ?? '');
            $jobType = 'sniper.shared_update';
        }

        $job = new Job($jobType, $updatePayload);
        $this->entityManager->persist($job);
        $instance->setLastUpdateQueuedAt(new \DateTimeImmutable());
        $instance->setStatus(InstanceStatus::Provisioning);
        $this->entityManager->persist($instance);

        $this->auditLogger->log(RequestActor::user($request), 'instance.update.queued', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'job_id' => $job->getId(),
            'locked_build_id' => $targetBuildId,
            'locked_version' => $targetVersion,
            'source' => 'customer.manual',
            'job_type' => $jobType,
            'shared_key' => ScalarValue::text($updatePayload['shared_key'] ?? null),
        ]);

        $this->entityManager->flush();

        return $this->renderInstanceCard($instance, 'Update queued.', null);
    }

    #[Route(path: '/{id}/settings', name: 'customer_instance_settings', methods: ['POST'])]
    public function updateSettings(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        if ($this->gameSwitchInProgress($id)) {
            return $this->redirectToTab($id, 'settings', null, 'customer_game_switch_busy');
        }

        $detailMode = $request->query->getBoolean('detail');

        $policyRaw = (string) $request->request->get('update_policy', InstanceUpdatePolicy::Manual->value);
        $lockedBuildId = trim((string) $request->request->get('locked_build_id', ''));
        $lockedVersion = trim((string) $request->request->get('locked_version', ''));
        $cronExpression = trim((string) $request->request->get('cron_expression', ''));
        $timeZone = trim((string) $request->request->get('time_zone', 'UTC'));

        $policy = InstanceUpdatePolicy::tryFrom($policyRaw);
        if ($policy === null) {
            if ($detailMode) {
                return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'settings', null, 'customer_instance_settings_error');
            }
            throw new BadRequestHttpException('Invalid update policy.');
        }

        if ($policy === InstanceUpdatePolicy::Auto && $cronExpression === '') {
            if ($detailMode) {
                return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'settings', null, 'customer_instance_settings_error');
            }
            return $this->renderInstanceCard($instance, null, 'Auto updates require a cron schedule.');
        }

        if ($policy === InstanceUpdatePolicy::Auto && !CronExpression::isValidExpression($cronExpression)) {
            if ($detailMode) {
                return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'settings', null, 'customer_instance_settings_error');
            }
            return $this->renderInstanceCard($instance, null, 'Cron expression is invalid.');
        }

        $timeZone = $timeZone === '' ? 'UTC' : $timeZone;
        try {
            new \DateTimeZone($timeZone);
        } catch (\Exception) {
            if ($detailMode) {
                return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'settings', null, 'customer_instance_settings_error');
            }
            return $this->renderInstanceCard($instance, null, 'Time zone is invalid.');
        }

        $resolver = $instance->getTemplate()->getInstallResolver();
        $resolverType = ScalarValue::text($resolver['type'] ?? null);
        if (in_array($resolverType, ['minecraft_vanilla', 'papermc_paper', 'minecraft_spigot', 'minecraft_bungeecord', 'minecraft_bedrock'], true)) {
            $channel = match ($resolverType) {
                'minecraft_vanilla' => 'vanilla',
                'papermc_paper' => 'paper',
                'minecraft_spigot' => 'spigot',
                'minecraft_bungeecord' => 'bungeecord',
                default => 'bedrock',
            };
            $validationError = $this->minecraftCatalogService->validateSelection($channel, $lockedVersion, $lockedBuildId);
            if ($validationError !== null) {
                if ($detailMode) {
                    return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'settings', null, 'customer_instance_settings_error');
                }
                return $this->renderInstanceCard($instance, null, $validationError);
            }
        }

        if ($instance->getStorageMode() === GameserverStorageMode::Shared && ($lockedVersion !== '' || $lockedBuildId !== '')) {
            return $detailMode
                ? $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'settings', null, 'customer_instance_settings_error')
                : $this->renderInstanceCard($instance, null, $this->translator->trans('customer_instance_update_unavailable', domain: 'portal'));
        }

        $instance->setUpdatePolicy($policy);
        $instance->setLockedBuildId($lockedBuildId !== '' ? $lockedBuildId : null);
        $instance->setLockedVersion($lockedVersion !== '' ? $lockedVersion : null);
        $this->entityManager->persist($instance);

        $schedule = $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, InstanceScheduleAction::Update);
        if ($policy === InstanceUpdatePolicy::Auto) {
            if ($schedule === null) {
                $schedule = new InstanceSchedule(
                    $instance,
                    $customer,
                    InstanceScheduleAction::Update,
                    $cronExpression,
                    $timeZone,
                    true,
                );
            } else {
                $schedule->update(InstanceScheduleAction::Update, $cronExpression, $timeZone, true);
            }
            $this->entityManager->persist($schedule);
        } elseif ($schedule !== null) {
            $schedule->update(InstanceScheduleAction::Update, $schedule->getCronExpression(), $schedule->getTimeZone(), false);
            $this->entityManager->persist($schedule);
        }

        $this->auditLogger->log(RequestActor::user($request), 'instance.update.settings_updated', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'policy' => $policy->value,
            'locked_build_id' => $instance->getLockedBuildId(),
            'locked_version' => $instance->getLockedVersion(),
            'cron_expression' => $schedule?->getCronExpression(),
            'time_zone' => $schedule?->getTimeZone(),
            'schedule_enabled' => $schedule?->isEnabled(),
        ]);

        $this->entityManager->flush();

        if ($detailMode) {
            return $this->redirectToTab(EntityIdentifier::require($instance->getId()), 'settings', 'customer_instance_settings_saved', null);
        }

        return $this->renderInstanceCard($instance, 'Update settings saved.', null);
    }

    #[Route(path: '/{id}/rollback', name: 'customer_instance_rollback', methods: ['POST'])]
    public function rollback(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);

        if ($instance->getStatus() === InstanceStatus::Suspended) {
            return $this->renderInstanceCard($instance, null, $this->translator->trans('customer_instance_suspended', [], 'portal'));
        }

        if ($instance->getPreviousBuildId() === null && $instance->getPreviousVersion() === null) {
            return $this->renderInstanceCard($instance, null, 'No previous build available for rollback.');
        }
        if ($instance->getStorageMode() === GameserverStorageMode::Shared) {
            return $this->renderInstanceCard($instance, null, $this->translator->trans('customer_instance_update_unavailable', domain: 'portal'));
        }

        $blockMessage = $this->diskEnforcementService->guardInstanceAction($instance, new \DateTimeImmutable());
        if ($blockMessage !== null) {
            return $this->renderInstanceCard($instance, null, $blockMessage);
        }

        $job = new Job('sniper.update', $this->instanceJobPayloadBuilder->buildSniperUpdatePayload(
            $instance,
            $instance->getPreviousBuildId(),
            $instance->getPreviousVersion(),
        ));
        $this->entityManager->persist($job);
        $instance->setLastUpdateQueuedAt(new \DateTimeImmutable());
        $this->entityManager->persist($instance);

        $this->auditLogger->log(RequestActor::user($request), 'instance.update.rollback_queued', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'job_id' => $job->getId(),
            'rollback_build_id' => $instance->getPreviousBuildId(),
            'rollback_version' => $instance->getPreviousVersion(),
        ]);

        $this->entityManager->flush();

        return $this->renderInstanceCard($instance, 'Rollback queued.', null);
    }

    #[Route(path: '/{id}/power', name: 'customer_instance_power', methods: ['POST'])]
    public function power(Request $request, int $id): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);
        $action = trim((string) $request->request->get('action', ''));

        if (!$this->appSettingsService->isGameserverStartStopAllowed()) {
            if ($this->prefersJsonResponse($request)) {
                return new JsonResponse(['error' => 'Start/Stop actions are disabled.'], JsonResponse::HTTP_FORBIDDEN);
            }
            return $this->renderPowerHtmlResponse($request, $instance, null, 'Start/Stop actions are disabled.');
        }

        if ($instance->getStatus() === InstanceStatus::Suspended) {
            $message = $this->translator->trans('customer_instance_suspended', [], 'portal');
            if ($this->prefersJsonResponse($request)) {
                return new JsonResponse(['error' => $message, 'error_code' => 'INSTANCE_SUSPENDED'], JsonResponse::HTTP_CONFLICT);
            }
            return $this->renderPowerHtmlResponse($request, $instance, null, $message);
        }

        if ($action === 'start') {
            $blocked = $this->guardSetupRequirements($instance, SetupChecker::ACTION_START);
            if ($blocked !== null) {
                if ($this->prefersJsonResponse($request)) {
                    return new JsonResponse(['error' => $blocked], JsonResponse::HTTP_CONFLICT);
                }
                return $this->renderPowerHtmlResponse($request, $instance, null, $blocked);
            }
        }

        $jobType = match ($action) {
            'start' => 'instance.start',
            'stop' => 'instance.stop',
            'restart' => 'instance.restart',
            default => null,
        };
        if ($jobType === null) {
            throw new BadRequestHttpException('Invalid action.');
        }

        $runtimeState = $this->resolveRuntimeState($instance, $this->instanceQueryService->getSnapshot($instance, null, false));
        if (($runtimeState['status'] ?? null) === 'unknown') {
            return $this->powerConflictResponse(
                $request,
                $instance,
                $runtimeState['reason'] ?? 'Instance runtime state is unknown.',
                'instance_state_unknown',
                15,
            );
        }

        if (in_array($instance->getStatus(), [InstanceStatus::Provisioning, InstanceStatus::PendingSetup], true)) {
            return $this->powerConflictResponse(
                $request,
                $instance,
                'Instance is currently transitioning. Please retry shortly.',
                'instance_transitioning',
                20,
            );
        }

        $activePowerJob = $this->findActivePowerJob($instance);
        if ($activePowerJob !== null) {
            if ($activePowerJob->getType() === $jobType) {
                if ($this->prefersJsonResponse($request)) {
                    return $this->responseEnvelopeFactory->success(
                        $request,
                        $activePowerJob->getId(),
                        'Power action already in progress.',
                        JsonResponse::HTTP_ACCEPTED,
                    );
                }

                return $this->renderPowerHtmlResponse($request, $instance, 'Power action already in progress.', null);
            }

            return $this->powerConflictResponse(
                $request,
                $instance,
                'Another power action is already running.',
                'power_action_in_progress',
                10,
            );
        }

        $payload = [
            'instance_id' => (string) ($instance->getId() ?? ''),
            'customer_id' => (string) $customer->getId(),
            'node_id' => $instance->getNode()->getId(),
            'agent_id' => $instance->getNode()->getId(),
        ];
        if (in_array($jobType, ['instance.start', 'instance.restart'], true)) {
            $payload = array_merge($this->instanceJobPayloadBuilder->buildRuntimePayload($instance), $payload);
        }

        $job = new Job($jobType, $payload);
        $this->entityManager->persist($job);

        $this->auditLogger->log(RequestActor::user($request), 'instance.power.queued', [
            'instance_id' => $instance->getId(),
            'customer_id' => $customer->getId(),
            'job_id' => $job->getId(),
            'action' => $action,
        ]);

        $this->entityManager->flush();

        $notice = match ($action) {
            'start' => 'Start queued.',
            'stop' => 'Stop queued.',
            'restart' => 'Restart queued.',
            default => 'Action queued.',
        };

        if ($this->prefersJsonResponse($request)) {
            return $this->responseEnvelopeFactory->success(
                $request,
                $job->getId(),
                $notice,
                JsonResponse::HTTP_ACCEPTED,
            );
        }

        return $this->renderPowerHtmlResponse($request, $instance, $notice, null);
    }

    private function renderPowerHtmlResponse(Request $request, Instance $instance, ?string $notice, ?string $error): Response
    {
        if ($this->isHtmxRequest($request)) {
            return $this->renderInstanceCard($instance, $notice, $error);
        }

        if ($notice !== null) {
            FlashMessages::add($request, 'success', $notice);
        }
        if ($error !== null) {
            FlashMessages::add($request, 'error', $error);
        }

        return new RedirectResponse($this->urlGenerator->generate('customer_instance_overview_page', ['id' => $instance->getId()]), Response::HTTP_SEE_OTHER);
    }

    private function guardSetupRequirements(Instance $instance, string $action): ?string
    {
        $status = $this->setupChecker->getSetupStatus($instance);
        if ($status['is_ready'] || !in_array($action, $status['blocked_actions'], true)) {
            return null;
        }

        $labels = array_map(static fn (array $entry): string => $entry['label'], $status['missing']);

        return $labels === []
            ? 'Setup requirements missing.'
            : sprintf('Setup required: %s.', implode(', ', $labels));
    }

    private function requireCustomer(Request $request): User
    {
        $actor = RequestActor::customerTenant($request);
        if (
            !$actor instanceof User
            || (!$actor->isAdmin() && $actor->getType() !== UserType::Customer)
        ) {
            throw new \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException('session', 'Unauthorized.');
        }

        return $actor;
    }

    private function findCustomerInstance(User $customer, int $id): Instance
    {
        $instance = $this->instanceRepository->find($id);
        if ($instance === null) {
            throw new NotFoundHttpException('Instance not found.');
        }

        if (!$customer->isAdmin() && $instance->getCustomer()->getId() !== $customer->getId()) {
            throw new AccessDeniedHttpException('Forbidden.');
        }

        return $instance;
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
     * @param Instance[] $instances
     */
    private function normalizeInstances(array $instances): array
    {
        $schedules = $this->instanceScheduleRepository->findByInstancesAndAction($instances, InstanceScheduleAction::Update);
        $scheduleIndex = [];
        foreach ($schedules as $schedule) {
            $scheduleIndex[EntityIdentifier::require($schedule->getInstance()->getId())] = $schedule;
        }

        $portBlocks = $this->portBlockRepository->findByInstances($instances);
        $portBlockIndex = [];
        foreach ($portBlocks as $portBlock) {
            $assignedInstance = $portBlock->getInstance();
            if ($assignedInstance !== null) {
                $portBlockIndex[EntityIdentifier::require($assignedInstance->getId())] = $portBlock;
            }
        }

        return array_map(function (Instance $instance) use ($scheduleIndex, $portBlockIndex): array {
            $instanceId = EntityIdentifier::require($instance->getId());
            $schedule = $scheduleIndex[$instanceId] ?? null;
            $portBlock = $portBlockIndex[$instanceId] ?? null;

            return $this->normalizeInstance($instance, $schedule, $portBlock, false);
        }, $instances);
    }

    private function normalizeInstance(
        Instance $instance,
        ?InstanceSchedule $schedule,
        ?\App\Module\Ports\Domain\Entity\PortBlock $portBlock,
        bool $queueQuery,
        ?string $notice = null,
        ?string $error = null,
    ): array {
        $ports = $this->normalizeInstancePorts($instance);
        $connection = $this->buildConnectionData($instance, $portBlock, $ports);
        $querySnapshot = $this->instanceQueryService->getSnapshot($instance, $portBlock, $queueQuery);
        $installStatus = $this->instanceInstallService->getInstallStatus($instance);
        $runtimeState = $this->resolveRuntimeState($instance, $querySnapshot);
        $instanceMetric = $this->instanceMetricSampleRepository->findLatestForInstance($instance);
        $bookedRamBytes = $instance->getRamLimit() * 1024 * 1024;
        $usedRamBytes = $instanceMetric?->getMemUsedBytes();
        $ramPercent = ($usedRamBytes !== null && $bookedRamBytes > 0) ? (((float) $usedRamBytes / (float) $bookedRamBytes) * 100.0) : null;
        $metricsRuntimeStatus = $this->inferRuntimeStatusFromMetrics($instanceMetric);
        $runtimeStatus = $runtimeState['status'] ?? $metricsRuntimeStatus;
        if ($runtimeStatus === InstanceStatus::Stopped->value && $metricsRuntimeStatus === InstanceStatus::Running->value
            && !in_array($querySnapshot['runtime_status'] ?? null, ['offline', 'crashed'], true)) {
            $runtimeStatus = InstanceStatus::Running->value;
        }
        $displayStatus = $this->resolveDisplayStatus($instance, $runtimeStatus);
        $activePowerJob = $this->findActivePowerJob($instance);
        $powerState = $this->resolvePowerState($instance, $runtimeStatus, $runtimeState, $activePowerJob);

        $dataPath = $this->resolveInstanceDataPath($instance);

        return [
            'id' => $instance->getId(),
            'template' => [
                'name' => $instance->getTemplate()->getGameKey(),
                'display_name' => $instance->getTemplate()->getDisplayName(),
                'game_key' => $instance->getTemplate()->getGameKey(),
                'install_resolver' => $instance->getTemplate()->getInstallResolver(),
            ],
            'server_name' => $instance->getServerName(),
            'hostname' => $connection['host'] ?? null,
            'game_address' => $connection['address'] ?? null,
            'node' => [
                'id' => $instance->getNode()->getId(),
                'name' => $instance->getNode()->getName(),
                'location' => $this->resolveNodeLocationLabel($instance->getNode()),
            ],
            'status' => $instance->getStatus()->value,
            'display_status' => $displayStatus,
            'runtime_status' => $runtimeStatus,
            'runtime_status_reason' => $runtimeState['reason'],
            'runtime_status_error_code' => $runtimeState['error_code'],
            'runtime_status_last_checked_at' => $runtimeState['checked_at'],
            'power' => $powerState,
            'update_policy' => $instance->getUpdatePolicy()->value,
            'current_build_id' => $instance->getCurrentBuildId(),
            'current_version' => $instance->getCurrentVersion(),
            'installed_build_id' => $instance->getInstalledBuildId(),
            'installed_version' => $instance->getInstalledVersion(),
            'installed_channel' => $instance->getInstalledChannel(),
            'installed_java_version' => $instance->getInstalledJavaVersion(),
            'installed_at' => $instance->getInstalledAt(),
            'previous_build_id' => $instance->getPreviousBuildId(),
            'previous_version' => $instance->getPreviousVersion(),
            'locked_build_id' => $instance->getLockedBuildId(),
            'locked_version' => $instance->getLockedVersion(),
            'last_update_queued_at' => $instance->getLastUpdateQueuedAt(),
            'minecraft_newer_available' => $this->minecraftCatalogService->findNewerAvailable($instance),
            'is_installed' => $instance->getCurrentBuildId() !== null
                || $instance->getCurrentVersion() !== null
                || $instance->getStartScriptPath() !== null,
            ...$this->diskUsageFormatter->describeInstance($instance),
            'disk_state' => $instance->getDiskState()->value,
            'current_slots' => $instance->getCurrentSlots(),
            'max_slots' => $instance->getMaxSlots(),
            'lock_slots' => $instance->isLockSlots(),
            'slots_configured' => $instance->getCurrentSlots() > 0 ? $instance->getCurrentSlots() : null,
            'slots_effective' => isset($querySnapshot['max_players']) && is_numeric($querySnapshot['max_players']) && (int) $querySnapshot['max_players'] > 0
                ? (int) $querySnapshot['max_players']
                : null,
            'install_ready' => $installStatus['is_ready'] ?? false,
            'install_error_code' => $installStatus['error_code'] ?? null,
            'query' => $querySnapshot,
            'query_players_online' => isset($querySnapshot['players']) && is_numeric($querySnapshot['players']) ? (int) $querySnapshot['players'] : null,
            'query_players_max' => isset($querySnapshot['max_players']) && is_numeric($querySnapshot['max_players']) ? (int) $querySnapshot['max_players'] : null,
            'query_checked_at' => $querySnapshot['checked_at'] ?? null,
            'query_reason' => $this->normalizeQueryReason(JsonMap::strings($querySnapshot)['error'] ?? null),
            'booked_cpu_cores' => (float) $instance->getCpuLimit() / 100.0,
            'booked_ram_bytes' => $bookedRamBytes,
            'booked_ram_mb' => $instance->getRamLimit(),
            'instance_cpu_percent' => $instanceMetric?->getCpuPercent(),
            'instance_mem_used_bytes' => $usedRamBytes,
            'instance_mem_percent' => $ramPercent,
            'instance_tasks_current' => $instanceMetric?->getTasksCurrent(),
            'instance_metrics_checked_at' => $instanceMetric?->getCollectedAt(),
            'instance_metrics_reason' => $instanceMetric?->getErrorCode(),
            'connection' => $connection,
            'install_path' => $dataPath,
            'data_path' => $dataPath,
            'ports' => $ports,
            'ports_state' => $ports === [] ? 'pending' : 'ready',
            'has_ports' => $ports !== [],
            'schedule' => $schedule === null ? null : [
                'cron_expression' => $schedule->getCronExpression(),
                'time_zone' => $schedule->getTimeZone() ?? 'UTC',
                'enabled' => $schedule->isEnabled(),
                'last_run_at' => $schedule->getLastRunAt()?->format(DATE_ATOM),
                'last_status' => $schedule->getLastStatus(),
                'last_error_code' => $schedule->getLastErrorCode(),
                'next_run_at' => $this->calculateNextRunAt($schedule->getCronExpression(), $schedule->getTimeZone() ?? 'UTC'),
            ],
            'notice' => $notice,
            'error' => $error,
        ];
    }


    private function resolveInstanceDataPath(Instance $instance): ?string
    {
        try {
            return $this->gameServerPathResolver->resolveRoot($instance);
        } catch (\RuntimeException) {
            return null;
        }
    }

    private function resolveNodeLocationLabel(\App\Module\Core\Domain\Entity\Agent $node): ?string
    {
        $metadata = $node->getMetadata();
        if (!is_array($metadata)) {
            return null;
        }

        foreach (['root_location', 'root_datacenter', 'location_label', 'location', 'datacenter', 'dc', 'region_name', 'region'] as $key) {
            $value = trim((string) ($metadata[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        $city = trim((string) ($metadata['city'] ?? ''));
        $country = trim((string) ($metadata['country'] ?? $metadata['country_code'] ?? ''));
        if ($city !== '' && $country !== '') {
            return sprintf('%s, %s', $city, strtoupper($country));
        }

        if ($city !== '') {
            return $city;
        }

        if ($country !== '') {
            return strtoupper($country);
        }

        return null;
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
        $tasks = $instanceMetric->getTasksCurrent();
        $memory = $instanceMetric->getMemUsedBytes();
        $cpu = $instanceMetric->getCpuPercent();
        if (($tasks !== null && $tasks > 0) || ($memory !== null && $memory > 0) || ($cpu !== null && $cpu > 0.15)) {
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


    private function normalizeQueryReason(?string $reason): ?string
    {
        if ($reason === null) {
            return null;
        }

        $normalized = strtolower(trim($reason));
        if ($normalized === '') {
            return null;
        }

        if (str_contains($normalized, 'timeout')) {
            return 'Query request timed out.';
        }

        if (str_contains($normalized, 'connection refused')) {
            return 'Query endpoint unreachable (connection refused).';
        }

        if (str_contains($normalized, 'network is unreachable')) {
            return 'Query endpoint unreachable (network unreachable).';
        }

        return $reason;
    }

    private function gameSwitchInProgress(int $instanceId): bool
    {
        return $this->jobRepository->findLatestActiveByTypesAndInstanceId([GameserverGameSwitcher::JOB_TYPE], $instanceId) !== null;
    }

    private function findActivePowerJob(Instance $instance): ?Job
    {
        $instanceId = $instance->getId();
        if ($instanceId === null) {
            return null;
        }

        return $this->jobRepository->findLatestActiveByTypesAndInstanceId([
            GameserverGameSwitcher::JOB_TYPE,
            'instance.start',
            'instance.stop',
            'instance.restart',
        ], $instanceId);
    }

    /**
     * @return array{disabled: bool, reason: ?string, active_job_id: ?string, retry_after: ?int}
     */
    private function resolvePowerState(Instance $instance, ?string $runtimeStatus, array $runtimeState, ?Job $activePowerJob): array
    {
        if (in_array($instance->getStatus(), [InstanceStatus::Provisioning, InstanceStatus::PendingSetup], true)) {
            return [
                'disabled' => true,
                'reason' => 'Instance is currently transitioning. Please retry shortly.',
                'active_job_id' => null,
                'retry_after' => 20,
            ];
        }

        if ($activePowerJob !== null) {
            return [
                'disabled' => true,
                'reason' => 'Power action already in progress.',
                'active_job_id' => $activePowerJob->getId(),
                'retry_after' => 10,
            ];
        }

        if ($runtimeStatus === 'unknown') {
            return [
                'disabled' => true,
                'reason' => (string) ($runtimeState['reason'] ?? 'Instance runtime state is unknown.'),
                'active_job_id' => null,
                'retry_after' => 15,
            ];
        }

        return [
            'disabled' => false,
            'reason' => null,
            'active_job_id' => null,
            'retry_after' => null,
        ];
    }

    private function powerConflictResponse(
        Request $request,
        Instance $instance,
        string $message,
        string $errorCode,
        int $retryAfter,
    ): Response {
        if ($this->prefersJsonResponse($request)) {
            return $this->responseEnvelopeFactory->error(
                $request,
                $message,
                $errorCode,
                JsonResponse::HTTP_CONFLICT,
                $retryAfter,
            );
        }

        return $this->renderInstanceCard($instance, null, $message);
    }

    /** @return list<array{path: string, dir: string, name: string, description: string}> */
    private function normalizeConfigFiles(array $configFiles): array
    {
        $normalized = [];
        foreach (array_keys($configFiles) as $index) {
            $entry = JsonArray::orEmpty($configFiles[$index]);
            $path = trim(ScalarValue::text($entry['path'] ?? null));
            if ($path === '') {
                continue;
            }
            $description = trim(ScalarValue::text($entry['description'] ?? null));
            $name = basename($path);
            $dir = dirname($path);
            $normalized[] = [
                'path' => $path,
                'dir' => $dir === '.' ? '' : $dir,
                'name' => $name,
                'description' => $description,
            ];
        }

        return $normalized;
    }


    /**
     * @return array{post_install_file_patches?: list<array{path: string, mode: string, line: string,
     * after: string, before: string, reapply_on_update: bool}>}
     */
    private function buildCs2MetamodPatchForUpdate(Instance $instance): array
    {
        $gameKey = strtolower(trim($instance->getTemplate()->getGameKey()));
        if ($gameKey !== 'cs2') {
            return [];
        }

        $hasMetamod = false;
        foreach ($this->installedAddons($instance) as $entry) {
            if (str_contains(strtolower($entry['name']), 'metamod')) {
                $hasMetamod = true;
                break;
            }
        }

        if (!$hasMetamod) {
            return [];
        }

        return [
            'post_install_file_patches' => [[
                'path' => 'game/csgo/gameinfo.gi',
                'mode' => 'ensure_line_between',
                'line' => 'Game	csgo/addons/metamod',
                'after' => 'Game_LowViolence	csgo_lv',
                'before' => 'Game	csgo',
                'reapply_on_update' => true,
            ]],
        ];
    }

    /** @return list<array{name: string, version: string}> */
    private function installedAddons(Instance $instance): array
    {
        // Legacy installations store an add-on list alongside file override entries.
        $legacy = JsonArray::orEmpty($instance->getConfigOverrides()['addons'] ?? null);
        $addons = [];
        foreach (array_keys($legacy) as $key) {
            $fields = JsonMap::strings($legacy[$key]);
            if (isset($fields['name'])) {
                $addons[] = ['name' => trim($fields['name']), 'version' => trim($fields['version'] ?? '')];
            }
        }
        return $addons;
    }

    /** @return array{enabled: bool, base_url: string, root_path: string} */
    private function normalizeFastdlSettings(array $settings): array
    {
        return [
            'enabled' => (bool) ($settings['enabled'] ?? false),
            'base_url' => (string) ($settings['base_url'] ?? ''),
            'root_path' => (string) ($settings['root_path'] ?? ''),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizePlugins(Instance $instance): array
    {
        $plugins = $this->gamePluginRepository->findByTemplateGameKey($instance->getTemplate());

        $installedVersions = [];
        foreach ($this->installedAddons($instance) as $entry) {
            $name = strtolower($entry['name']);
            if ($name !== '') {
                $installedVersions[$name] = $entry['version'];
            }
        }

        return array_map(static function ($plugin) use ($installedVersions): array {
            $latestVersion = $plugin->getVersion();
            $installedVersion = $installedVersions[strtolower($plugin->getName())] ?? null;
            $installedVersion = is_string($installedVersion) && trim($installedVersion) !== '' ? trim($installedVersion) : null;

            return [
                'id' => $plugin->getId(),
                'name' => $plugin->getName(),
                'version' => $latestVersion,
                'latest_version' => $latestVersion,
                'installed_version' => $installedVersion,
                'is_installed' => $installedVersion !== null,
                'can_update' => $installedVersion !== null && $installedVersion !== $latestVersion,
                'can_remove' => $installedVersion !== null,
                'description' => $plugin->getDescription(),
            ];
        }, $plugins);
    }

    /**
     * @return list<array{id: int|null, label: null|string, schedule: array{cron_expression: string,
     * retention_days: int, retention_count: int, enabled: bool, time_zone: string, compression: string,
     * stop_before: bool, backup_target_id: int|null, last_run_at: null|string, last_status: null|string,
     * last_error_code: null|string, next_run_at: null|string}|null}>
     */
    private function normalizeBackupDefinitions(User $customer, Instance $instance): array
    {
        $definitions = $this->backupDefinitionRepository->findByCustomer($customer);

        $results = [];
        foreach ($definitions as $definition) {
            if ($definition->getTargetType() !== BackupTargetType::Game) {
                continue;
            }
            if ($definition->getTargetId() !== (string) $instance->getId()) {
                continue;
            }
            $schedule = $definition->getSchedule();
            $results[] = [
                'id' => $definition->getId(),
                'label' => $definition->getLabel(),
                'schedule' => $schedule === null ? null : [
                    'cron_expression' => $schedule->getCronExpression(),
                    'retention_days' => $schedule->getRetentionDays(),
                    'retention_count' => $schedule->getRetentionCount(),
                    'enabled' => $schedule->isEnabled(),
                    'time_zone' => $schedule->getTimeZone(),
                    'compression' => $schedule->getCompression(),
                    'stop_before' => $schedule->isStopBefore(),
                    'backup_target_id' => $schedule->getBackupTarget()?->getId(),
                    'last_run_at' => $schedule->getLastRunAt()?->format(DATE_ATOM),
                    'last_status' => $schedule->getLastStatus(),
                    'last_error_code' => $schedule->getLastErrorCode(),
                    'next_run_at' => $this->calculateNextRunAt($schedule->getCronExpression(), $schedule->getTimeZone()),
                ],
            ];
        }

        return $results;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeBackupTargets(User $customer): array
    {
        $targets = $this->backupTargetRepository->findByCustomer($customer);

        return array_map(static fn ($target): array => [
            'id' => $target->getId(),
            'label' => $target->getLabel(),
            'type' => $target->getType()->value,
            'enabled' => $target->isEnabled(),
        ], array_values(array_filter($targets, static fn ($target): bool => $target->isEnabled())));
    }

    /**
     * @return array{target_id: null|string, retention_count: int, retention_days: int, compression:
     * string, stop_before: bool}
     */
    private function normalizeBackupDefaults(): array
    {
        $settings = $this->appSettingsService->getSettings();
        $targetId = $settings[AppSettingsService::KEY_BACKUP_DEFAULT_TARGET_ID] ?? null;

        return [
            'target_id' => is_scalar($targetId)
                ? (string) $targetId
                : null,
            'retention_count' => ScalarValue::integer($settings[AppSettingsService::KEY_BACKUP_DEFAULT_RETENTION_COUNT] ?? null, 7),
            'retention_days' => ScalarValue::integer($settings[AppSettingsService::KEY_BACKUP_DEFAULT_RETENTION_AGE_DAYS] ?? null, 30),
            'compression' => ScalarValue::text($settings[AppSettingsService::KEY_BACKUP_DEFAULT_COMPRESSION] ?? null, 'gzip'),
            'stop_before' => (bool) ($settings[AppSettingsService::KEY_BACKUP_STOP_BEFORE] ?? false),
        ];
    }

    private function calculateNextRunAt(string $cronExpression, string $timeZone): ?string
    {
        if (!CronExpression::isValidExpression($cronExpression)) {
            return null;
        }

        try {
            $tz = new \DateTimeZone($timeZone !== '' ? $timeZone : 'UTC');
        } catch (\Throwable) {
            $tz = new \DateTimeZone('UTC');
        }

        try {
            $next = (new CronExpression($cronExpression))->getNextRunDate('now', 0, true, $tz->getName());
        } catch (\Throwable) {
            return null;
        }

        return $next->format(DATE_ATOM);
    }

    private function normalizeBackupsForInstance(User $customer, Instance $instance): array
    {
        $definitions = $this->backupDefinitionRepository->findByCustomer($customer);
        $matched = [];
        foreach ($definitions as $definition) {
            if ($definition->getTargetType() !== BackupTargetType::Game) {
                continue;
            }
            if ($definition->getTargetId() !== (string) $instance->getId()) {
                continue;
            }
            $matched[] = $definition;
        }

        $backups = $this->backupRepository->findByDefinitions($matched);

        return array_map(static fn (\App\Module\Core\Domain\Entity\Backup $backup): array => [
            'id' => $backup->getId(),
            'definition_id' => $backup->getDefinition()->getId(),
            'status' => $backup->getStatus()->value,
            'job_id' => $backup->getJob()?->getId(),
            'created_at' => $backup->getCreatedAt()->format(DATE_ATOM),
            'completed_at' => $backup->getCompletedAt()?->format(DATE_ATOM),
            'size_bytes' => $backup->getSizeBytes(),
            'checksum_sha256' => $backup->getChecksumSha256(),
            'error_code' => $backup->getErrorCode(),
            'error_message' => $backup->getErrorMessage(),
        ], $backups);
    }

    /** @return list<array{id: string, type: string, status: string, created_at: \DateTimeImmutable}> */
    private function normalizeJobsForInstance(Instance $instance): array
    {
        $jobs = $this->jobRepository->findLatest(100);
        $filtered = [];

        foreach ($jobs as $job) {
            if ($job->getType() === 'sniper.depot.refresh') {
                continue;
            }
            $payload = $job->getPayload();
            if ((string) ($payload['instance_id'] ?? '') !== (string) $instance->getId()) {
                continue;
            }
            $filtered[] = [
                'id' => $job->getId(),
                'type' => $job->getType(),
                'status' => $job->getStatus()->value,
                'created_at' => $job->getCreatedAt(),
            ];
        }

        return array_slice($filtered, 0, 25);
    }

    /** @return list<array{key: string, label: string, href: string, label_is_key?: bool}> */
    private function buildTabs(int $instanceId): array
    {
        $tabs = [
            [
                'key' => 'overview',
                'label' => 'customer_instance_tab_overview',
                'href' => $this->instanceTabUrl($instanceId, 'overview'),
            ],
            [
                'key' => 'console',
                'label' => $this->appSettingsService->getCustomerConsoleLabel() ?? 'customer_instance_tab_console',
                'label_is_key' => $this->appSettingsService->getCustomerConsoleLabel() === null,
                'href' => $this->instanceTabUrl($instanceId, 'console'),
            ],
            [
                'key' => 'setup',
                'label' => 'customer_instance_tab_setup',
                'href' => $this->instanceTabUrl($instanceId, 'setup'),
            ],
            $this->appSettingsService->isCustomerDataManagerEnabled() ? [
                'key' => 'files',
                'label' => 'customer_instance_tab_files',
                'href' => $this->instanceTabUrl($instanceId, 'files'),
            ] : null,
            [
                'key' => 'backups',
                'label' => 'customer_instance_tab_backups',
                'href' => $this->instanceTabUrl($instanceId, 'backups'),
            ],
            [
                'key' => 'addons',
                'label' => 'customer_instance_tab_addons',
                'href' => $this->instanceTabUrl($instanceId, 'addons'),
            ],
            [
                'key' => 'tasks',
                'label' => 'customer_instance_tab_tasks',
                'href' => $this->instanceTabUrl($instanceId, 'tasks'),
            ],
            [
                'key' => 'settings',
                'label' => 'customer_instance_tab_settings',
                'href' => $this->instanceTabUrl($instanceId, 'settings'),
            ],
            [
                'key' => 'reinstall',
                'label' => 'customer_instance_tab_reinstall',
                'href' => $this->instanceTabUrl($instanceId, 'reinstall'),
            ],
        ];

        return array_values(array_filter($tabs));
    }

    private function instanceTabUrl(int $instanceId, string $tab): string
    {
        return match ($tab) {
            'overview' => $this->urlGenerator->generate('customer_instance_overview_page', ['id' => $instanceId]),
            'console' => $this->urlGenerator->generate('customer_instance_console_page', ['id' => $instanceId]),
            'backups' => $this->urlGenerator->generate('customer_instance_backups_page', ['id' => $instanceId]),
            'addons' => $this->urlGenerator->generate('customer_instance_addons_page', ['id' => $instanceId]),
            'tasks' => $this->urlGenerator->generate('customer_instance_tasks_page', ['id' => $instanceId]),
            'settings' => $this->urlGenerator->generate('customer_instance_settings_page', ['id' => $instanceId]),
            'reinstall' => $this->urlGenerator->generate('customer_instance_reinstall_page', ['id' => $instanceId]),
            'files' => $this->urlGenerator->generate('customer_instance_files', ['id' => $instanceId]),
            default => $this->urlGenerator->generate('customer_instance_detail', [
                'id' => $instanceId,
                'tab' => $tab,
            ]),
        };
    }

    public function filesPage(Request $request, int $id): Response
    {
        if (!$this->appSettingsService->isCustomerDataManagerEnabled()) {
            throw new AccessDeniedHttpException('Der Dateimanager ist deaktiviert.');
        }
        return $this->renderNamedTabPage($request, $id, 'files');
    }

    private function renderNamedTabPage(Request $request, int $id, string $tab): Response
    {
        $customer = $this->requireCustomer($request);
        $instance = $this->findCustomerInstance($customer, $id);

        return $this->renderInstanceDetail($instance, $customer, $this->resolveTab($tab), null, null);
    }

    private function resolveTab(string $tab): string
    {
        $allowed = [
            'overview',
            'setup',
            'addons',
            'configs',
            'restart_planner',
            'backups',
            'console',
            'settings',
            'reinstall',
            'tasks',
        ];

        if ($this->appSettingsService->isCustomerDataManagerEnabled()) {
            $allowed[] = 'files';
        }

        $tab = strtolower(trim($tab));
        if ('configs' === $tab) {
            $tab = 'setup';
        }

        return in_array($tab, $allowed, true) ? $tab : 'overview';
    }

    /** @param SetupMessages $messages */
    private function renderSetupTab(Instance $instance, User $customer, array $messages, int $statusCode = Response::HTTP_OK): Response
    {
        return $this->renderInstanceDetail($instance, $customer, 'setup', null, null, $messages, $statusCode);
    }

    /** @param SetupMessages $setupMessages */
    private function renderInstanceDetail(
        Instance $instance,
        User $customer,
        string $activeTab,
        ?string $tabNotice,
        ?string $tabError,
        array $setupMessages = [],
        int $statusCode = Response::HTTP_OK,
    ): Response {
        $updateSchedule = $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, InstanceScheduleAction::Update);
        $portBlock = $this->portBlockRepository->findByInstance($instance);
        $instanceView = $this->normalizeInstance($instance, $updateSchedule, $portBlock, $activeTab === 'overview');

        $configFiles = $this->normalizeConfigFiles($instance->getTemplate()->getConfigFiles());
        $restartSchedule = $this->instanceScheduleRepository->findOneByInstanceAndAction($instance, InstanceScheduleAction::Restart);
        $restartScheduleView = $restartSchedule === null ? null : [
            'cron_expression' => $restartSchedule->getCronExpression(),
            'time_zone' => $restartSchedule->getTimeZone() ?? 'UTC',
            'enabled' => $restartSchedule->isEnabled(),
            'last_run_at' => $restartSchedule->getLastQueuedAt()?->format(DATE_ATOM),
            'next_run_at' => $this->calculateNextRunAt($restartSchedule->getCronExpression(), $restartSchedule->getTimeZone() ?? 'UTC'),
        ];

        $tabs = $this->buildTabs($instance->getId() ?? 0);

        $payload = [
            'instance' => $instanceView,
            'template' => [
                'start_params' => $instance->getTemplate()->getStartParams(),
                'env_vars' => $instance->getTemplate()->getEnvVars(),
            ],
            'configFiles' => $configFiles,
            'pluginPaths' => $instance->getTemplate()->getPluginPaths(),
            'availablePlugins' => $activeTab === 'addons' ? $this->normalizePlugins($instance) : [],
            'fastdl' => $this->normalizeFastdlSettings($instance->getTemplate()->getFastdlSettings()),
            'restartSchedule' => $restartScheduleView,
            'backups' => $activeTab === 'backups' ? $this->normalizeBackupDefinitions($customer, $instance) : [],
            'backupHistory' => $activeTab === 'backups' ? $this->normalizeBackupsForInstance($customer, $instance) : [],
            'backupTargets' => $activeTab === 'backups' ? $this->normalizeBackupTargets($customer) : [],
            'backupDefaults' => $activeTab === 'backups' ? $this->normalizeBackupDefaults() : [],
            'jobs' => $activeTab === 'tasks' ? $this->normalizeJobsForInstance($instance) : [],
            'activeNav' => 'instances',
            'tabs' => $tabs,
            'activeTab' => $activeTab,
            'tabTemplate' => sprintf('customer/instances/tabs/%s.html.twig', $activeTab),
            'usageHistory' => $activeTab === 'overview' ? $this->instanceMetricSampleRepository->findSparklineForInstanceSince($instance, new \DateTimeImmutable('-15 minutes'), 240) : [],
            'tabNotice' => $tabNotice,
            'tabError' => $tabError,
            'minecraftCatalog' => $this->minecraftCatalogService->getUiCatalog(),
        ];

        if ($activeTab === 'setup') {
            $payload = array_merge($payload, $this->buildSetupContext($instance, $setupMessages));
        }

        return new Response($this->twig->render('customer/instances/show.html.twig', $payload), $statusCode);
    }

    /**
     * @param array{vars?: array{errors?: array<string, string>, success?: string}, secrets?: array{errors?: array<string, string>, success?: string}} $messages
     * @return array<string, mixed>
     */
    private function buildSetupContext(Instance $instance, array $messages): array
    {
        $status = $this->setupChecker->getSetupStatus($instance);
        $requirements = $this->buildCustomerSetupRequirements($instance->getTemplate());
        $setupVars = $instance->getSetupVars();
        $setupSecrets = $instance->getSetupSecrets();
        $defaults = [];
        foreach ($instance->getTemplate()->getEnvVars() as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $key = trim((string) ($entry['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $defaults[$key] = (string) ($entry['value'] ?? '');
        }
        $defaults = array_replace($defaults, \App\Module\Gameserver\Application\Configuration\GameSetupProfiles::startupDefaults($instance));
        $defaults['SERVER_NAME'] = $instance->getServerName() ?? ($defaults['SERVER_NAME'] ?? '');
        $defaults['STEAM_GSLT'] = $instance->getGslKey() ?? ($defaults['STEAM_GSLT'] ?? '');
        $defaults['STEAM_ACCOUNT'] = $instance->getSteamAccount() ?? ($defaults['STEAM_ACCOUNT'] ?? '');
        $defaults['STEAM_LOGIN_MODE'] = $this->resolveSteamLoginMode($setupVars, $instance->getSteamAccount());

        $varEntries = array_map(/** @param CustomerRequirement $entry */ function (array $entry) use ($setupVars, $messages, $defaults, $instance): array {
            $key = $entry['key'];
            $startupProfile = array_replace(\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::startup($instance->getTemplate()->getGameKey(), $key), \App\Module\Gameserver\Application\Configuration\GameSetupProfiles::nativeStartupFields($instance->getTemplate())[$key] ?? []);
            $startupText = JsonMap::strings($startupProfile);
            $options = array_values(array_filter(JsonArray::orEmpty($startupProfile['options'] ?? null), is_string(...)));
            $options = array_values(array_filter($options, fn (string $option): bool => ('' === $option && !$entry['required']) || null === $this->setupChecker->validateRequirementValue($entry, $option)));

            return [
                'key' => $key,
                'label' => $entry['label'],
                'type' => $startupText['type'] ?? $entry['type'],
                'required' => $entry['required'],
                'helptext' => $entry['helptext'],
                'options' => $options,
                'value' => $setupVars[$key] ?? ($defaults[$key] ?? ''),
                'error' => $messages['vars']['errors'][$key] ?? null,
            ];
        }, $requirements['vars']);

        $secretEntries = array_map(/** @param CustomerRequirement $entry */ function (array $entry) use ($setupSecrets, $messages): array {
            $key = $entry['key'];

            return [
                'key' => $key,
                'label' => $entry['label'],
                'type' => $entry['type'],
                'required' => $entry['required'],
                'helptext' => $entry['helptext'],
                'is_set' => array_key_exists($key, $setupSecrets),
                'error' => $messages['secrets']['errors'][$key] ?? null,
            ];
        }, $requirements['secrets']);

        $sourceDefinitions = \App\Module\Gameserver\Application\Configuration\SourceServerSetup::fields($instance->getTemplate());
        $sourceEntries = [];
        foreach ($varEntries as $entry) {
            if (!isset($sourceDefinitions[$entry['key']])) {
                continue;
            }
            $slots = 'MAX_PLAYERS' === $entry['key'];
            if ($slots) {
                $entry['value'] = (string) $instance->getCurrentSlots();
            }
            $entry['readonly'] = $slots && $instance->isLockSlots();
            $entry['min'] = $slots || 'TICKRATE' === $entry['key'] ? 1 : 0;
            $entry['max'] = $slots ? $instance->getMaxSlots() : null;
            $sourceEntries[] = $entry;
        }
        $valheimDefinitions = \App\Module\Gameserver\Application\Configuration\ValheimServerSetup::fields($instance->getTemplate());
        $valheimKeys = [] !== $valheimDefinitions ? array_merge(['SERVER_NAME', 'WORLD_NAME', 'SERVER_PASSWORD'], array_keys($valheimDefinitions)) : [];
        $valheimEntries = array_map(static function (array $entry) use ($instance): array {
            $validation = JsonMap::fromValue(\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::startup($instance->getTemplate()->getGameKey(), $entry['key'])['validation'] ?? null) ?? [];
            return $entry + ['min' => $validation['min'] ?? 0, 'max' => $validation['max'] ?? 2147483647];
        }, array_values(array_filter($varEntries, static fn (array $entry): bool => in_array($entry['key'], $valheimKeys, true))));
        $configKeys = array_values(array_diff(['SERVER_NAME', 'SERVER_PASSWORD', 'RCON_PASSWORD'], $valheimKeys));
        $configEntries = array_values(array_filter($varEntries, fn (array $entry): bool => in_array($entry['key'], $configKeys, true)));
        $variableEntries = array_values(array_filter($varEntries, fn (array $entry): bool => !in_array($entry['key'], $configKeys, true) && !$this->isPortKey($entry['key']) && !isset($sourceDefinitions[$entry['key']]) && !in_array($entry['key'], $valheimKeys, true)));

        $customerKeys = [];
        foreach (array_merge($requirements['vars'], $requirements['secrets']) as $entry) {
            $customerKeys[$entry['key']] = true;
        }
        $missingLabels = [];
        foreach ($status['missing'] as $entry) {
            if (isset($customerKeys[$entry['key']])) {
                $missingLabels[] = $entry['label'];
            }
        }

        return [
            'setupStatus' => $status,
            'setupVars' => $varEntries,
            'setupConfigVars' => $configEntries,
            'setupVariableVars' => $variableEntries,
            'setupAdvancedVarsError' => [] !== array_filter(array_merge($configEntries, $variableEntries), static fn (array $entry): bool => null !== $entry['error']),
            'setupSourceVars' => $sourceEntries,
            'setupValheimVars' => $valheimEntries,
            'setupSourceEngine' => \App\Module\Gameserver\Application\Configuration\SourceServerSetup::source2($instance->getTemplate()) ? 'Source 2' : 'Source 1',
            'setupSecrets' => $secretEntries,
            'setupMissingLabels' => $missingLabels,
            'steamLoginMode' => $defaults['STEAM_LOGIN_MODE'],
            'setupMessages' => [
                'vars' => $messages['vars']['success'] ?? null,
                'secrets' => $messages['secrets']['success'] ?? null,
            ],
        ];
    }

    private function resolveNoticeKey(string $notice): ?string
    {
        return match ($notice) {
            'customer_instance_restart_planner_saved',
            'customer_instance_reinstall_queued',
            'customer_instance_settings_saved',
            'customer_instance_update_saved' => $notice,
            default => null,
        };
    }

    private function resolveErrorKey(string $error): ?string
    {
        return match ($error) {
            'customer_instance_restart_planner_error_cron_required',
            'customer_instance_restart_planner_error_cron_invalid',
            'customer_instance_restart_planner_error_timezone',
            'customer_instance_reinstall_error_confirm',
            'customer_instance_reinstall_error_blocked',
            'customer_instance_reinstall_unavailable',
            'customer_instance_suspended',
            'customer_game_switch_busy',
            'customer_instance_settings_error' => $error,
            default => null,
        };
    }

    /**
     * @return array{vars: list<CustomerRequirement>, secrets: list<CustomerRequirement>}
     */
    private function buildCustomerSetupRequirements(Template $template): array
    {
        $requirements = $this->setupChecker->getCustomerRequirements($template);
        $allRequirements = $this->setupChecker->getRequirements($template);
        $existing = [];
        foreach (array_merge($allRequirements['vars'], $allRequirements['secrets']) as $entry) {
            $existing[$entry['key']] = true;
        }

        foreach (array_keys($template->getEnvVars()) as $index) {
            $entry = JsonArray::fromValue($template->getEnvVars()[$index]);
            if (!is_array($entry)) {
                continue;
            }
            $strings = JsonMap::strings($entry);
            $key = trim($strings['key'] ?? '');
            if ($key === '' || isset($existing[$key])) {
                continue;
            }

            $requirements['vars'][] = [
                'key' => $key,
                'label' => $strings['label'] ?? $key,
                'type' => $strings['type'] ?? 'text',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => $entry['validation'] ?? null,
                'helptext' => $strings['helptext'] ?? '',
            ];
            $existing[$key] = true;
        }

        foreach ($this->buildDefaultCustomerVars($template) as $entry) {
            if (!isset($existing[$entry['key']])) {
                $requirements['vars'][] = $entry;
            }
        }

        foreach (\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::nativeStartupFields($template) as $key => $definition) {
            if (!isset($existing[$key])) {
                $requirements['vars'][] = ['key' => $key] + $definition;
                $existing[$key] = true;
            }
        }
        if (\App\Module\Gameserver\Application\Configuration\SourceServerSetup::supports($template) && \App\Module\Gameserver\Application\Configuration\SourceServerSetup::source2($template)) {
            $requirements['vars'] = array_values(array_filter($requirements['vars'], static fn (array $entry): bool => 'TICKRATE' !== $entry['key']));
        }
        if (\App\Module\Gameserver\Application\Configuration\SourceServerSetup::supports($template)) {
            $optional = \App\Module\Gameserver\Application\Configuration\SourceServerSetup::optionalArguments($template);
            foreach (['vars', 'secrets'] as $scope) {
                $requirements[$scope] = array_values(array_filter($requirements[$scope], static fn (array $entry): bool => !in_array($entry['key'], ['STEAM_GSLT', 'AUTHKEY', 'WORKSHOP_MAP', 'WORKSHOP_COLLECTION', 'GAMEMODE'], true) || isset($optional[$entry['key']])));
            }
        }
        $protected = ['JAVA_XMS','JAVA_XMX','JAVA_BIN','RAM_LIMIT','CPU_LIMIT','DISK_LIMIT','INSTANCE_DIR','INSTALL_PATH','BASE_DIR','IP','SERVER_IP','BIND_IP','HOST_IP'];
        foreach (['vars','secrets'] as $scope) {
            $requirements[$scope] = array_values(array_filter($requirements[$scope], static fn (array $field): bool => !in_array(strtoupper($field['key']), $protected, true) && !\App\Module\Gameserver\Application\Configuration\GameConfigurationFields::managed($field['key']) && !\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::isAdminOnly($template, $field['key'])));
        }
        foreach ($requirements['vars'] as &$entry) {
            $meta = array_replace(\App\Module\Gameserver\Application\Configuration\GameSetupProfiles::startup($template->getGameKey(), $entry['key']), \App\Module\Gameserver\Application\Configuration\GameSetupProfiles::nativeStartupFields($template)[$entry['key']] ?? []);
            $text = JsonMap::strings($meta);
            $entry['label'] = $text['label'] ?? $entry['label'];
            $entry['helptext'] = $text['helptext'] ?? $entry['helptext'];
            $validation = JsonMap::fromValue($meta['validation'] ?? null);
            if (null === $entry['validation'] && null !== $validation) { $entry['validation'] = $validation; }
        }
        unset($entry);
        return $requirements;
    }

    /**
     * @return list<CustomerRequirement>
     */
    private function buildDefaultCustomerVars(Template $template): array
    {
        $envKeys = [];
        $envVars = $template->getEnvVars();
        foreach (array_keys($envVars) as $entryKey) {
            $entry = JsonArray::orEmpty($envVars[$entryKey]);
            if (isset($entry['key'])) {
                $key = strtoupper(trim((string) $entry['key']));
                if ($key !== '') {
                    $envKeys[$key] = true;
                }
            }
        }

        $installCommand = $template->getInstallCommand();
        $usesSteamLogin = str_contains($installCommand, '{{STEAM_LOGIN}}')
            || str_contains($installCommand, '{{STEAM_ACCOUNT}}');

        $entries = [
            [
                'key' => 'SERVER_NAME',
                'label' => 'gs_field_server_name',
                'type' => 'text',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'gs_field_server_name_help',
            ],
            [
                'key' => 'SERVER_PASSWORD',
                'label' => 'gs_field_server_password',
                'type' => 'password',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'customer_instances_setup_help_private_server',
            ],
            [
                'key' => 'RCON_PASSWORD',
                'label' => 'gs_field_rcon_password',
                'type' => 'password',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'customer_instances_setup_help_remote_console',
            ],
            [
                'key' => 'STEAM_GSLT',
                'label' => 'gs_field_steam_gslt',
                'type' => 'text',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'customer_instances_setup_help_source_required',
            ],
            [
                'key' => 'STEAM_LOGIN_MODE',
                'label' => 'gs_field_steam_login',
                'type' => 'text',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'gs_field_steam_login_help',
            ],
            [
                'key' => 'STEAM_ACCOUNT',
                'label' => 'gs_field_steam_username',
                'type' => 'text',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'customer_instances_setup_help_anonymous_unavailable',
            ],
            [
                'key' => 'STEAM_PASSWORD',
                'label' => 'gs_field_steam_password',
                'type' => 'password',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'customer_instances_setup_help_steam_account',
            ],
            [
                'key' => 'GAME_TYPE',
                'label' => 'gs_field_game_type',
                'type' => 'number',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'customer_instances_setup_help_source_only',
            ],
            [
                'key' => 'GAME_MODE',
                'label' => 'gs_field_game_mode',
                'type' => 'number',
                'required' => false,
                'scope' => 'customer_allowed',
                'validation' => null,
                'helptext' => 'customer_instances_setup_help_source_only',
            ],
        ];

        return array_values(array_filter($entries, static function (array $entry) use ($envKeys, $usesSteamLogin): bool {
            $key = strtoupper($entry['key']);
            if (in_array($key, ['STEAM_LOGIN_MODE', 'STEAM_ACCOUNT', 'STEAM_PASSWORD'], true)) {
                return $usesSteamLogin || isset($envKeys[$key]);
            }

            return isset($envKeys[$key]);
        }));
    }

    private function resolveSteamLoginMode(array $setupVars, ?string $steamAccount): string
    {
        $mode = strtolower(trim((string) ($setupVars['STEAM_LOGIN_MODE'] ?? '')));
        if (in_array($mode, ['anonymous', 'account'], true)) {
            return $mode;
        }

        return $steamAccount !== null && $steamAccount !== '' ? 'account' : 'anonymous';
    }

    private function isPortKey(string $key): bool
    {
        return str_contains(strtoupper($key), 'PORT');
    }

    private function redirectToTab(int $instanceId, string $tab, ?string $notice, ?string $error): Response
    {
        $params = ['tab' => $tab];
        if ($notice !== null) {
            $params['notice'] = $notice;
        }
        if ($error !== null) {
            $params['error'] = $error;
        }

        $query = http_build_query($params);

        return new Response('', Response::HTTP_FOUND, ['Location' => sprintf('/instances/%d?%s', $instanceId, $query)]);
    }

    private function renderInstanceCard(Instance $instance, ?string $notice, ?string $error): Response
    {
        return $this->renderInstanceDetail($instance, $instance->getCustomer(), 'overview', $notice, $error);
    }

    private function prefersJsonResponse(Request $request): bool
    {
        $accept = strtolower($request->headers->get('Accept', ''));
        if (str_contains($accept, 'application/json')) {
            return true;
        }

        return $request->getRequestFormat(null) === 'json';
    }

    private function isHtmxRequest(Request $request): bool
    {
        return strtolower($request->headers->get('HX-Request', '')) === 'true';
    }

    private function resolveInstallErrorMessage(?string $errorCode): string
    {
        return match ($errorCode) {
            'INSTANCE_SUSPENDED' => $this->translator->trans('customer_instance_suspended', [], 'portal'),
            'NO_PORTS_AVAILABLE' => 'No ports available for this instance.',
            'INSTALL_COMMAND_RESOLUTION_FAILED' => 'Install command could not be resolved for this template.',
            'INSTALL_COMMAND_MISSING' => 'No install command configured for this template.',
            'START_PARAMS_MISSING' => 'No start parameters configured for this template.',
            default => 'Install prerequisites not met.',
        };
    }

    /**
     * @return array{host: null|string, address: null|string, ipv6: null|string, ipv6_address: null|string,
     * quick_connect: null|string, opnsense_managed: bool, port_block: array{start: int, end: int}|null, assigned_ports:
     * list<array{label: string, port: int}>}
     */
    /** @param list<NormalizedPort> $ports */
    private function buildConnectionData(Instance $instance, ?\App\Module\Ports\Domain\Entity\PortBlock $portBlock, array $ports): array
    {
        $host = $instance->getNode()->getLastHeartbeatIp();
        $ipv6Host = $instance->getNode()->getLastHeartbeatIpv6();
        $assignedPorts = [];
        $primaryPort = null;

        foreach ($ports as $portEntry) {
            $label = $portEntry['name'] ?? 'port';
            $protocol = $portEntry['protocol'] ?? 'udp';
            $port = $portEntry['port'] ?? 0;
            if ($port <= 0) {
                continue;
            }

            $assignedPorts[] = [
                'label' => sprintf('%s/%s', $label, $protocol),
                'port' => $port,
            ];

            if ($primaryPort === null) {
                $primaryPort = $port;
            }
        }

        if ($primaryPort === null) {
            $legacyPort = $instance->getAssignedPort();
            if ($legacyPort !== null && $legacyPort > 0) {
                $primaryPort = $legacyPort;
                $assignedPorts[] = [
                    'label' => 'legacy/udp',
                    'port' => $legacyPort,
                ];
            }
        }

        $public = $this->opnsenseEndpoints->customerEndpoint($instance);
        if ($public !== null) {
            $host = $public['host'];
            $primaryPort = $public['port'];
            $ipv6Host = null;
        }

        $address = $host !== null && $primaryPort !== null ? sprintf('%s:%d', $host, $primaryPort) : null;

        // IPv6 address with brackets: [2001:db8::1]:27015
        $ipv6Address = $ipv6Host !== null && $primaryPort !== null
            ? sprintf('[%s]:%d', $ipv6Host, $primaryPort)
            : null;

        return [
            'host' => $host,
            'address' => $address,
            'opnsense_managed' => $public !== null,
            'ipv6' => $ipv6Host,
            'ipv6_address' => $ipv6Address,
            'quick_connect' => $address !== null && !ValheimServerSetup::usesCrossplay($instance) ? sprintf('steam://connect/%s', $address) : null,
            'port_block' => $portBlock === null ? null : [
                'start' => $portBlock->getStartPort(),
                'end' => $portBlock->getEndPort(),
            ],
            'assigned_ports' => $assignedPorts,
        ];
    }

    /** @return list<NormalizedPort> */
    private function normalizeInstancePorts(Instance $instance): array
    {
        $allocations = $this->portAllocationRepository->findByInstanceOrdered($instance);

        $ports = array_map(static function (\App\Module\Ports\Domain\Entity\PortAllocation $allocation): array {
            $strategy = strtolower($allocation->getAllocationStrategy());

            return [
                'name' => $allocation->getRoleKey(),
                'port' => $allocation->getPort(),
                'protocol' => strtolower($allocation->getProto()),
                'bind_ip' => null,
                'is_auto' => !in_array($strategy, ['manual', 'custom', 'user', 'user_selected', 'admin', 'admin_selected'], true),
                'purpose' => $allocation->getPurpose(),
                'created_at' => $allocation->getCreatedAt()->format(DATE_ATOM),
            ];
        }, $allocations);

        if ($ports === []) {
            $legacyPort = $instance->getAssignedPort();
            if ($legacyPort !== null && $legacyPort > 0) {
                $ports[] = [
                    'name' => 'legacy',
                    'port' => $legacyPort,
                    'protocol' => 'udp',
                    'bind_ip' => null,
                    'is_auto' => true,
                    'purpose' => 'legacy_assigned_port',
                    'created_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
                ];
            }
        }

        return array_values($ports);
    }
}
