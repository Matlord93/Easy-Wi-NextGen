<?php

declare(strict_types=1);

namespace App\Module\Setup\UI\Controller;

use App\Infrastructure\Config\JsonMap;
use App\Infrastructure\Config\ScalarValue;
use App\Module\Cms\Application\PageResolver;
use App\Module\Cms\Application\ThemeResolver;
use App\Module\Core\Application\InstanceBaseDirectory;
use App\Module\Setup\Application\InstallerService;
use App\Module\Setup\Application\InstallerSshKeyException;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class InstallController
{
    private const PROGRESS_CONTENT_TYPE = 'application/x-ndjson';

    public function __construct(
        private readonly InstallerService $installerService,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly PageResolver $pageResolver,
    ) {
    }

    #[Route(path: '/install', name: 'public_install', methods: ['GET', 'POST'])]
    public function install(Request $request): Response
    {
        if (!$request->isMethod('POST') || $this->installerService->isLocked()) {
            return $this->renderInstall($request);
        }

        $payload = $request->request->all();
        if ($request->headers->get('Accept') === self::PROGRESS_CONTENT_TYPE
            && ScalarValue::text($payload['step'] ?? null) === '4'
            && ($payload['action'] ?? null) === 'run_migrations'
        ) {
            return $this->streamMigration($request);
        }

        return $this->runInstallPost($request);
    }

    private function streamMigration(Request $request): StreamedResponse
    {
        return new StreamedResponse(function () use ($request): void {
            $emit = static function (array $event): void {
                echo json_encode($event, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            };

            // Once launched, finish migrations and persist the outcome even if the browser disconnects.
            $previous = ignore_user_abort(true);
            try {
                if (\function_exists('set_time_limit')) {
                    set_time_limit(0);
                }
                $emit(['event' => 'starting']);
                $this->runInstallPost($request, $emit);
            } catch (\Throwable $exception) {
                $this->installerService->logException($exception, 'Installer migration stream failed.');
                $emit(['event' => 'failed', 'message' => $this->translator->trans('errors.db_migrations_failed', domain: 'installer', locale: $request->getLocale())]);
            } finally {
                ignore_user_abort((bool) $previous);
            }
        }, headers: [
            'Content-Type' => self::PROGRESS_CONTENT_TYPE . '; charset=utf-8',
            'Cache-Control' => 'no-store, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** @param (\Closure(array<string, mixed>): void)|null $emit */
    private function runInstallPost(Request $request, ?\Closure $emit = null): Response
    {
        $this->installerService->ensureSetupStateDirectory();
        $lock = @fopen($this->installerService->getSetupStateDirPath() . '/install-operation.lock', 'c');
        if ($lock === false) {
            $message = $this->translator->trans('errors.install_state_unwritable', domain: 'installer', locale: $request->getLocale());
            $emit?->__invoke(['event' => 'failed', 'message' => $message]);

            return new Response($message, Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                $message = $this->translator->trans('errors.install_busy', domain: 'installer', locale: $request->getLocale());
                $emit?->__invoke(['event' => 'busy', 'message' => $message]);

                return new Response($message, Response::HTTP_CONFLICT);
            }

            return $this->renderInstall($request, $emit);
        } finally {
            fclose($lock);
        }
    }

    /** @param (\Closure(array<string, mixed>): void)|null $emit */
    private function renderInstall(Request $request, ?\Closure $emit = null): Response
    {
        if ($this->installerService->isLocked()) {
            $emit?->__invoke(['event' => 'failed', 'message' => $this->translator->trans('already_installed.lead', domain: 'installer', locale: $request->getLocale())]);

            return new Response($this->twig->render('install/already_installed.html.twig', [
                'step' => 1,
                'loginUrl' => '/login?lang=' . $request->getLocale(),
            ]), Response::HTTP_FORBIDDEN);
        }

        $bootstrapStatus = $this->installerService->ensureEnvSecretsPresent();

        $state = $this->installerService->readState();
        $stepParam = $request->query->get('step');
        $step = max(1, min(5, ScalarValue::integer($stepParam ?? $state['step'] ?? null, 1)));
        $errors = [];
        if (!($bootstrapStatus['ok'] ?? false)) {
            $errors[] = [
                'key' => 'errors.env_bootstrap_failed',
                'params' => ['%path%' => ($bootstrapStatus['env_path'] ?? '.env.local')],
            ];
        }
        $success = [];
        $dbVersion = ScalarValue::text((JsonMap::fromValue($state['database'] ?? null) ?? [])['version'] ?? null);
        $requirements = $this->installerService->checkRequirements();
        $requirementsOk = $this->installerService->requirementsSatisfied($requirements);
        $debugAvailable = file_exists($this->installerService->getDebugReportPath());

        $databaseDefaults = [
            'host' => '127.0.0.1',
            'port' => '3306',
            'name' => 'easywi',
            'user' => '',
            'password' => '',
        ];
        $applicationDefaults = [
            'site_name' => 'Easy-Wi NextGen',
            'site_host' => $request->getHost() ?: 'localhost',
            'admin_name' => '',
            'admin_email' => '',
            'admin_ssh_key' => '',
            'cms_enabled' => '1',
            'cms_template' => 'minimal',
            'cms_homepage_slug' => 'startseite',
        ];
        $settingsDefaults = [
            'instance_base_dir' => '/home',
            'sftp_host' => '',
            'sftp_port' => '22',
            'sftp_username' => '',
            'sftp_password' => '',
            'sftp_private_key' => '',
            'sftp_private_key_path' => '',
            'sftp_private_key_passphrase' => '',
        ];

        $databaseState = array_merge($databaseDefaults, JsonMap::fromValue($state['database'] ?? null) ?? []);
        $applicationState = array_merge($applicationDefaults, JsonMap::fromValue($state['application'] ?? null) ?? []);
        $settingsState = array_merge($settingsDefaults, JsonMap::fromValue($state['settings'] ?? null) ?? []);
        if (($databaseState['saved'] ?? false) !== true) {
            $databaseState['initialized'] = false;
        }
        if ($request->isMethod('GET')) {
            $maxStep = match (true) {
                !$requirementsOk => 2,
                ($databaseState['saved'] ?? false) !== true => 3,
                ($databaseState['initialized'] ?? false) !== true => 4,
                default => 5,
            };
            $step = min($step, $maxStep);
        }

        if (!$this->installerService->ensureProjectDirectory('var/easywi')) {
            $errors[] = ['key' => 'errors.instance_directory_not_writable'];
        }

        $storedPassword = ScalarValue::text($databaseState['password'] ?? '');
        $databaseState['password'] = '';

        if ($request->isMethod('POST')) {
            $payload = $request->request->all();
            $action = ScalarValue::text($payload['action'] ?? '');
            $postedStep = (int) ($payload['step'] ?? $step);
            $step = max(1, min(5, $postedStep));

            if (($databaseState['password'] ?? '') === '' && $storedPassword !== '') {
                $databaseState['password'] = $storedPassword;
            }

            if ($step === 1 && $action === 'continue') {
                $step = 2;
            } elseif ($step === 2) {
                $requirements = $this->installerService->checkRequirements();
                $requirementsOk = $this->installerService->requirementsSatisfied($requirements);

                if ($action === 'continue') {
                    if ($requirementsOk) {
                        $step = 3;
                    } else {
                        $errors[] = ['key' => 'errors.requirements_not_met'];
                    }
                }
            } elseif ($step === 3) {
                $databaseState = array_merge($databaseState, [
                    'host' => trim(ScalarValue::text($payload['db_host'] ?? $databaseState['host'])),
                    'port' => trim(ScalarValue::text($payload['db_port'] ?? $databaseState['port'])),
                    'name' => trim(ScalarValue::text($payload['db_name'] ?? $databaseState['name'])),
                    'user' => trim(ScalarValue::text($payload['db_user'] ?? $databaseState['user'])),
                    'password' => ScalarValue::text($payload['db_password'] ?? ''),
                ]);

                if ($databaseState['password'] === '' && $storedPassword !== '') {
                    $databaseState['password'] = $storedPassword;
                }

                $validationErrors = $this->installerService->validateDatabaseInput($databaseState);
                foreach ($validationErrors as $validationError) {
                    $errors[] = $validationError;
                }

                if ($errors === [] && in_array($action, ['test_connection', 'test_privileges', 'continue'], true)) {
                    $dbConfig = null;
                    $dbVersion = null;
                    $connectionOk = false;
                    $attemptedHost = $databaseState['host'];
                    $fallbackHost = null;

                    if ($databaseState['host'] === '127.0.0.1') {
                        $fallbackHost = 'localhost';
                    } elseif ($databaseState['host'] === 'localhost') {
                        $fallbackHost = '127.0.0.1';
                    }

                    try {
                        $dbConfig = $this->installerService->buildDatabaseConfig($databaseState);
                        $dbVersion = $this->installerService->testDbConnection($dbConfig);
                        $connectionOk = true;
                    } catch (DbalException|\Throwable $exception) {
                        if ($fallbackHost !== null) {
                            $attemptedHost = $fallbackHost;
                            $databaseState['host'] = $fallbackHost;
                            $dbConfig = $this->installerService->buildDatabaseConfig($databaseState);

                            try {
                                $dbVersion = $this->installerService->testDbConnection($dbConfig);
                                $connectionOk = true;
                            } catch (DbalException|\Throwable $fallbackException) {
                                $this->installerService->logException($fallbackException, 'Database connection failed during installer.');
                                $errors[] = $this->resolveDatabaseConnectionError($databaseState, $fallbackException);
                            }
                        } else {
                            $this->installerService->logException($exception, 'Database connection failed during installer.');
                            $errors[] = $this->resolveDatabaseConnectionError($databaseState, $exception);
                        }
                    }

                    if ($errors === [] && $connectionOk && $dbConfig !== null) {
                        $databaseState['version'] = $dbVersion ?? null;
                        $databaseState['host'] = $attemptedHost;
                        $success[] = ['key' => 'messages.db_connection_success'];

                        if ($action === 'test_privileges') {
                            try {
                                $this->installerService->testDbPrivileges($dbConfig);
                                $success[] = ['key' => 'messages.db_privileges_success'];
                            } catch (DbalException $exception) {
                                $this->installerService->logException($exception, 'Database privilege test failed during installer.');
                                $errors[] = ['key' => 'errors.db_privileges_failed'];
                            } catch (\Throwable $exception) {
                                $this->installerService->logException($exception, 'Database privilege test failed during installer.');
                                $errors[] = ['key' => 'errors.db_privileges_failed'];
                            }
                        }

                        if ($action === 'continue' && $errors === []) {
                            try {
                                $persistentConfig = $this->installerService->buildPersistentDatabaseConfig($databaseState);
                                $this->installerService->storeDatabaseConfig($persistentConfig);
                                $databaseState['saved'] = true;
                                $databaseState['initialized'] = false;
                                $step = 4;
                            } catch (\RuntimeException $exception) {
                                $this->installerService->logException($exception, 'Database config persistence failed during installer.');
                                $errors[] = [
                                    'key' => 'errors.db_config_write_failed',
                                    'params' => ['%path%' => $this->installerService->getDatabaseConfigPath()],
                                ];
                            }
                        }
                    }
                }

                if ($action === 'back') {
                    $step = 2;
                }
            } elseif ($step === 4) {
                if ($action === 'back') {
                    $step = 3;
                }

                if ($action === 'run_migrations') {
                    if (($databaseState['initialized'] ?? false) === true) {
                        $step = 5;
                    } elseif (($databaseState['saved'] ?? false) !== true) {
                        $errors[] = ['key' => 'errors.db_config_save_required'];
                        $step = 3;
                    } elseif (!$requirementsOk) {
                        $errors[] = ['key' => 'errors.requirements_not_met'];
                        $step = 2;
                    } elseif ($errors === []) {
                        try {
                            $dbConfig = $this->installerService->buildDatabaseConfig($databaseState);
                            $entityManager = $this->installerService->createInstallEntityManager($dbConfig['connection']);
                            $progress = $emit === null ? null : static function (string $stage, ?string $version) use ($emit): void {
                                $emit(['event' => $stage, 'version' => $version]);
                            };
                            try {
                                $this->installerService->initializeDatabase($entityManager, $progress);
                            } finally {
                                $entityManager->clear();
                                $entityManager->getConnection()->close();
                            }
                            $databaseState['initialized'] = true;
                            $success[] = ['key' => 'messages.db_migrations_success'];
                            $step = 5;
                        } catch (DbalException $exception) {
                            $this->installerService->logException($exception, 'Database migrations failed during installer.');
                            $errors[] = $this->resolveDatabaseMigrationError($databaseState, $exception);
                        } catch (\Throwable $exception) {
                            $this->installerService->logException($exception, 'Database migrations failed during installer.');
                            $errors[] = $this->resolveDatabaseMigrationError($databaseState, $exception);
                        }
                    }
                }
            } elseif ($step === 5) {
                $applicationState = [
                    'site_name' => trim(ScalarValue::text($payload['site_name'] ?? $applicationState['site_name'])),
                    'site_host' => strtolower(trim(ScalarValue::text($payload['site_host'] ?? $applicationState['site_host']))),
                    'admin_name' => trim(ScalarValue::text($payload['admin_name'] ?? $applicationState['admin_name'])),
                    'admin_email' => trim(ScalarValue::text($payload['admin_email'] ?? $applicationState['admin_email'])),
                    'admin_ssh_key' => trim(ScalarValue::text($payload['admin_ssh_key'] ?? $applicationState['admin_ssh_key'])),
                    'cms_enabled' => ($payload['cms_enabled'] ?? $applicationState['cms_enabled']) === '0' ? '0' : '1',
                    'cms_template' => trim(ScalarValue::text($payload['cms_template'] ?? $applicationState['cms_template'])),
                    'cms_homepage_slug' => trim(ScalarValue::text($payload['cms_homepage_slug'] ?? $applicationState['cms_homepage_slug'])),
                ];
                $settingsState['instance_base_dir'] = trim(ScalarValue::text($payload['instance_base_dir'] ?? $settingsState['instance_base_dir']));

                if ($databaseState['password'] === '' && $storedPassword !== '') {
                    $databaseState['password'] = $storedPassword;
                }

                $adminPassword = ScalarValue::text($payload['admin_password'] ?? '');
                $adminPasswordConfirm = ScalarValue::text($payload['admin_password_confirm'] ?? '');

                if ($applicationState['cms_homepage_slug'] === '') {
                    $applicationState['cms_homepage_slug'] = 'startseite';
                }

                if ($action === 'back') {
                    $step = 4;
                } elseif ($action === 'install') {
                    $errors = [...$errors, ...$this->validateApplicationInput($applicationState, $adminPassword, $adminPasswordConfirm)];
                    try {
                        $settingsState['instance_base_dir'] = InstanceBaseDirectory::normalize($settingsState['instance_base_dir'] !== '' ? $settingsState['instance_base_dir'] : '/home');
                    } catch (\InvalidArgumentException) {
                        $errors[] = ['key' => 'errors.instance_base_dir_invalid'];
                    }
                }

                if ($errors === [] && $action === 'install') {
                    $validationErrors = $this->installerService->validateDatabaseInput($databaseState);
                    foreach ($validationErrors as $validationError) {
                        $errors[] = $validationError;
                    }

                    if ($errors !== [] || ($databaseState['saved'] ?? false) !== true) {
                        if ($errors === []) {
                            $errors[] = ['key' => 'errors.db_config_save_required'];
                        }
                        $step = 3;
                    } elseif (($databaseState['initialized'] ?? false) !== true) {
                        $errors[] = ['key' => 'errors.db_migrations_not_run'];
                        $step = 4;
                    } else {
                        $requirements = $this->installerService->checkRequirements();
                        $requirementsOk = $this->installerService->requirementsSatisfied($requirements);

                        if (!$requirementsOk) {
                            $errors[] = ['key' => 'errors.requirements_not_met'];
                        } else {
                            try {
                                $dbConfig = $this->installerService->buildDatabaseConfig($databaseState);
                                $dbVersion = $this->installerService->testDbConnection($dbConfig);
                                $databaseState['version'] = $dbVersion;
                                $persistentConfig = $this->installerService->buildPersistentDatabaseConfig($databaseState);
                                $this->installerService->storeDatabaseConfig($persistentConfig);

                                $entityManager = $this->installerService->createInstallEntityManager($dbConfig['connection']);
                                $this->installerService->createSiteAndAdmin($entityManager, $applicationState, $adminPassword);
                                $this->installerService->storeAppSettings($entityManager, $settingsState);

                                $this->installerService->writeLock();
                                $this->installerService->clearState();
                                $this->installerService->clearDebugReport();

                                $loginUrl = '/login?lang=' . $request->getLocale();

                                return new Response($this->twig->render('install/success.html.twig', [
                                    'loginUrl' => $loginUrl,
                                    'cmsEnabled' => $applicationState['cms_enabled'] === '1',
                                    'step' => 5,
                                ]));
                            } catch (InstallerSshKeyException) {
                                $errors[] = ['key' => 'errors.admin_ssh_key_store_failed'];
                            } catch (TableNotFoundException $exception) {
                                $this->installerService->logException($exception, 'Database table missing during installation — migrations incomplete.');
                                $databaseState['initialized'] = false;
                                $step = 4;
                                $errors[] = ['key' => 'errors.db_migrations_not_run'];
                            } catch (DbalException $exception) {
                                $this->installerService->logException($exception, 'Database connection failed during installation.');
                                $errors[] = $this->resolveDatabaseConnectionError($databaseState, $exception);
                            } catch (\Throwable $exception) {
                                $this->installerService->logException($exception, 'Installer failed during install step.');
                                $errors[] = ['key' => 'errors.install_failed'];
                            }
                        }
                    }
                }
            }

            $databaseState['password'] = ScalarValue::text($databaseState['password'] ?? '');
            $stateSaved = $this->installerService->writeState([
                'step' => $step,
                'database' => $databaseState,
                'application' => $applicationState,
                'settings' => $settingsState,
            ]);
            if (!$stateSaved) {
                $errors[] = ['key' => 'errors.install_state_unwritable'];
                if ($action === 'run_migrations') {
                    $step = 4;
                    $databaseState['initialized'] = false;
                    $success = [];
                }
            }

            if ($errors !== []) {
                $this->installerService->writeDebugReport($this->buildDebugReport(
                    $requirements,
                    $databaseState,
                    $applicationState,
                    $settingsState,
                    $errors,
                ));
                $debugAvailable = true;
            }
        }

        if ($emit !== null) {
            if ($step === 5 && $errors === [] && ($databaseState['initialized'] ?? false) === true) {
                $emit(['event' => 'complete']);
            } else {
                $error = $errors === [] ? ['key' => 'errors.db_migrations_failed'] : $errors[array_key_last($errors)];
                $emit([
                    'event' => 'failed',
                    'message' => $this->translator->trans($error['key'], $error['params'] ?? [], 'installer', $request->getLocale()),
                    'debug' => $debugAvailable,
                ]);
            }

            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $viewDatabase = $databaseState;
        $viewDatabase['password'] = '';

        $template = match ($step) {
            1 => 'install/step1.html.twig',
            2 => 'install/step2_requirements.html.twig',
            3 => 'install/step3_database.html.twig',
            4 => 'install/step4_migrations.html.twig',
            default => 'install/step5_app.html.twig',
        };

        return new Response($this->twig->render($template, [
            'step' => $step,
            'errors' => $errors,
            'success' => $success,
            'database' => $viewDatabase,
            'application' => $applicationState,
            'settings' => $settingsState,
            'requirements' => $requirements,
            'requirementsOk' => $requirementsOk,
            'phpVersion' => PHP_VERSION,
            'phpExtensions' => $this->installerService->getPhpExtensions(),
            'dbVersion' => $dbVersion,
            'databaseConfigPath' => $this->installerService->getDatabaseConfigPath(),
            'hasStoredPassword' => $storedPassword !== '',
            'debugAvailable' => $debugAvailable,
        ]));
    }

    #[Route(path: '/install/debug', name: 'public_install_debug', methods: ['GET'])]
    public function debugReport(): Response
    {
        if ($this->installerService->isLocked()) {
            return new Response('', Response::HTTP_FORBIDDEN);
        }

        $path = $this->installerService->getDebugReportPath();
        if (!file_exists($path)) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        return new BinaryFileResponse($path);
    }

    /**
     * @param array{site_name: string, site_host: string, admin_name: string, admin_email: string, admin_ssh_key: string, cms_enabled: '0'|'1', cms_template: string, cms_homepage_slug: string} $application
     * @return list<array{key: string}>
     */
    private function validateApplicationInput(array $application, string $password, string $confirmation): array
    {
        $errors = [];
        if ($application['site_name'] === '' || $application['site_host'] === '') {
            $errors[] = ['key' => 'errors.site_required'];
        } elseif (mb_strlen($application['site_name']) > 160) {
            $errors[] = ['key' => 'errors.site_name_too_long'];
        }
        $host = $application['site_host'];
        if ($host !== '' && (strlen($host) > 160 || !(
            filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false
            || (str_starts_with($host, '[') && str_ends_with($host, ']') && filter_var(substr($host, 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false)
        ))) {
            $errors[] = ['key' => 'errors.site_host_invalid'];
        }
        if ($application['admin_name'] === '') {
            $errors[] = ['key' => 'errors.admin_name_required'];
        } elseif (mb_strlen($application['admin_name']) > 120) {
            $errors[] = ['key' => 'errors.admin_name_too_long'];
        }
        if (strlen($application['admin_email']) > 180 || !filter_var($application['admin_email'], FILTER_VALIDATE_EMAIL)) {
            $errors[] = ['key' => 'errors.email_invalid'];
        }
        if ($application['admin_ssh_key'] !== '' && !$this->isValidSshPublicKey($application['admin_ssh_key'])) {
            $errors[] = ['key' => 'errors.admin_ssh_key_invalid'];
        }
        if (!in_array($application['cms_template'], ThemeResolver::SUPPORTED_THEMES, true)) {
            $errors[] = ['key' => 'errors.cms_template_invalid'];
        }
        $slug = $application['cms_homepage_slug'];
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,159}$/D', $slug) || $this->pageResolver->isReservedSlug($slug)) {
            $errors[] = ['key' => 'errors.cms_homepage_slug_invalid'];
        }
        if (mb_strlen($password) < 8) {
            $errors[] = ['key' => 'errors.password_length'];
        }
        if ($password !== $confirmation) {
            $errors[] = ['key' => 'errors.password_mismatch'];
        }

        return $errors;
    }

    /**
     * @param array<string, mixed> $databaseState
     *
     * @return array{key: string, params?: array{'%extension%': string}}
     */
    private function resolveDatabaseConnectionError(array $databaseState, \Throwable $exception): array
    {
        if ($this->isMissingDriverException($exception)) {
            $extension = $this->resolveDriverExtension($databaseState);
            if (extension_loaded($extension)) {
                return ['key' => 'errors.db_connection_failed'];
            }

            return [
                'key' => 'errors.missing_extension',
                'params' => ['%extension%' => $extension],
            ];
        }

        return ['key' => 'errors.db_connection_failed'];
    }

    /**
     * @param array<string, mixed> $databaseState
     * @return array{key: string, params?: array<string, string>}
     */
    private function resolveDatabaseMigrationError(array $databaseState, \Throwable $exception): array
    {
        $phpVersionError = $this->resolvePhpVersionRequirementError($exception);
        if ($phpVersionError !== null) {
            return $phpVersionError;
        }

        if ($this->isMissingDriverException($exception)) {
            if (!extension_loaded('pdo_mysql')) {
                return [
                    'key' => 'errors.missing_extension',
                    'params' => ['%extension%' => 'pdo_mysql'],
                ];
            }
        }

        return ['key' => 'errors.db_migrations_failed'];
    }

    /**
     * @return array{key: string, params: array<string, string>}|null
     */
    private function resolvePhpVersionRequirementError(\Throwable $exception): ?array
    {
        $current = $exception;

        while (true) {
            if (preg_match('/require a PHP version ">=\\s*([0-9.]+)".*You are running\\s*([0-9.]+)/si', $current->getMessage(), $matches) === 1) {
                return [
                    'key' => 'errors.php_version_too_low',
                    'params' => [
                        '%required%' => $matches[1],
                        '%current%' => $matches[2],
                    ],
                ];
            }

            $previous = $current->getPrevious();
            if ($previous === null) {
                return null;
            }

            $current = $previous;
        }
    }

    private function isMissingDriverException(\Throwable $exception): bool
    {
        $current = $exception;
        while (true) {
            if (str_contains($current->getMessage(), 'could not find driver')) {
                return true;
            }

            $previous = $current->getPrevious();
            if ($previous === null) {
                return false;
            }

            $current = $previous;
        }
    }

    /**
     * @param array<string, mixed> $databaseState
     */
    private function resolveDriverExtension(array $databaseState): string
    {
        $driver = ScalarValue::text($databaseState['driver'] ?? null);
        $driverName = $driver !== '' ? $driver : 'pdo_mysql';

        return match ($driverName) {
            'mysqli' => 'mysqli',
            'pdo_mysql' => 'pdo_mysql',
            default => 'pdo_mysql',
        };
    }

    private function isValidSshPublicKey(string $sshKey): bool
    {
        $sshKey = trim($sshKey);
        if ($sshKey === '') {
            return false;
        }

        return (bool) preg_match(
            '/^(ssh-(?:rsa|ed25519)|ecdsa-sha2-nistp(?:256|384|521)|sk-ssh-ed25519@openssh\\.com|sk-ecdsa-sha2-nistp256@openssh\\.com)\\s+[A-Za-z0-9+\\/=]+(?:\\s+.+)?$/',
            $sshKey,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $requirements
     * @param array<int, array<string, mixed>> $errors
     * @param array<string, mixed> $databaseState
     * @param array<string, mixed> $applicationState
     * @param array<string, mixed> $settingsState
     *
     * @return array<string, mixed>
     */
    private function buildDebugReport(
        array $requirements,
        array $databaseState,
        array $applicationState,
        array $settingsState,
        array $errors,
    ): array {
        $databaseState['password'] = '***';
        if (array_key_exists('sftp_password', $settingsState)) {
            $settingsState['sftp_password'] = '***';
        }
        if (array_key_exists('sftp_private_key', $settingsState)) {
            $settingsState['sftp_private_key'] = '***';
        }
        if (array_key_exists('sftp_private_key_passphrase', $settingsState)) {
            $settingsState['sftp_private_key_passphrase'] = '***';
        }
        if (array_key_exists('admin_ssh_key', $applicationState)) {
            $applicationState['admin_ssh_key'] = '***';
        }

        return [
            'timestamp' => (new \DateTimeImmutable())->format(DATE_ATOM),
            'php_version' => PHP_VERSION,
            'extensions' => $this->installerService->getPhpExtensions(),
            'requirements' => $requirements,
            'database' => $databaseState,
            'application' => $applicationState,
            'settings' => $settingsState,
            'errors' => $errors,
        ];
    }
}
