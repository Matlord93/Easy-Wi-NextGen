<?php

declare(strict_types=1);

namespace App\Module\PanelCustomer\UI\Controller\Api;

use App\Infrastructure\Config\ScalarValue;
use App\Infrastructure\Http\RequestActor;
use App\Infrastructure\Http\ApiReadPage;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Application\MailLimitEnforcer;
use App\Module\Core\Application\MailPasswordHasher;
use App\Module\Core\Domain\Entity\Job;
use App\Module\Core\Domain\Entity\Domain;
use App\Module\Core\Domain\Entity\Mailbox;
use App\Module\Core\Domain\Entity\User;
use App\Repository\DomainRepositoryInterface;
use App\Repository\MailboxRepositoryInterface;
use App\Repository\MailDomainRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class MailboxApiController
{
    private const DEFAULT_MAIL_PORTS = [25, 465, 587, 110, 143, 993, 995];

    public function __construct(
        private readonly MailboxRepositoryInterface $mailboxRepository,
        private readonly DomainRepositoryInterface $domainRepository,
        private readonly MailDomainRepositoryInterface $mailDomainRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly AuditLoggerInterface $auditLogger,
        private readonly EncryptionServiceInterface $encryptionService,
        private readonly MailPasswordHasher $mailPasswordHasher,
        private readonly MailLimitEnforcer $mailLimitEnforcer,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/api/mailboxes', name: 'mailboxes_list', methods: ['GET'])]
    #[Route(path: '/api/v1/customer/mailboxes', name: 'mailboxes_list_v1', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $actor = $this->requireUser($request);
        $page = ApiReadPage::forToken($request);
        if ($page !== null) {
            if (!$actor->isCustomer()) {
                return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
            }
            $mailboxes = $this->mailboxRepository->findBy(['customer' => $actor], ['id' => 'DESC'], $page->limit + 1, $page->offset);

            return new JsonResponse([
                'mailboxes' => array_map(fn (Mailbox $mailbox): array => $this->normalizeMailbox($mailbox), array_slice($mailboxes, 0, $page->limit)),
                'next_offset' => $page->nextOffset(count($mailboxes)),
            ]);
        }

        $mailboxes = $actor->isAdmin()
            ? $this->mailboxRepository->findBy([], ['updatedAt' => 'DESC'])
            : $this->mailboxRepository->findByCustomer($actor);

        return new JsonResponse([
            'mailboxes' => array_map(fn (Mailbox $mailbox) => $this->normalizeMailbox($mailbox), $mailboxes),
        ]);
    }

    #[Route(path: '/api/mailboxes', name: 'mailboxes_create', methods: ['POST'])]
    #[Route(path: '/api/v1/customer/mailboxes', name: 'mailboxes_create_v1', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $actor = $this->requireUser($request);
        $payload = $this->parseJsonPayload($request);

        $formData = $this->validatePayload($payload, true);
        if ($formData instanceof JsonResponse) {
            return $formData;
        }

        $domain = $formData['domain'];
        if (!$this->canAccessDomain($actor, $domain)) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        if ($this->resolveMailAgentId($domain) === null) {
            return new JsonResponse(['error' => $this->translator->trans('error_no_mail_agent')], JsonResponse::HTTP_CONFLICT);
        }

        $passwordHash = $this->mailPasswordHasher->hash($formData['password']);
        $secretPayload = $this->encryptionService->encrypt($formData['password']);

        try {
            $mailbox = $this->entityManager->wrapInTransaction(function () use ($domain, $formData, $passwordHash, $secretPayload): Mailbox {
                $this->mailLimitEnforcer->lockDomainForMailboxCreate($domain);
                $mailDomain = $this->mailDomainRepository->findOneByDomain($domain);
                $limitError = $this->mailLimitEnforcer->canCreateMailbox($domain, $mailDomain, $formData['quota']);
                if ($limitError !== null) {
                    throw new \DomainException($limitError);
                }

                $mailbox = new Mailbox(
                    $domain,
                    $formData['local_part'],
                    $passwordHash,
                    $secretPayload,
                    $formData['quota'],
                    $formData['enabled'],
                );

                $this->entityManager->persist($mailbox);
                $this->entityManager->flush();

                return $mailbox;
            });
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_CONFLICT);
        }

        try {
            $job = $this->queueMailboxJob('mailbox.create', $mailbox, [
                'password_hash' => $passwordHash,
                'quota_mb' => (string) $mailbox->getQuota(),
                'enabled' => $mailbox->isEnabled() ? 'true' : 'false',
            ]);
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }
        $firewallJob = $this->queueMailboxFirewall($mailbox);

        $this->auditLogger->log($actor, 'mailbox.created', [
            'mailbox_id' => $mailbox->getId(),
            'domain_id' => $domain->getId(),
            'address' => $mailbox->getAddress(),
            'quota' => $mailbox->getQuota(),
            'enabled' => $mailbox->isEnabled(),
            'job_id' => $job->getId(),
            'firewall_job_id' => $firewallJob?->getId(),
        ]);

        $this->entityManager->flush();

        return new JsonResponse([
            'mailbox' => $this->normalizeMailbox($mailbox),
            'job_id' => $job->getId(),
            'firewall_job_id' => $firewallJob?->getId(),
        ], JsonResponse::HTTP_CREATED);
    }

    private function queueMailboxFirewall(Mailbox $mailbox): ?Job
    {
        $ports = array_values(array_unique(self::DEFAULT_MAIL_PORTS));

        $agentId = $this->resolveMailAgentId($mailbox->getDomain());
        if ($agentId === null) {
            return null;
        }
        $firewallJob = new Job('firewall.open_ports', [
            'agent_id' => $agentId,
            'mailbox_id' => (string) $mailbox->getId(),
            'ports' => implode(',', array_map('strval', $ports)),
        ]);
        $this->entityManager->persist($firewallJob);

        return $firewallJob;
    }

    #[Route(path: '/api/mailboxes/{id}/quota', name: 'mailboxes_quota_update', methods: ['PATCH'])]
    #[Route(path: '/api/v1/customer/mailboxes/{id}/quota', name: 'mailboxes_quota_update_v1', methods: ['PATCH'])]
    public function updateQuota(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $mailbox = $this->mailboxRepository->find($id);
        if ($mailbox === null) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->canAccessMailbox($actor, $mailbox)) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        $payload = $this->parseJsonPayload($request);
        $quotaValue = $payload['quota'] ?? null;
        if ($quotaValue === null || $quotaValue === '' || !is_numeric($quotaValue)) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_quota_must_be_numeric')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $quota = (int) $quotaValue;
        if ($quota < 0) {
            return new JsonResponse(['error' => $this->translator->trans('error_quota_must_be_positive')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($quota === $mailbox->getQuota()) {
            return new JsonResponse(['mailbox' => $this->normalizeMailbox($mailbox)]);
        }

        $previousQuota = $mailbox->getQuota();
        $mailbox->setQuota($quota);
        try {
            $job = $this->queueMailboxJob('mailbox.quota.update', $mailbox, [
                'quota_mb' => (string) $quota,
            ]);
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLogger->log($actor, 'mailbox.quota_updated', [
            'mailbox_id' => $mailbox->getId(),
            'address' => $mailbox->getAddress(),
            'previous_quota' => $previousQuota,
            'quota' => $quota,
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->flush();

        return new JsonResponse([
            'mailbox' => $this->normalizeMailbox($mailbox),
            'job_id' => $job->getId(),
        ]);
    }

    #[Route(path: '/api/mailboxes/{id}/status', name: 'mailboxes_status_update', methods: ['PATCH'])]
    #[Route(path: '/api/v1/customer/mailboxes/{id}/status', name: 'mailboxes_status_update_v1', methods: ['PATCH'])]
    public function updateStatus(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $mailbox = $this->mailboxRepository->find($id);
        if ($mailbox === null) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->canAccessMailbox($actor, $mailbox)) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        $payload = $this->parseJsonPayload($request);
        $enabledValue = $payload['enabled'] ?? null;
        if (!is_bool($enabledValue) && !is_numeric($enabledValue) && !is_string($enabledValue)) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_enabled_must_be_boolean')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $enabled = filter_var($enabledValue, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($enabled === null) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_enabled_must_be_boolean')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($enabled === $mailbox->isEnabled()) {
            return new JsonResponse(['mailbox' => $this->normalizeMailbox($mailbox)]);
        }

        $previousEnabled = $mailbox->isEnabled();
        $mailbox->setEnabled($enabled);
        $jobType = $enabled ? 'mailbox.enable' : 'mailbox.disable';
        try {
            $job = $this->queueMailboxJob($jobType, $mailbox, [
                'enabled' => $enabled ? 'true' : 'false',
            ]);
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLogger->log($actor, $enabled ? 'mailbox.enabled' : 'mailbox.disabled', [
            'mailbox_id' => $mailbox->getId(),
            'address' => $mailbox->getAddress(),
            'previous_enabled' => $previousEnabled,
            'enabled' => $enabled,
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->flush();

        return new JsonResponse([
            'mailbox' => $this->normalizeMailbox($mailbox),
            'job_id' => $job->getId(),
        ]);
    }

    #[Route(path: '/api/mailboxes/{id}/password', name: 'mailboxes_password_reset', methods: ['PATCH'])]
    #[Route(path: '/api/v1/customer/mailboxes/{id}/password', name: 'mailboxes_password_reset_v1', methods: ['PATCH'])]
    public function resetPassword(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $mailbox = $this->mailboxRepository->find($id);
        if ($mailbox === null) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->canAccessMailbox($actor, $mailbox)) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        $payload = $this->parseJsonPayload($request);
        $password = trim(ScalarValue::text($payload['password'] ?? ''));
        if ($password === '') {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_password_required')], JsonResponse::HTTP_BAD_REQUEST);
        }
        if (mb_strlen($password) < 8) {
            return new JsonResponse(['error' => $this->translator->trans('error_password_too_short')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $passwordHash = $this->mailPasswordHasher->hash($password);
        $secretPayload = $this->encryptionService->encrypt($password);
        $mailbox->setPassword($passwordHash, $secretPayload);

        try {
            $job = $this->queueMailboxJob('mailbox.password.reset', $mailbox, [
                'password_hash' => $passwordHash,
            ]);
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLogger->log($actor, 'mailbox.password_reset', [
            'mailbox_id' => $mailbox->getId(),
            'address' => $mailbox->getAddress(),
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->flush();

        return new JsonResponse([
            'mailbox' => $this->normalizeMailbox($mailbox),
            'job_id' => $job->getId(),
        ]);
    }

    #[Route(path: '/api/mailboxes/{id}', name: 'mailboxes_delete', methods: ['DELETE'])]
    #[Route(path: '/api/v1/customer/mailboxes/{id}', name: 'mailboxes_delete_v1', methods: ['DELETE'])]
    public function delete(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireUser($request);
        $mailbox = $this->mailboxRepository->find($id);
        if ($mailbox === null) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if (!$this->canAccessMailbox($actor, $mailbox)) {
            return new JsonResponse(['error' => $this->translator->trans('error_forbidden')], JsonResponse::HTTP_FORBIDDEN);
        }

        try {
            $job = $this->queueMailboxJob('mailbox.delete', $mailbox, []);
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->auditLogger->log($actor, 'mailbox.deleted', [
            'mailbox_id' => $mailbox->getId(),
            'address' => $mailbox->getAddress(),
            'job_id' => $job->getId(),
        ]);

        $this->entityManager->remove($mailbox);
        $this->entityManager->flush();

        return new JsonResponse([
            'job_id' => $job->getId(),
        ]);
    }

    private function requireUser(Request $request): User
    {
        $actor = RequestActor::user($request);
        if (!$actor instanceof User) {
            throw new \Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException('session', $this->translator->trans('error_unauthorized'));
        }

        return $actor;
    }

    /** @return array<array-key, mixed> */
    private function parseJsonPayload(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\JsonException $exception) {
            throw new \Symfony\Component\HttpKernel\Exception\BadRequestHttpException($this->translator->trans('error_invalid_json'), $exception);
        }
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return array{domain: Domain, local_part: string, password: string, quota: int, enabled: bool}|JsonResponse
     */
    private function validatePayload(array $payload, bool $requirePassword): array|JsonResponse
    {
        $domainId = $payload['domain_id'] ?? null;
        $localPart = strtolower(trim(ScalarValue::text($payload['local_part'] ?? '')));
        $password = trim(ScalarValue::text($payload['password'] ?? ''));
        $quotaValue = $payload['quota'] ?? null;
        $enabled = isset($payload['enabled']) ? filter_var($payload['enabled'], FILTER_VALIDATE_BOOLEAN) : true;

        if (!is_numeric($domainId)) {
            return new JsonResponse(['error' => $this->translator->trans('error_domain_required')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $domain = $this->domainRepository->find((int) $domainId);
        if ($domain === null) {
            return new JsonResponse(['error' => $this->translator->trans('error_domain_not_found')], JsonResponse::HTTP_NOT_FOUND);
        }

        if ($localPart === '' || !preg_match('/^[a-z0-9._+\-]+$/i', $localPart) || str_contains($localPart, '@')) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_invalid_name')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($requirePassword && $password === '') {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_password_required')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($password !== '' && mb_strlen($password) < 8) {
            return new JsonResponse(['error' => $this->translator->trans('error_password_too_short')], JsonResponse::HTTP_BAD_REQUEST);
        }

        if ($quotaValue === null || $quotaValue === '' || !is_numeric($quotaValue)) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_quota_must_be_numeric')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $quota = (int) $quotaValue;
        if ($quota < 0) {
            return new JsonResponse(['error' => $this->translator->trans('error_quota_must_be_positive')], JsonResponse::HTTP_BAD_REQUEST);
        }

        $address = sprintf('%s@%s', $localPart, $domain->getName());
        $existing = $this->mailboxRepository->findOneByAddress($address);
        if ($existing !== null) {
            return new JsonResponse(['error' => $this->translator->trans('mailbox_address_exists')], JsonResponse::HTTP_CONFLICT);
        }

        return [
            'domain' => $domain,
            'local_part' => $localPart,
            'password' => $password,
            'quota' => $quota,
            'enabled' => $enabled,
        ];
    }

    private function canAccessDomain(User $actor, \App\Module\Core\Domain\Entity\Domain $domain): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        return $domain->getCustomer()->getId() === $actor->getId();
    }

    private function canAccessMailbox(User $actor, Mailbox $mailbox): bool
    {
        if ($actor->isAdmin()) {
            return true;
        }

        return $mailbox->getCustomer()->getId() === $actor->getId();
    }

    private function queueMailboxJob(string $type, Mailbox $mailbox, array $extraPayload): Job
    {
        $domain = $mailbox->getDomain();
        $agentId = $this->resolveMailAgentId($domain);
        if ($agentId === null) {
            throw new \DomainException($this->translator->trans('error_no_mail_agent'));
        }
        $payload = array_merge([
            'mailbox_id' => (string) ($mailbox->getId() ?? ''),
            'domain_id' => (string) $domain->getId(),
            'domain' => $domain->getName(),
            'local_part' => $mailbox->getLocalPart(),
            'address' => $mailbox->getAddress(),
            'customer_id' => (string) $mailbox->getCustomer()->getId(),
            'agent_id' => $agentId,
            'mail_enabled' => 'true',
            'mail_backend' => 'local',
        ], $extraPayload);

        $job = new Job($type, $payload);
        $this->entityManager->persist($job);

        return $job;
    }

    private function resolveMailAgentId(\App\Module\Core\Domain\Entity\Domain $domain): ?string
    {
        $mailDomain = $this->mailDomainRepository->findOneByDomain($domain);
        $assignedAgent = $mailDomain?->getNode()->getAgent();
        if ($assignedAgent !== null) {
            return $assignedAgent->getId();
        }

        $webspace = $domain->getWebspace();

        return $webspace !== null ? $webspace->getNode()->getId() : null;
    }

    /**
     * @return array{id: int|null, address: string, domain: array{id: int|null, name: string}, quota: int,
     * enabled: bool, updated_at: string}
     */
    private function normalizeMailbox(Mailbox $mailbox): array
    {
        return [
            'id' => $mailbox->getId(),
            'address' => $mailbox->getAddress(),
            'domain' => [
                'id' => $mailbox->getDomain()->getId(),
                'name' => $mailbox->getDomain()->getName(),
            ],
            'quota' => $mailbox->getQuota(),
            'enabled' => $mailbox->isEnabled(),
            'updated_at' => $mailbox->getUpdatedAt()->format(DATE_RFC3339),
        ];
    }
}
