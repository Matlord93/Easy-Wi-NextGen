<?php

declare(strict_types=1);

namespace App\Repository;

use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ApiToken>
 */
final class ApiTokenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ApiToken::class);
    }

    public function rotateActive(ApiToken $token, string $nextPrefix, string $nextHash, \DateTimeImmutable $now): bool
    {
        $id = $token->getId();
        $owner = $token->getCustomer();
        $ownerId = $owner->getId();
        $previousHash = $token->getTokenHash();
        if ($id === null || $ownerId === null || $nextHash === $previousHash) {
            return false;
        }

        $updated = EntityQueryResult::affected($this->createQueryBuilder('token')
            ->update()
            ->set('token.tokenPrefix', ':nextPrefix')
            ->set('token.tokenHash', ':nextHash')
            ->set('token.encryptedToken', 'NULL')
            ->set('token.rotatedAt', ':now')
            ->set('token.updatedAt', ':now')
            ->set('token.lastUsedAt', 'NULL')
            ->where('token.id = :id')
            ->andWhere('token.customer = :ownerId')
            ->andWhere('token.tokenHash = :previousHash')
            ->andWhere('token.revokedAt IS NULL')
            ->andWhere('(token.expiresAt IS NULL OR token.expiresAt > :now)')
            ->andWhere('token.credentialsVersion = :credentialsVersion')
            ->andWhere('EXISTS (SELECT owner.id FROM '.User::class.' owner WHERE owner.id = :ownerId AND owner.credentialsVersion = :credentialsVersion)')
            ->setParameter('id', $id)
            ->setParameter('ownerId', $ownerId)
            ->setParameter('previousHash', $previousHash)
            ->setParameter('nextPrefix', $nextPrefix)
            ->setParameter('nextHash', $nextHash)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('credentialsVersion', $owner->getCredentialsVersion())
            ->getQuery());
        if ($updated !== 1) {
            return false;
        }

        $this->getEntityManager()->refresh($token);

        return true;
    }

    public function recordSuccessfulUse(ApiToken $token, string $authenticatedHash, \DateTimeImmutable $now): void
    {
        $id = $token->getId();
        $cutoff = $now->modify('-5 minutes');
        $lastUsedAt = $token->getLastUsedAt();
        if ($id === null || ($lastUsedAt !== null && $lastUsedAt > $cutoff)) {
            return;
        }

        EntityQueryResult::affected($this->createQueryBuilder('token')
            ->update()
            ->set('token.lastUsedAt', ':now')
            ->where('token.id = :id')
            ->andWhere('token.tokenHash = :authenticatedHash')
            ->andWhere('token.revokedAt IS NULL')
            ->andWhere('(token.expiresAt IS NULL OR token.expiresAt > :now)')
            ->andWhere('(token.lastUsedAt IS NULL OR token.lastUsedAt <= :cutoff)')
            ->setParameter('id', $id)
            ->setParameter('authenticatedHash', $authenticatedHash)
            ->setParameter('now', $now, Types::DATETIME_IMMUTABLE)
            ->setParameter('cutoff', $cutoff, Types::DATETIME_IMMUTABLE)
            ->getQuery());
    }

    public function deleteByCustomer(User $customer): void
    {
        EntityQueryResult::affected($this->createQueryBuilder('token')
            ->delete()
            ->andWhere('token.customer = :customer')
            ->setParameter('customer', QueryParameter::entityId($customer->getId(), \App\Module\Core\Domain\Entity\User::class))
            ->getQuery());
    }
}
