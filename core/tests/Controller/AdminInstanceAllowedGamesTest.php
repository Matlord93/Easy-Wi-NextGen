<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Application\Contracts\RentalCapacity;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\Template;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\InstanceStatus;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\Gameserver\Application\GameserverSwitchPortReservation;
use App\Module\Gameserver\UI\Controller\Admin\AdminInstanceController;
use App\Module\Ports\Application\PortLeaseManagerInterface;
use App\Module\Ports\Domain\Entity\PortBlock;
use App\Module\Ports\Domain\Entity\PortPool;
use App\Module\Ports\Infrastructure\Repository\PortBlockRepositoryInterface;
use App\Module\Ports\Infrastructure\Repository\PortPoolRepositoryInterface;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\JobRepositoryInterface;
use App\Repository\TemplateRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class AdminInstanceAllowedGamesTest extends TestCase
{
    /** @param list<array{name: string, protocol: string}> $ports */
    private function template(int $id, string $os = 'linux', array $ports = []): Template
    {
        $template = new Template('game-'.$id, 'Game '.$id, null, null, null, $ports, '', [], [], [], [], '', '', [], [], supportedOs: [$os]);
        (new \ReflectionProperty(Template::class, 'id'))->setValue($template, $id);

        return $template;
    }

    /** @return array{AdminInstanceController, Instance, Request, PortBlock} */
    private function setupController(bool $validToken = true, bool $save = true, ?int $runtimeBudget = null, ?bool $growPorts = null): array
    {
        $current = $this->template(1, ports: $growPorts === null ? [] : [['name' => 'game', 'protocol' => 'udp']]);
        $other = $this->template(2, ports: $growPorts === null ? [] : [
            ['name' => 'game', 'protocol' => 'tcp'],
            ['name' => 'query', 'protocol' => 'udp'],
            ['name' => 'rcon', 'protocol' => 'tcp'],
        ]);
        $incompatible = $this->template(3, 'windows');
        $node = new Agent('node', ['key_id' => 'key', 'nonce' => 'nonce', 'ciphertext' => 'cipher']);
        $instance = new Instance(new User('customer@example.test', UserType::Customer), $current, $node, 100, 1024, 4096, null, InstanceStatus::Stopped);
        $instance->setAllowedGameTemplateIds($growPorts === null ? [1, 2] : [1, 4]);
        $pool = new PortPool($node, 'Pool', 'game', 27015, 27100);
        $block = new PortBlock($pool, $instance->getCustomer(), 27015, 27015);
        $block->assignInstance($instance);
        $instance->setPortBlockId($block->getId());
        $instance->setAssignedPort(27015);
        $repository = $this->createStub(InstanceRepositoryInterface::class);
        $repository->method('find')->willReturn($instance);
        $entityRepository = $this->createStub(EntityRepository::class);
        $entityRepository->method('findBy')->willReturnCallback(static function (array $criteria) use ($current, $other, $incompatible): array {
            if ($criteria === []) return [$current, $other, $incompatible];
            return array_values(array_filter([$current, $other, $incompatible], static fn (Template $template): bool => in_array($template->getId(), $criteria['id'], true)));
        });
        $templates = new TemplateRepository($this->createStub(ManagerRegistry::class));
        (new \ReflectionProperty(ServiceEntityRepository::class, 'repository'))->setValue($templates, $entityRepository);
        $manager = $this->createMock(EntityManagerInterface::class);
        $connection = $this->createStub(Connection::class);
        $connection->method('transactional')->willReturnCallback(static function (callable $operation): void { $operation(); });
        $manager->method('getConnection')->willReturn($connection);
        $orders = $this->createStub(EntityRepository::class);
        $contracts = $this->createStub(EntityRepository::class);
        if ($runtimeBudget !== null) {
            $orders->method('findOneBy')->willReturn($this->createStub(\App\Module\Core\Domain\Entity\ShopOrder::class));
            $contract = $this->createStub(\App\Module\Core\Domain\Entity\ShopContract::class);
            $contract->method('getConfiguration')->willReturn(['runtime_ram_mib' => $runtimeBudget]);
            $contracts->method('findOneBy')->willReturn($contract);
        }
        $manager->method('getRepository')->willReturnCallback(static fn (string $class): EntityRepository => $class === \App\Module\Core\Domain\Entity\ShopOrder::class ? $orders : $contracts);
        $manager->expects($save ? self::once() : self::never())->method('persist')->with($instance);
        $manager->expects(self::exactly($save ? ($growPorts === true ? 2 : 1) : 0))->method('flush');
        $portBlocks = $this->createStub(PortBlockRepositoryInterface::class);
        $portBlocks->method('findByInstance')->willReturn($block);
        $portPools = $this->createStub(PortPoolRepositoryInterface::class);
        $portPools->method('findBy')->willReturn([$pool]);
        $leases = $this->createMock(PortLeaseManagerInterface::class);
        $leases->expects($growPorts === null ? self::never() : self::once())->method('extendBlock')->with($block, 3)
            ->willReturnCallback(static function (PortBlock $reserved) use ($growPorts): void {
                if ($growPorts === false) {
                    throw new \RuntimeException('Port already assigned.');
                }
                $reserved->extendTo(27017);
            });
        $capacity = (new \ReflectionClass(RentalCapacity::class))->newInstanceWithoutConstructor();
        $switchPorts = new GameserverSwitchPortReservation($manager, $portBlocks, $portPools, $leases, $capacity);
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->expects($save ? self::once() : self::never())->method('log');
        $csrf = $this->createStub(CsrfTokenManagerInterface::class);
        $csrf->method('isTokenValid')->willReturnCallback(static fn (\Symfony\Component\Security\Csrf\CsrfToken $token): bool => $validToken && $token->getId() === 'admin_instance_edit_42' && $token->getValue() === 'valid-token');
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);
        $reflection = new \ReflectionClass(AdminInstanceController::class);
        $controller = $reflection->newInstanceWithoutConstructor();
        foreach (['instanceRepository' => $repository, 'templateRepository' => $templates, 'entityManager' => $manager, 'auditLogger' => $audit, 'editorCsrf' => $csrf, 'translator' => $translator, 'switchPorts' => $switchPorts, 'locks' => new LockFactory(new InMemoryStore()), 'jobRepository' => $this->createStub(JobRepositoryInterface::class), 'twig' => new Environment(new ArrayLoader(['admin/instances/edit.html.twig' => '{{ errors|join(",") }}']))] as $property => $value) {
            $reflection->getProperty($property)->setValue($controller, $value);
        }
        $request = Request::create('/admin/instances/42/allowed-games', 'POST', ['_token' => 'valid-token']);
        $request->attributes->set('current_user', new User('admin@example.test', UserType::Admin));

        return [$controller, $instance, $request, $block];
    }

    public function testCompatibleSelectionIncludesCurrentGameAndDeduplicates(): void
    {
        [$controller, $instance, $request] = $this->setupController();
        $request->request->set('allowed_game_template_ids', ['2', '2']);
        $response = $controller->updateAllowedGames($request, 42);
        self::assertSame(302, $response->getStatusCode());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
        self::assertSame('/admin/instances/42/edit?saved=1', $response->headers->get('Location'));
    }

    public function testEmptySelectionDisablesSwitchWithoutChangingFilesOrTemplate(): void
    {
        [$controller, $instance, $request] = $this->setupController();
        $instance->setInstallPath('/srv/instance/game');
        $template = $instance->getTemplate();
        self::assertSame(302, $controller->updateAllowedGames($request, 42)->getStatusCode());
        self::assertSame([], $instance->getAllowedGameTemplateIds());
        self::assertSame('/srv/instance/game', $instance->getInstallPath());
        self::assertSame($template, $instance->getTemplate());
    }

    public function testReleaseReservesTheLargerLayoutBeforeSavingWithoutMovingTheGamePort(): void
    {
        [$controller, $instance, $request, $block] = $this->setupController(growPorts: true);
        $request->request->set('allowed_game_template_ids', ['2']);
        self::assertSame(302, $controller->updateAllowedGames($request, 42)->getStatusCode());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
        self::assertSame(27015, $instance->getAssignedPort());
        self::assertSame([27015, 27016, 27017], $block->getPorts());
    }

    public function testBlockedReservationLeavesThePreviousReleaseAndPortBlockIntact(): void
    {
        [$controller, $instance, $request, $block] = $this->setupController(save: false, growPorts: false);
        $request->request->set('allowed_game_template_ids', ['2']);
        $response = $controller->updateAllowedGames($request, 42);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('customer_game_switch_ports_unavailable', (string) $response->getContent());
        self::assertSame([1, 4], $instance->getAllowedGameTemplateIds());
        self::assertSame([27015], $block->getPorts());
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidSelections(): iterable
    {
        yield 'scalar instead of list' => ['2'];
        yield 'nested list' => [[['2']]];
        yield 'boolean' => [[true]];
        yield 'nonexistent' => [['99']];
        yield 'incompatible' => [['3']];
        yield 'non-integer' => [['2.5']];
    }

    #[DataProvider('invalidSelections')]
    public function testInvalidSelectionsCannotChangeTheExistingAllowlist(mixed $input): void
    {
        [$controller, $instance, $request] = $this->setupController(save: false);
        $request->request->set('allowed_game_template_ids', $input);
        self::assertSame(422, $controller->updateAllowedGames($request, 42)->getStatusCode());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
    }

    public function testRentalCannotAddGameExceedingReservedRuntimeRam(): void
    {
        [$controller, $instance, $request] = $this->setupController(save: false, runtimeBudget: 512);
        $request->request->set('allowed_game_template_ids', ['2']);
        $response = $controller->updateAllowedGames($request, 42);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('allowed_games_runtime_budget', (string) $response->getContent());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
    }

    public function testRentalMayAddCompatibleGameWithinReservedRuntimeRam(): void
    {
        [$controller, $instance, $request] = $this->setupController(runtimeBudget: 2048);
        $request->request->set('allowed_game_template_ids', ['2']);
        self::assertSame(302, $controller->updateAllowedGames($request, 42)->getStatusCode());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
    }

    public function testWindowsAgentCannotEnableSwitching(): void
    {
        [$controller, $instance, $request] = $this->setupController(save: false);
        $instance->getNode()->setMetadata(['platform_family' => 'windows']);
        $request->request->set('allowed_game_template_ids', ['2']);
        self::assertSame(422, $controller->updateAllowedGames($request, 42)->getStatusCode());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
    }

    public function testCsrfFailureCannotChangeAllowlist(): void
    {
        [$controller, $instance, $request] = $this->setupController(validToken: false, save: false);
        self::assertSame(403, $controller->updateAllowedGames($request, 42)->getStatusCode());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
    }

    public function testCustomerCannotChangeAllowlist(): void
    {
        [$controller, $instance, $request] = $this->setupController(save: false);
        $request->attributes->set('current_user', new User('customer@example.test', UserType::Customer));
        self::assertSame(403, $controller->updateAllowedGames($request, 42)->getStatusCode());
        self::assertSame([1, 2], $instance->getAllowedGameTemplateIds());
    }
}
