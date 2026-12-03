<?php

declare(strict_types=1);

namespace App\Tests\Entity;

use App\Module\Core\Domain\Entity\ApiToken;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use PHPUnit\Framework\TestCase;

final class ApiTokenRoleLifecycleTest extends TestCase
{
    public function testRoleChangesPermanentlyInvalidateTokensIssuedBeforeTheChange(): void
    {
        $user = new User('admin@example.test', UserType::Admin);
        $token = new ApiToken($user, 'Metrics', ['metrics.read'], 'ewi_fixture', hash('sha256', 'fixture'));
        $initialVersion = $user->getCredentialsVersion();
        self::assertTrue($token->hasCurrentCredentials());

        $user->setType(UserType::Admin);
        self::assertSame($initialVersion, $user->getCredentialsVersion());
        self::assertTrue($token->hasCurrentCredentials());

        $user->setType(UserType::Customer);
        self::assertSame($initialVersion + 1, $user->getCredentialsVersion());
        self::assertFalse($token->hasCurrentCredentials());

        $user->setType(UserType::Admin);
        self::assertSame($initialVersion + 2, $user->getCredentialsVersion());
        self::assertFalse($token->hasCurrentCredentials());

        $replacement = new ApiToken($user, 'Metrics', ['metrics.read'], 'ewi_replacement', hash('sha256', 'replacement fixture'));
        self::assertTrue($replacement->hasCurrentCredentials());
    }
}
