<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI\Controller\Admin;

use App\Infrastructure\Http\RequestActor;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\DiskEnforcementService;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\InvoicePreferences;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\InstanceUpdatePolicy;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameserverInstallDirectory;
use App\Module\Gameserver\Application\GameServerInstallPathManager;
use App\Module\Gameserver\Domain\Enum\GameserverStorageMode;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Repository\AgentRepositoryInterface;
use App\Repository\TemplateRepository;
use App\Repository\UserRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AdminShopProvisioningController
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly TemplateRepository $templateRepository,
        private readonly AgentRepositoryInterface $agentRepository,
        private readonly PortBlockRepositoryInterface $portBlockRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly DiskEnforcementService $diskEnforcementService,
        private readonly AppSettingsServiceInterface $appSettingsService,
        private readonly EntityManagerInterface $entityManager,
        private readonly GameServerInstallPathManager $installPathManager,
        private readonly GameserverInstallDirectory $installDirectories,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/api/admin/shop/provision', name: 'admin_shop_provision', methods: ['POST'])]
    #[Route(path: '/api/v1/admin/shop/provision', name: 'admin_shop_provision_v1', methods: ['POST'])]
    public function provision(Request $request): JsonResponse
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User || !$actor->isAdmin()) {
            return new JsonResponse(['error' => $this->translator->trans('error_unauthorized')], JsonResponse::HTTP_UNAUTHORIZED);
        }

        $payload = $request->toArray();
        $email = trim((string) ($payload['email'] ?? ''));
        $templateId = \App\Infrastructure\Config\ScalarValue::text($payload['template_id'] ?? null);
        $nodeId = (string) ($payload['node_id'] ?? '');
        $cpuLimitValue = $payload['cpu_limit'] ?? null;
        $ramLimitValue = $payload['ram_limit'] ?? null;
        $diskLimitValue = $payload['disk_limit'] ?? null;
        $portBlockId = \App\Infrastructure\Config\ScalarValue::text($payload['port_block_id'] ?? null);
        $password = (string) ($payload['password'] ?? '');
        $instanceBaseDir = trim((string) ($payload['instance_base_dir'] ?? ''));

        if ($email === '' || $templateId === '' || $nodeId === '' || $cpuLimitValue === null || $ramLimitValue === null || $diskLimitValue === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_missing_required_fields')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if (!is_numeric($cpuLimitValue) || !is_numeric($ramLimitValue) || !is_numeric($diskLimitValue)) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_limits_must_be_numeric')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $cpuLimit = (int) $cpuLimitValue;
        $ramLimit = (int) $ramLimitValue;
        $diskLimit = (int) $diskLimitValue;

        if ($cpuLimit <= 0 || $ramLimit <= 0 || $diskLimit <= 0) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_limits_must_be_positive')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $customer = $this->userRepository->findOneByEmail($email);
        $isNewCustomer = false;
        $generatedPassword = null;

        if ($customer === null) {
            $customer = new User($email, UserType::Customer);
            if ($password === '') {
                $generatedPassword = bin2hex(random_bytes(12));
                $password = $generatedPassword;
            }
            $customer->setPasswordHash($this->passwordHasher->hashPassword($customer, $password));

            $this->entityManager->persist($customer);
            $preferences = new InvoicePreferences($customer, 'de_DE', true, true, 'manual', 'de');
            $this->entityManager->persist($preferences);
            $this->entityManager->flush();

            $this->auditLogger->log($actor, 'user.created', [
                'user_id' => $customer->getId(),
                'email' => $customer->getEmail(),
                'type' => $customer->getType()->value,
                'source' => 'shop.checkout',
            ]);

            $isNewCustomer = true;
        } elseif ($customer->getType() !== UserType::Customer) {
            return new JsonResponse(['error' => $this->translator->trans('shop_user_not_customer')], JsonResponse::HTTP_CONFLICT);
        }

        $template = $this->templateRepository->find($templateId);
        if ($template === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_template_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        $node = $this->agentRepository->find($nodeId);
        if ($node === null) {
            return new JsonResponse(['error' => $this->translator->trans('gs_api_node_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if ($instanceBaseDir === '') {
            try {
                $instanceBaseDir = $this->installDirectories->configured($node)[0] ?? $this->resolveDefaultInstanceBaseDir($node);
            } catch (\InvalidArgumentException $exception) {
                return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
            }
        }
        if (!$this->isAbsolutePath($instanceBaseDir)) {
            return new JsonResponse(['error' => 'Instance base dir must be an absolute path.'], JsonResponse::HTTP_BAD_REQUEST);
        }
        if (!$this->isTemplateSupportedOnNode($template->getSupportedOs(), $node)) {
            return new JsonResponse(['error' => 'Template does not support the selected node operating system.'], JsonResponse::HTTP_BAD_REQUEST);
        }

        $blockMessage = $this->diskEnforcementService->guardNodeProvisioning($node, new \DateTimeImmutable());
        if ($blockMessage !== null) {
            return new JsonResponse(['error' => $blockMessage], JsonResponse::HTTP_BAD_REQUEST);
        }

        $portBlock = null;
        if ($portBlockId !== '') {
            $portBlock = $this->portBlockRepository->find($portBlockId);
            if ($portBlock === null) {
                return new JsonResponse(['error' => 'Port block not found.'], JsonResponse::HTTP_NOT_FOUND);
            }
            if ($portBlock->getCustomer()->getId() !== $customer->getId()) {
                return new JsonResponse(['error' => 'Port block does not belong to customer.'], JsonResponse::HTTP_FORBIDDEN);
            }
            if ($portBlock->getInstance() !== null) {
                return new JsonResponse(['error' => 'Port block is already assigned.'], JsonResponse::HTTP_CONFLICT);
            }
            if ($portBlock->getPool()->getNode()->getId() !== $node->getId()) {
                return new JsonResponse(['error' => 'Port block does not belong to selected node.'], JsonResponse::HTTP_BAD_REQUEST);
            }
        }

        $instance = new Instance(
            $customer,
            $template,
            $node,
            $cpuLimit,
            $ramLimit,
            $diskLimit,
            $portBlock?->getId(),
            InstanceStatus::PendingSetup,
            InstanceUpdatePolicy::Manual,
        );
        $instance->setInstanceBaseDir($instanceBaseDir);
        $instance->setStorageMode(GameserverStorageMode::Dedicated);

        $this->entityManager->persist($instance);
        $this->entityManager->flush();
        $this->installPathManager->ensureInstallPath($instance);

        if ($portBlock !== null) {
            $portBlock->assignInstance($instance);
            $this->entityManager->persist($portBlock);
            $this->auditLogger->log($actor, 'port_block.assigned', [
                'port_block_id' => $portBlock->getId(),
                'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
                'customer_id' => $customer->getId(),
            ]);
        }

        $this->auditLogger->log($actor, 'instance.created', [
            'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
            'customer_id' => $customer->getId(),
            'template_id' => $template->getId(),
            'node_id' => $node->getId(),
            'cpu_limit' => $cpuLimit,
            'ram_limit' => $ramLimit,
            'disk_limit' => $diskLimit,
            'port_block_id' => $instance->getPortBlockId(),
            'source' => 'shop.checkout',
        ]);

        $this->auditLogger->log($actor, 'shop.checkout.provisioned', [
            'customer_id' => $customer->getId(),
            'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
            'template_id' => $template->getId(),
            'node_id' => $node->getId(),
            'email' => $customer->getEmail(),
        ]);

        $this->entityManager->flush();

        $response = [
            'customer_id' => $customer->getId(),
            'instance_id' => $instance->getId(),
            'install_path' => $instance->getInstallPath(),
            'customer_created' => $isNewCustomer,
        ];

        if ($generatedPassword !== null) {
            $response['generated_password'] = $generatedPassword;
        }

        return new JsonResponse($response, JsonResponse::HTTP_CREATED);
    }

    private function resolveDefaultInstanceBaseDir(\App\Module\Core\Domain\Entity\Agent $node): string
    {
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

    private function resolveNodeOs(\App\Module\Core\Domain\Entity\Agent $node): ?string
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
    private function isTemplateSupportedOnNode(array $supportedOs, \App\Module\Core\Domain\Entity\Agent $node): bool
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

}
