<?php

declare(strict_types=1);

namespace App\Tests\Module\Setup\Application;

use App\Module\Setup\Application\InstallerService;
use PHPUnit\Framework\TestCase;

final class InstallerMigrationProgressTest extends TestCase
{
    public function testDrainsBothPipesAndReportsOnlyMigrationVersions(): void
    {
        $service = (new \ReflectionClass(InstallerService::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty($service, 'projectDir'))->setValue($service, sys_get_temp_dir());

        $program = <<<'PHP'
fwrite(STDERR, str_repeat("diagnostic output\n", 20000));
fwrite(STDOUT, '[info] ++ migrating DoctrineMigrations\\Version20260101');
usleep(300000);
fwrite(STDOUT, "000000 (initial schema)\n");
fwrite(STDERR, "[info] ++ migrating DoctrineMigrations\\Version20260102000000\n");
exit(23);
PHP;
        $versions = [];
        $result = (new \ReflectionMethod($service, 'runInstallerCommand'))->invoke(
            $service,
            [PHP_BINARY, '-n', '-r', $program],
            static function (string $stage, ?string $version) use (&$versions): void {
                $versions[$stage][] = $version;
            },
        );

        self::assertSame(23, $result['exitCode']);
        self::assertStringContainsString('diagnostic output', $result['output']);
        self::assertSame(['version' => ['Version20260101000000', 'Version20260102000000']], $versions);
    }
}
