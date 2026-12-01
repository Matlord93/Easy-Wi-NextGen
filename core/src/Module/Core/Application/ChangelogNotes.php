<?php

declare(strict_types=1);

namespace App\Module\Core\Application;

/** @psalm-type ChangelogBlock = array{kind: 'heading'|'paragraph', text: string}|array{kind: 'list', items: list<string>} */
final class ChangelogNotes
{
    public static function content(?string $notes): string
    {
        $lines = preg_split('/\R/u', $notes ?? '') ?: [];

        return trim(implode("\n", array_filter($lines, static function (string $line): bool {
            $line = trim($line);

            return !in_array($line, [
                'See release notes.',
                'Vollständiger Changelog im Release-Anhang `CHANGELOG.md`.',
                'Für diese Version wurden keine Changelog-Einträge hinterlegt.',
                '<!-- easywi:release-changelog:start -->',
                '<!-- easywi:release-changelog:end -->',
            ], true)
                && preg_match('/^easywi-channel:\s*(?:stable|beta|dev|alpha)$/iD', $line) !== 1
                && preg_match('~^(?:Weitere Einträge stehen im vollständigen Changelog\.\s+)?(?:\[[^\]]+\]\()?https://github\.com/[^/\s]+/[^/\s]+/releases/download/[^\s)]+/CHANGELOG\.md\)?$~iuD', $line) !== 1
                && preg_match('~^(?:\*{0,2}Full Changelog(?::\*{0,2}|\*{0,2}:)\s*)?(?:\[[^\]]+\]\()?https://github\.com/[^/\s]+/[^/\s]+/compare/[^\s)]+\)?$~iD', $line) !== 1;
        })));
    }

    /** @return list<ChangelogBlock> */
    public static function blocks(?string $notes): array
    {
        $blocks = [];
        $items = [];
        foreach (explode("\n", self::content($notes)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^[-*+]\s+(.+)$/D', $line, $match) === 1) {
                $items[] = $match[1];
                continue;
            }
            if ($items !== []) {
                $blocks[] = ['kind' => 'list', 'items' => $items];
                $items = [];
            }
            if (preg_match('/^#{1,6}\s+(.+)$/D', $line, $match) === 1) {
                $blocks[] = ['kind' => 'heading', 'text' => $match[1]];
            } else {
                $blocks[] = ['kind' => 'paragraph', 'text' => $line];
            }
        }
        if ($items !== []) {
            $blocks[] = ['kind' => 'list', 'items' => $items];
        }

        return $blocks;
    }
}
