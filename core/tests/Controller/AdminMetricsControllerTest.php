<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\ApiErrorResponseFactory;
use App\Module\Core\Application\MetricsLiveBuffer;
use App\Module\Core\Application\TraceContext;
use App\Module\Core\Domain\Entity\Agent;
use App\Module\Core\Domain\Entity\Instance;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelAdmin\UI\Controller\Admin\AdminMetricsController;
use App\Repository\AgentRepositoryInterface;
use App\Repository\InstanceMetricSampleRepository;
use App\Repository\InstanceRepositoryInterface;
use App\Repository\MetricSampleRepository;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Translation\IdentityTranslator;
use Twig\Environment;

final class AdminMetricsControllerTest extends TestCase
{
    public function testLiveFetchesOnlyTheRequestedAgent(): void
    {
        $agent = $this->agent();
        $agents = $this->createMock(AgentRepositoryInterface::class);
        $agents->expects(self::once())->method('find')->with('node-1')->willReturn($agent);
        $agents->expects(self::never())->method('findBy');
        $registry = $this->createStub(ManagerRegistry::class);
        $controller = $this->controller(
            $agents,
            $this->createStub(InstanceRepositoryInterface::class),
            new MetricSampleRepository($registry),
            new InstanceMetricSampleRepository($registry),
            $this->createStub(Environment::class),
        );

        $response = $controller->live($this->request('/admin/metrics/live?agent=node-1'));
        $payload = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('node-1', $payload['agent_id']);
        self::assertSame('Node One', $payload['agent_name']);
        self::assertNull($payload['current']);
        self::assertSame([], $payload['samples']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function metricTabs(): iterable
    {
        yield 'host' => ['host', 'host'];
        yield 'instances' => ['instances', 'instances'];
        yield 'default' => ['', 'host'];
        yield 'invalid falls back to host' => ['invalid', 'host'];
    }

    #[DataProvider('metricTabs')]
    public function testIndexLoadsOnlyVisibleTabDataAndReusesSelectedInstance(string $requestedTab, string $tab): void
    {
        $agent = $this->agent();
        $agents = $this->createStub(AgentRepositoryInterface::class);
        $agents->method('findBy')->willReturn([$agent]);
        $customer = new User('customer@example.test', UserType::Customer);
        $instance = $this->createStub(Instance::class);
        $instance->method('getId')->willReturn(7);
        $instance->method('getCustomer')->willReturn($customer);
        $instance->method('getNode')->willReturn($agent);
        $instance->method('getCpuLimit')->willReturn(2);
        $instance->method('getRamLimit')->willReturn(1024);
        $instances = $this->createMock(InstanceRepositoryInterface::class);
        $instances->expects(self::once())->method('find')->with(7)->willReturn($instance);
        $instances->expects($tab === 'instances' ? self::once() : self::never())->method('findBy')->willReturn([$instance]);

        $hostSamples = $this->repositoryWithQueries(MetricSampleRepository::class, $tab === 'host' ? [
            $this->query(['sample_count' => '7', 'cpu_avg' => null, 'cpu_max' => null, 'memory_avg' => null, 'memory_max' => null, 'disk_avg' => null, 'disk_max' => null]),
            $this->query(),
            $this->query(),
        ] : []);
        $instanceSamples = $this->repositoryWithQueries(InstanceMetricSampleRepository::class, $tab === 'instances' ? [
            $this->query(),
            $this->query(),
            $this->query(['sample_count' => '5', 'cpu_avg' => null, 'cpu_max' => null, 'mem_avg' => null, 'mem_max' => null]),
            $this->query(),
            $this->query(),
        ] : []);
        $twig = $this->createMock(Environment::class);
        $twig->expects(self::once())->method('render')->with('admin/metrics/index.html.twig', self::callback(static function (array $context) use ($agent, $tab): bool {
            self::assertSame($agent, $context['selectedAgent']);
            self::assertSame($tab, $context['tab']);
            self::assertSame($tab === 'host' ? 7 : 0, $context['totalSamples']);
            self::assertSame($tab === 'instances' ? 5 : 0, $context['instanceMetricTotal']);
            self::assertCount($tab === 'instances' ? 1 : 0, $context['instances']);
            self::assertSame(7, $context['selectedInstance']['id']);
            self::assertNull($context['loadError']);

            return true;
        }))->willReturn('metrics');
        $controller = $this->controller($agents, $instances, $hostSamples, $instanceSamples, $twig);

        self::assertSame('metrics', $controller->index($this->request('/admin/metrics?instance=7&tab='.$requestedTab))->getContent());
    }

    private function controller(AgentRepositoryInterface $agents, InstanceRepositoryInterface $instances, MetricSampleRepository $hostSamples, InstanceMetricSampleRepository $instanceSamples, Environment $twig): AdminMetricsController
    {
        $translator = new IdentityTranslator();

        return new AdminMetricsController(
            $agents,
            $instances,
            $hostSamples,
            $instanceSamples,
            new MetricsLiveBuffer(new ArrayAdapter()),
            $twig,
            new NullLogger(),
            120,
            $translator,
            new ApiErrorResponseFactory(new TraceContext(), $translator),
        );
    }

    private function request(string $url): Request
    {
        $request = Request::create($url);
        $request->attributes->set('current_user', new User('admin@example.test', UserType::Admin));

        return $request;
    }

    private function agent(): Agent
    {
        return new Agent('node-1', ['key_id' => 'test', 'nonce' => 'test', 'ciphertext' => 'test'], 'Node One');
    }

    private function query(?array $aggregate = null): Query
    {
        $query = $this->createStub(Query::class);
        $query->method('getSingleResult')->willReturn($aggregate);
        $query->method('getSingleScalarResult')->willReturn('0');
        $query->method('getArrayResult')->willReturn([]);

        return $query;
    }

    /**
     * @template T of MetricSampleRepository|InstanceMetricSampleRepository
     * @param class-string<T> $class
     * @param list<Query> $queries
     * @return T
     */
    private function repositoryWithQueries(string $class, array $queries): ServiceEntityRepository
    {
        $builders = [];
        foreach ($queries as $query) {
            $builder = $this->createStub(QueryBuilder::class);
            foreach (['select', 'addSelect', 'andWhere', 'setParameter', 'orderBy', 'addOrderBy', 'setFirstResult', 'setMaxResults', 'innerJoin', 'leftJoin'] as $method) {
                $builder->method($method)->willReturnSelf();
            }
            $builder->method('getQuery')->willReturn($query);
            $builders[] = $builder;
        }
        $inner = $this->createMock(EntityRepository::class);
        $expectation = $inner->expects(self::exactly(count($builders)))->method('createQueryBuilder');
        if ($builders !== []) {
            $expectation->willReturnOnConsecutiveCalls(...$builders);
        }
        $repository = new $class($this->createStub(ManagerRegistry::class));
        (new \ReflectionProperty(ServiceEntityRepository::class, 'repository'))->setValue($repository, $inner);

        return $repository;
    }
}
