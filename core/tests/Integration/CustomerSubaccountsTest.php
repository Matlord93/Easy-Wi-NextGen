<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Module\Core\Domain\Entity\InvoicePreferences;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Entity\UserSession;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelCustomer\Application\CustomerSubaccounts;
use App\Repository\UserRepository;
use App\Repository\UserSessionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class CustomerSubaccountsTest extends KernelTestCase
{
    private EntityManagerInterface $entities;
    private CustomerSubaccounts $subaccounts;
    /** @var array{?string, ?string} */
    private array $previousDatabase;

    protected function setUp(): void
    {
        $this->previousDatabase = [$_SERVER['DATABASE_URL'] ?? null, $_ENV['DATABASE_URL'] ?? null];
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';
        self::bootKernel();
        $this->entities = self::getContainer()->get(EntityManagerInterface::class);
        $this->subaccounts = self::getContainer()->get(CustomerSubaccounts::class);
        (new SchemaTool($this->entities))->createSchema($this->entities->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        foreach (['SERVER', 'ENV'] as $index => $global) {
            if ($this->previousDatabase[$index] === null) {
                unset($GLOBALS['_'.$global]['DATABASE_URL']);
            } else {
                $GLOBALS['_'.$global]['DATABASE_URL'] = $this->previousDatabase[$index];
            }
        }
        parent::tearDown();
    }

    public function testPersistsSeparateIdentityAndRemovesSessionsOnDisableAndReset(): void
    {
        $owner = $this->makeCustomer('owner@example.test');
        $subaccount = $this->subaccounts->create($owner, ' Person@Example.Test ', 'Team member', 'example-first-password', ['tickets.create', 'gameservers.view', 'tickets.create']);
        $subaccountId = $subaccount->getId();
        self::assertNotNull($subaccountId);
        $this->entities->clear();
        $users = self::getContainer()->get(UserRepository::class);
        $owner = $users->findOneByEmail('owner@example.test');
        self::assertNotNull($owner);
        $subaccount = $users->findOneByEmail('person@example.test');
        self::assertNotNull($subaccount);
        self::assertSame($owner, $subaccount->getEffectiveCustomer());
        self::assertSame(UserType::CustomerSubaccount, $subaccount->getType());
        self::assertSame(['gameservers.view', 'tickets.create'], $subaccount->getCustomerSubaccountPermissions());
        self::assertSame([$owner], $users->findCustomers());
        self::assertSame([$subaccount], $this->subaccounts->list($owner));
        self::assertNull($this->entities->getRepository(InvoicePreferences::class)->findOneBy(['customer' => $subaccount]));
        $passwordHasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        self::assertTrue($passwordHasher->isPasswordValid($subaccount, 'example-first-password'));

        $sessions = self::getContainer()->get(UserSessionRepository::class);
        $firstToken = hash('sha256', 'first-fixture-session');
        $this->entities->persist(new UserSession($subaccount, $firstToken));
        $this->entities->flush();
        $this->subaccounts->update($owner, $subaccountId, ['gameservers.view'], false);
        self::assertFalse($subaccount->isCustomerAccessEnabled());
        self::assertNull($sessions->findActiveByTokenHash($firstToken));

        $this->subaccounts->update($owner, $subaccountId, ['gameservers.view'], true);
        $secondToken = hash('sha256', 'second-fixture-session');
        $this->entities->persist(new UserSession($subaccount, $secondToken));
        $this->entities->flush();
        $this->subaccounts->resetPassword($owner, $subaccountId, 'example-second-password');
        self::assertTrue($subaccount->isCustomerAccessEnabled());
        self::assertFalse($passwordHasher->isPasswordValid($subaccount, 'example-first-password'));
        self::assertTrue($passwordHasher->isPasswordValid($subaccount, 'example-second-password'));
        self::assertNull($sessions->findActiveByTokenHash($secondToken));

        $owner->setCustomerAccessEnabled(false);
        self::assertFalse($subaccount->isCustomerAccessEnabled());
        self::assertTrue($subaccount->isCustomerSubaccountEnabled());
    }

    public function testAnotherCustomerCannotEditTheSubaccount(): void
    {
        $owner = $this->makeCustomer('owner@example.test');
        $other = $this->makeCustomer('other@example.test');
        $subaccount = $this->subaccounts->create($owner, 'child@example.test', null, 'example-fixture-password', []);
        $id = $subaccount->getId();
        self::assertNotNull($id);
        self::assertSame([], $this->subaccounts->list($other));

        $this->expectException(NotFoundHttpException::class);
        $this->subaccounts->update($other, $id, ['gameservers.view'], true);
    }

    public function testRejectsAnEmailAlreadyOwnedByAnExistingCustomer(): void
    {
        $owner = $this->makeCustomer('owner@example.test');
        $this->makeCustomer('other@example.test');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('subaccounts_error_email_exists');
        $this->subaccounts->create($owner, 'OTHER@example.test', null, 'example-fixture-password', []);
    }

    private function makeCustomer(string $email): User
    {
        $customer = new User($email, UserType::Customer);
        $customer->setPasswordHash('fixture-only');
        $customer->setCustomerAccessEnabled(true);
        $this->entities->persist($customer);
        $this->entities->flush();

        return $customer;
    }
}
