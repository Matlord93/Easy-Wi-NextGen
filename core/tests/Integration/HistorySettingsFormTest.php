<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Module\Core\Application\AppSettingsServiceInterface;
use App\Module\Core\Application\AuditLoggerInterface;
use App\Module\Core\Domain\Entity\AuditLog;
use App\Module\Core\Domain\Entity\User;
use App\Module\Core\Domain\Enum\ActivityLogMode;
use App\Module\Core\Domain\Enum\UserType;
use App\Module\PanelAdmin\UI\Controller\Admin\AdminSettingsController;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class HistorySettingsFormTest extends KernelTestCase
{
    public function testSettingsRequireAnAdminCsrfTokenAndPersistModeAndIndependentRetentionPeriods(): void
    {
        $previous = [$_SERVER['DATABASE_URL'] ?? null, $_ENV['DATABASE_URL'] ?? null];
        $_SERVER['DATABASE_URL'] = $_ENV['DATABASE_URL'] = 'sqlite:///:memory:';
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
        $request = Request::create('/admin/settings', 'POST', ['tab' => 'logging', 'job_history_mode' => 'errors', 'metrics_retention_days' => '14', 'metrics_instance_retention_days' => '10', 'database_logging_routine_retention_days' => '3', 'database_logging_error_retention_days' => '7']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack = self::getContainer()->get(RequestStack::class);
        $stack->push($request);
        try {
            $controller = self::getContainer()->get(AdminSettingsController::class);
            self::assertSame(403, $controller->update($request)->getStatusCode());
            $admin = new User('admin-history@example.test', UserType::Admin);
            $admin->setPasswordHash('fixture-only');
            $em->persist($admin);
            $em->flush();
            $request->attributes->set('current_user', $admin);
            self::assertSame(403, $controller->update($request)->getStatusCode());
            $token = self::getContainer()->get(CsrfTokenManagerInterface::class)->getToken('admin_settings_logging');
            $request->request->set('_token', $token->getValue());
            $savedResponse = $controller->update($request);
            self::assertSame(302, $savedResponse->getStatusCode());
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', (string) $savedResponse->headers->get('X-Audit-Hash'));
            $settings = self::getContainer()->get(AppSettingsServiceInterface::class)->getSettings();
            self::assertSame('errors', $settings['job_history_mode']);
            self::assertSame(14, $settings['metrics_retention_days']);
            self::assertSame(10, $settings['metrics_instance_retention_days']);
            self::assertSame(3, $settings['database_logging_routine_retention_days']);
            self::assertSame(7, $settings['database_logging_error_retention_days']);
            $request->request->set('job_history_mode', 'unknown');
            $invalid = $controller->update($request);
            self::assertSame(400, $invalid->getStatusCode());
            self::assertStringContainsString('name="job_history_mode"', $invalid->getContent());
            self::assertStringContainsString('name="_token"', $invalid->getContent());
            self::assertSame('errors', self::getContainer()->get(AppSettingsServiceInterface::class)->getSettings()['job_history_mode']);

            $request->query->set('tab', 'logging');
            $request->request->set('job_history_mode', 'errors');
            self::assertStringNotContainsString('name="activity_log_mode"', $controller->index($request)->getContent());
            $request->request->set('activity_log_mode', 'customers');
            self::assertSame(403, $controller->update($request)->getStatusCode());
            self::assertSame('all', self::getContainer()->get(AppSettingsServiceInterface::class)->getSettings()['activity_log_mode']);

            $superadmin = new User('superadmin-history@example.test', UserType::Superadmin);
            $superadmin->setPasswordHash('fixture-only');
            $em->persist($superadmin);
            $em->flush();
            $request->attributes->set('current_user', $superadmin);
            self::assertStringContainsString('name="activity_log_mode"', $controller->index($request)->getContent());
            $request->request->remove('_token');
            self::assertSame(403, $controller->update($request)->getStatusCode());
            $request->request->set('_token', $token->getValue());
            self::assertSame(302, $controller->update($request)->getStatusCode());
            self::assertSame('customers', self::getContainer()->get(AppSettingsServiceInterface::class)->getSettings()['activity_log_mode']);

            $request->request->set('activity_log_mode', 'unknown');
            self::assertSame(400, $controller->update($request)->getStatusCode());
            self::assertSame('customers', self::getContainer()->get(AppSettingsServiceInterface::class)->getSettings()['activity_log_mode']);
            $request->request->set('activity_log_mode', 'errors');
            $errorModeResponse = $controller->update($request);
            self::assertSame(302, $errorModeResponse->getStatusCode());
            $audit = $em->getRepository(AuditLog::class)->findOneBy(['action' => 'settings.logging.updated'], ['id' => 'DESC']);
            self::assertNotNull($audit);
            self::assertSame('customers', $audit->getPayload()['previous_activity_log_mode']);
            self::assertSame('errors', $audit->getPayload()['activity_log_mode']);
            self::assertSame($audit->getHashCurrent(), $errorModeResponse->headers->get('X-Audit-Hash'));
            $settingsService = self::getContainer()->get(AppSettingsServiceInterface::class);
            self::assertSame('errors', $settingsService->getSettings()['job_history_mode']);
            $settingsService->reset();
            self::assertSame(ActivityLogMode::Errors, $settingsService->getActivityLogMode());
            $auditLogger = self::getContainer()->get(AuditLoggerInterface::class);
            self::assertNull($auditLogger->log(null, 'agent.job_assigned', []));
            self::assertNotNull($auditLogger->log(null, 'agent.job.completed', ['status' => 'failed']));
            $em->flush();
            self::assertSame(0, $em->getRepository(AuditLog::class)->count(['action' => 'agent.job_assigned']));
            self::assertSame(1, $em->getRepository(AuditLog::class)->count(['action' => 'agent.job.completed']));
        } finally {
            $stack->pop();
            self::ensureKernelShutdown();
            foreach (['SERVER', 'ENV'] as $index => $global) {
                if ($previous[$index] === null) { unset($GLOBALS['_'.$global]['DATABASE_URL']); }
                else { $GLOBALS['_'.$global]['DATABASE_URL'] = $previous[$index]; }
            }
        }
    }
}
