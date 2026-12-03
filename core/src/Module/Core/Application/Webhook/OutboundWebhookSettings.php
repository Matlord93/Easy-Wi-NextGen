<?php

declare(strict_types=1);

namespace App\Module\Core\Application\Webhook;

use App\Infrastructure\Config\JsonMap;
use App\Module\Core\Application\EncryptionServiceInterface;
use App\Module\Core\Domain\Entity\AppSetting;
use App\Repository\AppSettingRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * @psalm-type Ciphertext = array{key_id: string, nonce: string, ciphertext: string}
 * @psalm-type Settings = array{enabled: bool, events: list<string>, revision: string, destination: ?Ciphertext, secret: ?Ciphertext}
 */
final readonly class OutboundWebhookSettings
{
    private const string KEY = 'outbound_webhook';
    public const array EVENTS = ['job.succeeded', 'job.failed', 'job.cancelled'];

    public function __construct(
        private AppSettingRepository $settings,
        private EntityManagerInterface $em,
        private EncryptionServiceInterface $encryption,
    ) {
    }

    /** @return Settings */
    public function read(bool $refresh = false): array
    {
        $setting = $this->settings->find(self::KEY);
        if ($refresh && null !== $setting) {
            $this->em->refresh($setting);
        }
        $raw = JsonMap::fromValue($setting?->getValue()) ?? [];
        $strings = JsonMap::strings($raw);

        return [
            'enabled' => ($raw['enabled'] ?? false) === true,
            'events' => self::selectEvents($raw['events'] ?? []),
            'revision' => $strings['revision'] ?? '',
            'destination' => self::ciphertext($raw['destination'] ?? null),
            'secret' => self::ciphertext($raw['secret'] ?? null),
        ];
    }

    /** @param list<string> $events */
    public function update(
        bool $enabled,
        array $events,
        #[\SensitiveParameter] string $destination,
        #[\SensitiveParameter] string $secret,
    ): void {
        $events = self::selectEvents($events);
        if ('' !== $destination && !OutboundWebhookUrl::valid($destination)) {
            throw new \InvalidArgumentException('webhook_invalid_url');
        }
        if ('' !== $secret && (strlen($secret) < 32 || strlen($secret) > 256 || 1 === preg_match('/[\x00-\x1f\x7f]/', $secret))) {
            throw new \InvalidArgumentException('webhook_invalid_secret');
        }

        $existing = $this->read();
        if ('' === $destination && '' === $secret && $enabled === $existing['enabled'] && $events === $existing['events']) {
            return;
        }

        $next = [
            'enabled' => $enabled,
            'events' => $events,
            'revision' => bin2hex(random_bytes(16)),
            'destination' => '' !== $destination ? $this->encryption->encrypt($destination) : $existing['destination'],
            'secret' => '' !== $secret ? $this->encryption->encrypt($secret) : $existing['secret'],
        ];
        if ($enabled && ([] === $events || null === $next['destination'] || null === $next['secret'])) {
            throw new \InvalidArgumentException('webhook_setup_required');
        }
        $setting = $this->settings->find(self::KEY);
        if (null === $setting) {
            $this->em->persist(new AppSetting(self::KEY, $next));
        } else {
            $setting->setValue($next);
        }
    }

    /**
     * @param Settings $settings
     *
     * @return array{url: string, secret: string}|null
     */
    public function open(array $settings): ?array
    {
        if (!$settings['enabled'] || null === $settings['destination'] || null === $settings['secret'] || '' === $settings['revision']) {
            return null;
        }

        $url = $this->encryption->decrypt($settings['destination']);
        if (!OutboundWebhookUrl::valid($url)) {
            throw new \RuntimeException('Saved webhook endpoint is invalid.');
        }

        return ['url' => $url, 'secret' => $this->encryption->decrypt($settings['secret'])];
    }

    /** @return list<string> */
    private static function selectEvents(mixed $value): array
    {
        return array_values(array_filter(self::EVENTS, static fn (string $event): bool => is_array($value) && in_array($event, $value, true)));
    }

    /** @return Ciphertext|null */
    private static function ciphertext(mixed $value): ?array
    {
        $fields = JsonMap::strings($value);
        if (!isset($fields['key_id'], $fields['nonce'], $fields['ciphertext'])) {
            return null;
        }

        return ['key_id' => $fields['key_id'], 'nonce' => $fields['nonce'], 'ciphertext' => $fields['ciphertext']];
    }
}
