<?php

declare(strict_types=1);

namespace App\Tests\Module\Setup\Application;

use App\Module\Setup\Application\InstallerService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InstallerPhpExecutableProbeTest extends TestCase
{
    #[DataProvider('probeResults')]
    public function testOneProbeChecksSapiVersionAndDriver(string $probeOutput, ?string $failure): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The synthetic PHP binary requires a Unix shell.');
        }

        $candidate = tempnam(sys_get_temp_dir(), 'easywi-php-probe-');
        self::assertIsString($candidate);

        try {
            $script = <<<'SH'
#!/bin/sh
[ "$#" -eq 2 ] && [ "$1" = '-r' ] || exit 1
printf 'called\n' >> "$0.calls"
printf 'Synthetic PHP startup warning\n' >&2
SH;
            file_put_contents($candidate, $script . "\nprintf '%s\\n' " . escapeshellarg($probeOutput) . "\n");
            chmod($candidate, 0700);

            $service = (new \ReflectionClass(InstallerService::class))->newInstanceWithoutConstructor();
            (new \ReflectionProperty(InstallerService::class, 'projectDir'))->setValue($service, dirname($candidate));

            $probe = new \ReflectionMethod(InstallerService::class, 'getPhpCandidateFailure');
            self::assertSame($failure, $probe->invoke($service, $candidate));
            self::assertSame("called\n", file_get_contents($candidate . '.calls'));
        } finally {
            unlink($candidate);
            if (is_file($candidate . '.calls')) {
                unlink($candidate . '.calls');
            }
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function probeResults(): iterable
    {
        yield 'PHP 8.4 CLI' => ['cli:80401:1', null];
        yield 'PHP 8.5 CLI' => ['cli:80500:1', null];
        yield 'PHP debugger' => ['phpdbg:80401:1', null];
        yield 'old PHP' => ['cli:80330:1', 'php_version_too_low:80330'];
        yield 'missing MySQL driver' => ['cli:80401:0', 'pdo_mysql_not_detected'];
        yield 'CGI binary' => ['cgi-fcgi:80401:1', 'php_cli_probe_failed'];
    }
}
