<?php

declare(strict_types=1);

namespace App\Tests\Frontend;

use PHPUnit\Framework\TestCase;

final class GameserverSharedStorageUiSmokeTest extends TestCase
{
    public function testReinstallAppDoesNotSendStorageControls(): void
    {
        $script = file_get_contents(__DIR__.'/../../public/js/gameserver/reinstall-app.js');
        self::assertIsString($script);

        self::assertStringNotContainsString('shared_storage', $script);
        self::assertStringNotContainsString('gs-reinstall-use-shared-storage', $script);
    }

    public function testReinstallTemplateShowsConfirmationWithoutStorageControls(): void
    {
        $template = file_get_contents(__DIR__.'/../../templates/customer/instances/tabs/reinstall.html.twig');
        self::assertIsString($template);

        self::assertStringContainsString('gs-reinstall-confirm', $template);
        self::assertStringNotContainsString('shared-storage', $template);
    }

    public function testAdminCreateFormGatesSharedStorageOnReportedDirectories(): void
    {
        $template = file_get_contents(__DIR__.'/../../templates/admin/instances/_form.html.twig');
        self::assertIsString($template);

        self::assertStringContainsString('name="gameserver_storage_mode" type="checkbox" value="shared"', $template);
        self::assertStringContainsString('data-shared-storage-directories', $template);
        self::assertStringContainsString('data-shared-storage-row hidden', $template);
        self::assertStringContainsString('sharedStorageCheckbox.disabled = !supported', $template);
        self::assertStringNotContainsString('name="use_shared_storage"', $template);
    }

    public function testInstanceEntityTracksSharedStorageFlag(): void
    {
        $instance = $this->buildMinimalInstance();

        self::assertFalse($instance->isSharedStorageEnabled());

        $instance->setSharedStorageEnabled(true);
        self::assertTrue($instance->isSharedStorageEnabled());

        $instance->setSharedStorageEnabled(false);
        self::assertFalse($instance->isSharedStorageEnabled());
    }

    private function buildMinimalInstance(): \App\Module\Core\Domain\Entity\Instance
    {
        $template = new \App\Module\Core\Domain\Entity\Template(
            'game', 'Game', null, null, null, [], 'start', [], [], [], [], 'install', 'update',
            [], [], [], [], ['linux'], [], [],
        );
        $customer = new \App\Module\Core\Domain\Entity\User('test@example.com', \App\Module\Core\Domain\Enum\UserType::Customer);
        $agent = new \App\Module\Core\Domain\Entity\Agent('node-1', ['key_id' => 'k', 'nonce' => 'n', 'ciphertext' => 'c']);

        return new \App\Module\Core\Domain\Entity\Instance(
            $customer, $template, $agent, 100, 1024, 10240, null,
            \App\Module\Core\Domain\Enum\InstanceStatus::PendingSetup,
        );
    }
}
