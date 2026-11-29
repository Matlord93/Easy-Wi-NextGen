<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Module\Core\Application\SecretsCryptoInterface;
use App\Module\Gameserver\Application\OpnsenseSettings;
use Doctrine\ORM\EntityManagerInterface;

final class AdminOpnsenseHttpTest extends AbstractWebTestCase
{
    private const ACTIVATION = '/admin/modules/internal/opnsense';
    private const SETTINGS = '/admin/gameservers/opnsense';

    public function testHiddenActivationGatesSettingsAndRequiresAdminAndCsrf(): void
    {
        $this->seedSite();
        $client = self::createClient();
        $connection = self::getContainer()->get(EntityManagerInterface::class)->getConnection();
        $connection->executeStatement("DELETE FROM app_settings WHERE setting_key IN ('gameserver_opnsense_config', 'gameserver_opnsense_state', 'gameserver_opnsense_diagnostics')");

        try {
            $client->request('GET', self::ACTIVATION);
            self::assertResponseStatusCodeSame(401);

            $this->loginAsRole($client, 'customer');
            $client->request('POST', self::ACTIVATION, ['enabled' => '1']);
            self::assertContains($client->getResponse()->getStatusCode(), [401, 403]);
            $client->getCookieJar()->clear();

            $this->loginAsRole($client, 'admin');
            $modules = $client->request('GET', '/admin/modules');
            self::assertResponseIsSuccessful();
            self::assertCount(0, $modules->filterXPath('//a[@href="'.self::ACTIVATION.'" or @href="'.self::SETTINGS.'"]'));
            $client->request('GET', self::SETTINGS);
            self::assertResponseStatusCodeSame(404);

            $client->request('POST', self::ACTIVATION, ['enabled' => '1', '_token' => 'invalid']);
            self::assertResponseStatusCodeSame(400);
            $activation = $client->request('GET', self::ACTIVATION);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $activation->filterXPath('//a[@href="'.self::SETTINGS.'"]'));
            $activationToken = $activation->filterXPath('//form[input[@name="enabled"]]/input[@name="_token"]')->attr('value');
            $client->request('POST', self::ACTIVATION, ['enabled' => '1', '_token' => $activationToken]);
            self::assertResponseRedirects(self::ACTIVATION, 303);

            $settings = $client->request('GET', self::SETTINGS);
            self::assertResponseIsSuccessful();
            self::assertGreaterThan(0, $settings->filterXPath('//a[@href="'.self::SETTINGS.'"]')->count());
            self::assertCount(0, $settings->filterXPath('//a[@href="'.self::ACTIVATION.'"]'));
            $settingsToken = $settings->filterXPath('//form[.//input[@name="secret"]]/input[@name="_token"]')->attr('value');
            $client->request('POST', self::SETTINGS, ['_token' => $activationToken]);
            self::assertResponseStatusCodeSame(400);

            $payload = [
                '_token' => $settingsToken,
                'url' => 'http://8.8.8.8:8443/ui/firewall/d_nat',
                'key' => 'synthetic-api-key',
                'secret' => 'synthetic-api-secret',
                'public_ip' => '203.0.113.10',
                'destination' => '',
                'interface' => 'WAN',
                'start' => '25000',
                'end' => '25100',
                'roles' => 'game, game_tcp',
            ];
            $invalid = $client->request('POST', self::SETTINGS, $payload);
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('HTTP ist nur mit einer privaten oder VPN-IP zulässig', $invalid->filterXPath('//*[@role="alert"]')->text());
            self::assertSame($payload['url'], $invalid->filterXPath('//input[@name="url"]')->attr('value'));
            self::assertSame($payload['public_ip'], $invalid->filterXPath('//input[@name="public_ip"]')->attr('value'));
            self::assertNull($invalid->filterXPath('//input[@name="secret"]')->attr('value'));
            self::assertStringNotContainsString($payload['secret'], (string) $client->getResponse()->getContent());

            $payload['url'] = 'https://100.64.0.1:8443/ui/firewall/d_nat';
            $saveResult = $client->request('POST', self::SETTINGS, $payload);
            self::assertSame(303, $client->getResponse()->getStatusCode(), $saveResult->filterXPath('//*[@role="alert"]')->first()->text(''));
            self::assertResponseRedirects(self::SETTINGS.'?notice=saved', 303);
            $savedPage = $client->followRedirect();
            self::assertSame('https://100.64.0.1:8443', $savedPage->filterXPath('//input[@name="url"]')->attr('value'));
            self::assertSame('wan', $savedPage->filterXPath('//input[@name="interface"]')->attr('value'));
            self::assertSame($payload['public_ip'], $savedPage->filterXPath('//input[@name="public_ip"]')->attr('value'));
            self::assertNull($savedPage->filterXPath('//input[@name="secret"]')->attr('value'));
            $stored = self::getContainer()->get(OpnsenseSettings::class)->read();
            self::assertSame($payload['secret'], self::getContainer()->get(SecretsCryptoInterface::class)->decrypt($stored['secret']));

            $settingsStore = self::getContainer()->get(OpnsenseSettings::class);
            $settingsStore->save(['dirty' => true], 'state');
            $client->request('POST', self::SETTINGS, array_replace($payload, [
                'url' => 'http://100.64.0.1:8444',
                'secret' => '',
            ]));
            self::assertResponseStatusCodeSame(422);
            self::assertSame('https://100.64.0.1:8443', self::getContainer()->get(OpnsenseSettings::class)->read()['url']);

            $client->request('POST', self::SETTINGS, array_replace($payload, [
                'url' => 'http://100.64.0.1:8443/ui/firewall/d_nat',
                'secret' => '',
                'end' => '25200',
            ]));
            self::assertResponseRedirects(self::SETTINGS.'?notice=saved', 303);
            $updated = self::getContainer()->get(OpnsenseSettings::class)->read();
            self::assertSame(25200, $updated['end']);
            self::assertSame('http://100.64.0.1:8443', $updated['url']);
            self::assertSame($stored['owner'], $updated['owner']);
            self::assertTrue(self::getContainer()->get(OpnsenseSettings::class)->read('state')['dirty']);
            self::assertSame($stored['secret'], $updated['secret']);

            $client->request('POST', self::ACTIVATION, ['enabled' => '0', '_token' => $activationToken]);
            self::assertResponseRedirects(self::ACTIVATION, 303);
            $client->request('POST', self::SETTINGS, ['_token' => $settingsToken]);
            self::assertResponseStatusCodeSame(404);
        } finally {
            $connection->executeStatement("DELETE FROM app_settings WHERE setting_key IN ('gameserver_opnsense_config', 'gameserver_opnsense_state', 'gameserver_opnsense_diagnostics')");
        }
    }
}
