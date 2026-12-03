<?php

declare(strict_types=1);

namespace App\Module\Voice\UI\Controller\Admin;

use App\Infrastructure\Http\ApiReadPage;
use App\Module\PanelAdmin\UI\StaffInventoryView;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class StaffTeamspeakInventory
{
    private const string TEAMSPEAK_3 = <<<'SQL'
        SELECT id, 'standalone' AS deployment, name, status, updated_at, NULL AS slots
        FROM ts3_instances
        UNION ALL
        SELECT id, 'virtual' AS deployment, name, status, updated_at, NULL AS slots
        FROM ts3_virtual_servers WHERE archived_at IS NULL
        SQL;

    private const string TEAMSPEAK_6 = <<<'SQL'
        SELECT id, 'standalone' AS deployment, name, status, updated_at, NULL AS slots
        FROM ts6_instances
        UNION ALL
        SELECT id, 'virtual' AS deployment, name, status, updated_at, slots
        FROM ts6_virtual_servers WHERE archived_at IS NULL
        SQL;

    public function __construct(private EntityManagerInterface $em, private StaffInventoryView $view)
    {
    }

    /** @param 3|6 $version */
    public function render(Request $request, int $version): Response
    {
        $page = ApiReadPage::fromRequest($request);
        [$union, $route, $activeNav, $title] = match ($version) {
            3 => [self::TEAMSPEAK_3, 'admin_ts3_servers_index', 'ts3-servers', 'inventory.title.teamspeak3'],
            6 => [self::TEAMSPEAK_6, 'admin_ts6_servers_index', 'ts6-servers', 'inventory.title.teamspeak6'],
        };

        $rows = $this->em->getConnection()->fetchAllAssociative(<<<SQL
            SELECT id, deployment, name,
                CASE
                    WHEN LOWER(TRIM(status)) IN ('running', 'online', 'started', 'up') THEN 'online'
                    WHEN LOWER(TRIM(status)) IN ('stopped', 'offline', 'down') THEN 'offline'
                    WHEN LOWER(TRIM(status)) IN ('planned', 'provisioning', 'deleting', 'deleted', 'missing', 'error', 'external') THEN LOWER(TRIM(status))
                    ELSE 'unknown'
                END AS status,
                slots
            FROM ($union) inventory
            ORDER BY updated_at DESC, deployment ASC, id DESC
            LIMIT :limit OFFSET :offset
            SQL,
            ['limit' => $page->limit + 1, 'offset' => $page->offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        $columns = [
            'id' => 'inventory.column.id',
            'deployment' => 'inventory.column.deployment',
            'name' => 'inventory.column.name',
            'status' => 'inventory.column.status',
        ];
        if ($version === 6) {
            $columns['slots'] = 'inventory.column.slots';
        }

        return $this->view->render($route, $activeNav, $title, $columns, $rows, $page);
    }
}
