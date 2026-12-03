<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Config\ScalarValue;
use App\Infrastructure\Http\ApiReadPage;
use App\Infrastructure\Http\RequestActor;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DatabaseNamingPolicyInterface;
use App\Module\Core\Application\DatabaseProvisioningServiceInterface;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Domain\Entity\Database;
use App\Module\Core\Domain\Entity\DatabaseNode;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\EngineType;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelAdmin\UI\StaffInventoryView;
use App\Repository\AgentRepositoryInterface;
use App\Repository\DatabaseNodeRepositoryInterface;
use App\Repository\DatabaseRepositoryInterface;
use App\Repository\UserRepositoryInterface;
use App\Security\AdminGroupPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/admin/databases')]
final class AdminDatabaseController
{
    public function __construct(
        private readonly DatabaseRepositoryInterface $databaseRepository,
        private readonly DatabaseNodeRepositoryInterface $databaseNodeRepository,
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly UserRepositoryInterface $userRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly DatabaseProvisioningServiceInterface $provisioningService,
        private readonly DatabaseNamingPolicyInterface $namingPolicy,
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly StaffInventoryView $staffInventory,
    ) {
    }

    #[Route(path: '', name: 'admin_databases', methods: ['GET'])]
    public function index(Request $request): Response
    {
        if (RequestActor::user($request)?->getType() === UserType::AdminStaff
            && AdminGroupPolicy::can($request, 'admin_databases', $request->getMethod())) {
            $page = ApiReadPage::fromRequest($request);
            /** @var list<array<string, scalar|null>> $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('d.id AS id', 'd.name AS name', 'd.engine AS engine', 'd.status AS status')
                ->from(Database::class, 'd')
                ->orderBy('d.id', 'DESC')
                ->setFirstResult($page->offset)
                ->setMaxResults($page->limit + 1)
                ->getQuery()
                ->getScalarResult();

            return $this->staffInventory->render('admin_databases', 'databases', 'inventory.title.databases', [
                'id' => 'inventory.column.id',
                'name' => 'inventory.column.name',
                'engine' => 'inventory.column.engine',
                'status' => 'inventory.column.status',
            ], $rows, $page);
        }

        if (!$this->isAdmin($request)) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $databases = $this->databaseRepository->findBy([], ['updatedAt' => 'DESC'], 200);
        $customers = $this->userRepository->findBy(['type' => UserType::Customer->value], ['email' => 'ASC'], 200);
        $databaseNodes = $this->databaseNodeRepository->findBy([], ['updatedAt' => 'DESC'], 200);
        $nodeCandidates = $this->databaseNodeRepository->findActiveByEngine();
        $agents = array_filter(
            $this->agentRepository->findBy([], ['updatedAt' => 'DESC'], 200),
            static fn ($agent) => in_array('DB', $agent->getRoles(), true),
        );

        return new Response($this->twig->render('admin/databases/index.html.twig', [
            'databases' => $databases,
            'customers' => $customers,
            'engines' => EngineType::values(),
            'databaseNodes' => $databaseNodes,
            'nodeCandidates' => $nodeCandidates,
            'agents' => $agents,
            'activeNav' => 'databases',
        ]));
    }

    #[Route(path: '', name: 'admin_databases_create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $customerId = (int) $request->request->get('customer_id', 0);
        $nodeId = (int) $request->request->get('node_id', 0);
        $name = trim((string) $request->request->get('name', ''));
        $username = trim((string) $request->request->get('username', ''));
        $password = (string) $request->request->get('password', '');

        $errors = [];
        $customer = $customerId > 0 ? $this->userRepository->find($customerId) : null;
        $node = $nodeId > 0 ? $this->databaseNodeRepository->find($nodeId) : null;

        if (!$customer instanceof User || $customer->getType() !== UserType::Customer) {
            $errors[] = 'Customer is required.';
        }
        if (!$node instanceof DatabaseNode) {
            $errors[] = 'Database node is required.';
        } elseif (!$node->isActive()) {
            $errors[] = 'Database node is inactive.';
        }
        if ($name === '') {
            $errors[] = 'Database name is required.';
        }
        if ($username === '') {
            $errors[] = 'Username is required.';
        }
        if (mb_strlen($password) < 8) {
            $errors[] = 'Password must contain at least 8 characters.';
        }
        $errors = array_merge($errors, $this->namingPolicy->validateDatabaseName($name));
        $errors = array_merge($errors, $this->namingPolicy->validateUsername($username));

        if ($customer instanceof User && $node instanceof DatabaseNode && $this->databaseRepository->findOneByCustomerAndName($customer, $node->getEngine(), $name) instanceof Database) {
            $errors[] = 'Database name already exists for this customer.';
        }
        if ($customer instanceof User && $node instanceof DatabaseNode && $this->databaseRepository->findOneByCustomerAndUsername($customer, $node->getEngine(), $username) instanceof Database) {
            $errors[] = 'Database username already exists for this customer.';
        }

        if ($errors !== [] || !$customer instanceof User || !$node instanceof DatabaseNode) {
            return $this->renderWithErrors($errors);
        }

        $encryptedPassword = $this->encryptionService->encrypt($password);
        $database = new Database(
            $customer,
            $node->getEngine(),
            $node->getHost(),
            $node->getPort(),
            $name,
            $username,
            $encryptedPassword,
            $node,
        );

        $this->entityManager->persist($database);
        $this->entityManager->flush();

        $agentId = $node->getAgent()->getId();
        $jobs = $this->provisioningService->buildCreateJobs($database, $agentId);
        foreach ($jobs as $job) {
            $this->entityManager->persist($job);
        }

        $this->auditLogger->log($actor, 'database.created', [
            'database_id' => $database->getId(),
            'customer_id' => $database->getCustomer()->getId(),
            'engine' => $database->getEngine(),
            'host' => $database->getHost(),
            'port' => $database->getPort(),
            'name' => $database->getName(),
            'username' => $database->getUsername(),
            'job_id' => $jobs[0]->getId(),
            'database_node_id' => $node->getId(),
            'agent_id' => $agentId,
        ]);

        $this->entityManager->flush();

        return $this->renderWithErrors();
    }

    #[Route(path: '/{id}/password', name: 'admin_databases_password_reset', methods: ['POST'])]
    public function resetPassword(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $database = $this->databaseRepository->find($id);
        if ($database === null) {
            return new Response('Database not found.', Response::HTTP_NOT_FOUND);
        }

        $password = (string) $request->request->get('password', '');
        if (mb_strlen($password) < 8) {
            return $this->renderWithErrors(['Password must contain at least 8 characters.']);
        }

        $encryptedPassword = $this->encryptionService->encrypt($password);
        $database->setEncryptedPassword($encryptedPassword);

        $agentId = $database->getNode()?->getAgent()->getId() ?? '';
        $job = $this->provisioningService->buildPasswordRotateJob($database, $agentId);
        $this->entityManager->persist($job);

        $this->auditLogger->log($actor, 'database.password_reset', [
            'database_id' => $database->getId(),
            'name' => $database->getName(),
            'username' => $database->getUsername(),
            'job_id' => $job->getId(),
            'database_node_id' => $database->getNode()?->getId(),
            'agent_id' => $agentId,
        ]);

        $this->entityManager->flush();

        return $this->renderWithErrors();
    }

    #[Route(path: '/{id}/delete', name: 'admin_databases_delete', methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $database = $this->databaseRepository->find($id);
        if ($database === null) {
            return new Response('Database not found.', Response::HTTP_NOT_FOUND);
        }

        $agentId = $database->getNode()?->getAgent()->getId() ?? '';
        $job = $this->provisioningService->buildDeleteJob($database, $agentId);
        $this->entityManager->persist($job);

        $this->auditLogger->log($actor, 'database.deleted', [
            'database_id' => $database->getId(),
            'name' => $database->getName(),
            'username' => $database->getUsername(),
            'job_id' => $job->getId(),
            'database_node_id' => $database->getNode()?->getId(),
            'agent_id' => $agentId,
        ]);

        $this->entityManager->remove($database);
        $this->entityManager->flush();

        return new Response('', Response::HTTP_SEE_OTHER, ['Location' => '/admin/databases']);
    }


    #[Route(path: '/customers/{id}/limit', name: 'admin_database_customer_limit', methods: ['POST'])]
    public function updateCustomerLimit(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $customer = $this->userRepository->find($id);
        if (!$customer instanceof User || $customer->getType() !== UserType::Customer) {
            return $this->renderWithErrors(['Customer not found.']);
        }

        $limit = max(0, (int) $request->request->get('database_limit', 0));
        $previousLimit = $customer->getDatabaseLimit();
        $customer->setDatabaseLimit($limit);
        $this->auditLogger->log($actor, 'database.customer_limit_updated', [
            'customer_id' => $customer->getId(),
            'previous_limit' => $previousLimit,
            'database_limit' => $limit,
        ]);
        $this->entityManager->flush();

        return $this->renderWithErrors();
    }

    #[Route(path: '/nodes', name: 'admin_database_nodes_create', methods: ['POST'])]
    public function createNode(Request $request): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $name = trim((string) $request->request->get('name', ''));
        $engine = strtolower(trim((string) $request->request->get('engine', '')));
        $tlsMode = strtolower(trim((string) $request->request->get('tls_mode', 'off')));
        $adminUser = trim((string) $request->request->get('admin_user', ''));
        $adminSecret = trim((string) $request->request->get('admin_secret', ''));
        $caCert = trim((string) $request->request->get('ca_cert', ''));
        $tags = array_filter(array_map('trim', explode(',', (string) $request->request->get('tags', ''))));
        $host = trim((string) $request->request->get('host', ''));
        $port = (int) $request->request->get('port', 0);
        $agentId = trim((string) $request->request->get('agent_id', ''));

        $errors = [];
        if ($name === '') {
            $errors[] = 'Name is required.';
        }
        if (!in_array($engine, EngineType::values(), true)) {
            $errors[] = 'Engine is invalid.';
        }
        if ($host === '') {
            $errors[] = 'Host is required.';
        }
        if ($port <= 0 || $port > 65535) {
            $errors[] = 'Port must be between 1 and 65535.';
        }
        $agent = $agentId !== '' ? $this->agentRepository->find($agentId) : null;
        if ($agent === null) {
            $errors[] = 'Agent is required.';
        } elseif (!in_array('DB', $agent->getRoles(), true)) {
            $errors[] = 'Agent must have the DB role.';
        }

        if ($errors !== [] || $agent === null) {
            return $this->renderWithErrors($errors);
        }

        $node = new DatabaseNode($name, $engine, $host, $port, $agent);
        $node->setTlsMode(in_array($tlsMode, ['off', 'required', 'verify_ca', 'verify_full'], true) ? $tlsMode : 'off');
        $node->setCaCert($caCert !== '' ? $caCert : null);
        $node->setTags($tags);
        $node->setAdminUser($adminUser !== '' ? $adminUser : null);
        if ($adminSecret !== '') {
            $node->setEncryptedAdminSecret($this->encryptionService->encrypt($adminSecret));
        }
        $this->entityManager->persist($node);
        $this->entityManager->flush();
        $this->auditLogger->log($actor, 'database.node.created', [
            'database_node_id' => $node->getId(),
            'name' => $node->getName(),
            'engine' => $node->getEngine(),
            'host' => $node->getHost(),
            'port' => $node->getPort(),
            'agent_id' => $agent->getId(),
        ]);
        $this->entityManager->flush();

        return $this->renderWithErrors();
    }

    #[Route(path: '/nodes/{id}/toggle', name: 'admin_database_nodes_toggle', methods: ['POST'])]
    public function toggleNode(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->databaseNodeRepository->find($id);
        if ($node === null) {
            return new Response('Database node not found.', Response::HTTP_NOT_FOUND);
        }

        $node->setIsActive(!$node->isActive());
        $this->auditLogger->log($actor, 'database.node.toggled', [
            'database_node_id' => $node->getId(),
            'is_active' => $node->isActive(),
        ]);
        $this->entityManager->flush();

        return $this->renderWithErrors();
    }

    #[Route(path: '/nodes/{id}/health', name: 'admin_database_nodes_health', methods: ['POST'])]
    public function checkNodeHealth(Request $request, int $id): Response
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new Response($this->translator->trans('error_forbidden'), Response::HTTP_FORBIDDEN);
        }

        $node = $this->databaseNodeRepository->find($id);
        if ($node === null) {
            return new Response('Database node not found.', Response::HTTP_NOT_FOUND);
        }

        $host = $node->getHost();
        $port = $node->getPort();
        $timeout = 2.5;
        try {
            $dsn = match (strtolower($node->getEngine())) {
                EngineType::Postgresql->value => sprintf('pgsql:host=%s;port=%d;dbname=postgres', $host, $port),
                EngineType::Mysql->value, EngineType::Mariadb->value => sprintf('mysql:host=%s;port=%d;dbname=information_schema;charset=utf8mb4', $host, $port),
                default => throw new \RuntimeException('Unsupported database engine for health check.'),
            };
            $encrypted = $node->getEncryptedAdminSecret();
            $secret = $encrypted === null ? '' : $this->encryptionService->decrypt([
                'key_id' => ScalarValue::text($encrypted['key_id'] ?? ''),
                'nonce' => ScalarValue::text($encrypted['nonce'] ?? ''),
                'ciphertext' => ScalarValue::text($encrypted['ciphertext'] ?? ''),
            ]);
            $pdo = new \PDO($dsn, (string) $node->getAdminUser(), $secret, [\PDO::ATTR_TIMEOUT => (int) $timeout]);
            $pdo->query('SELECT 1');
            $node->markHealthy('SELECT 1 ok');
        } catch (\PDOException $exception) {
            $message = strtolower($exception->getMessage());
            $errorCode = str_contains($message, 'ssl') || str_contains($message, 'tls') ? 'db_node_tls_failed' : (str_contains($message, 'access denied') ? 'db_node_auth_failed' : 'db_node_connection_failed');
            $node->markUnhealthy($errorCode);
        } catch (\Throwable) {
            $errorCode = 'db_node_timeout';
            $node->markUnhealthy($errorCode);
        }

        $this->auditLogger->log($actor, 'database.node.health_checked', [
            'database_node_id' => $node->getId(),
            'status' => $node->getHealthStatus(),
            'message' => $node->getHealthMessage(),
        ]);
        $this->entityManager->flush();

        return $this->renderWithErrors();
    }

    private function renderWithErrors(array $errors = []): Response
    {
        $databases = $this->databaseRepository->findBy([], ['updatedAt' => 'DESC'], 200);
        $customers = $this->userRepository->findBy(['type' => UserType::Customer->value], ['email' => 'ASC'], 200);
        $databaseNodes = $this->databaseNodeRepository->findBy([], ['updatedAt' => 'DESC'], 200);
        $nodeCandidates = $this->databaseNodeRepository->findActiveByEngine();
        $agents = array_filter(
            $this->agentRepository->findBy([], ['updatedAt' => 'DESC'], 200),
            static fn ($agent) => in_array('DB', $agent->getRoles(), true),
        );

        return new Response($this->twig->render('admin/databases/index.html.twig', [
            'databases' => $databases,
            'customers' => $customers,
            'engines' => EngineType::values(),
            'databaseNodes' => $databaseNodes,
            'nodeCandidates' => $nodeCandidates,
            'agents' => $agents,
            'errors' => $errors,
            'activeNav' => 'databases',
        ]), $errors !== [] ? Response::HTTP_BAD_REQUEST : Response::HTTP_OK);
    }

    private function isAdmin(Request $request): bool
    {
        $actor = RequestActor::user($request);

        return $actor instanceof User && $actor->isAdmin();
    }

}
