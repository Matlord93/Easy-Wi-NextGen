<?php

declare(strict_types=1);

namespace App\Module\PanelAdmin\UI;

use App\Infrastructure\Http\ApiReadPage;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

final readonly class StaffInventoryView
{
    public function __construct(private Environment $twig)
    {
    }

    /**
     * @param array<string, string> $columns Field aliases and their translation keys
     * @param array<array-key, array<string, mixed>> $rows Scalar projection with at most one extra row
     */
    public function render(string $route, string $activeNav, string $titleKey, array $columns, array $rows, ApiReadPage $page): Response
    {
        $displayRows = [];
        $fields = array_keys($columns);
        foreach (array_slice($rows, 0, $page->limit) as $row) {
            $displayRow = [];
            foreach ($fields as $field) {
                $displayRow[$field] = $this->displayValue($row[$field] ?? null);
            }
            $displayRows[] = $displayRow;
        }

        return new Response($this->twig->render('admin/staff/inventory.html.twig', [
            'route' => $route,
            'activeNav' => $activeNav,
            'titleKey' => $titleKey,
            'columns' => $columns,
            'rows' => $displayRows,
            'limit' => $page->limit,
            'previousOffset' => $page->offset > 0 ? max(0, $page->offset - $page->limit) : null,
            'nextOffset' => $page->nextOffset(count($rows)),
        ]), Response::HTTP_OK, ['Cache-Control' => 'private, no-store']);
    }

    private function displayValue(mixed $value): string|int|float|bool|null
    {
        return match (true) {
            $value instanceof \BackedEnum => $value->value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i:s'),
            is_scalar($value) => $value,
            default => null,
        };
    }
}
