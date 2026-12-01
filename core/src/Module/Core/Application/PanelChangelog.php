<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

use App\Module\Core\Update\ReleaseVersion;

/** @psalm-type ChangelogSection = array{version: ?string, content: string, published_at: \DateTimeImmutable} */
final readonly class PanelChangelog
{
    public function __construct(private string $projectDir)
    {
    }

    /** @return list<ChangelogSection> */
    public function entries(): array
    {
        foreach ([$this->projectDir.'/CHANGELOG.md', dirname($this->projectDir).'/CHANGELOG.md'] as $path) {
            if (!is_file($path)) {
                continue;
            }
            $document = @file_get_contents($path, false, null, 0, 1_000_001);
            if ($document === false || strlen($document) > 1_000_000) {
                continue;
            }
            $sections = self::parse($document);
            if ($sections !== []) {
                return $sections;
            }
        }

        return [];
    }

    /**
     * @param list<ChangelogSection> $entries
     * @return ChangelogSection|null
     */
    public static function forVersion(array $entries, ?string $version): ?array
    {
        $normalized = ReleaseVersion::normalize($version);
        if ($normalized === null) {
            return null;
        }
        foreach ($entries as $entry) {
            if (ReleaseVersion::normalize($entry['version']) === $normalized) {
                return $entry;
            }
        }

        return null;
    }

    /** @return list<ChangelogSection> */
    private static function parse(string $document): array
    {
        $sections = preg_split('/^## /m', str_replace("\r\n", "\n", $document)) ?: [];
        $entries = [];
        foreach (array_slice($sections, 1) as $section) {
            [$header, $body] = explode("\n", $section, 2) + ['', ''];
            if (preg_match('/^(\d{4}-\d{2}-\d{2}) · (Unveröffentlicht|(?:agent-)?v\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?)$/uD', rtrim($header), $match) !== 1) {
                continue;
            }
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $match[1], new \DateTimeZone('UTC'));
            $content = ChangelogNotes::content($body);
            if ($date === false || $date->format('Y-m-d') !== $match[1] || $content === '') {
                continue;
            }
            $entries[] = [
                'version' => $match[2] === 'Unveröffentlicht' ? null : $match[2],
                'content' => $content,
                'published_at' => $date,
            ];
        }

        return $entries;
    }
}
