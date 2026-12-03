<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Enum;

enum Permission: string
{
    case BillingRead = 'billing.read';
    case BillingManage = 'billing.manage';
    case NodesRead = 'nodes.read';
    case NodesManage = 'nodes.manage';
    case DockerManage = 'docker.manage';
    case KvmManage = 'kvm.manage';
    case ShopRead = 'shop.read';
    case ShopManage = 'shop.manage';
    case UsersRead = 'users.read';
    case UsersManage = 'users.manage';
    case AuditRead = 'audit.read';
    case SecurityManage = 'security.manage';
    case WebhooksManage = 'webhooks.manage';
    case TicketsRead = 'tickets.read';
    case TicketsReply = 'tickets.reply';
    case TicketsStatus = 'tickets.status';
    case MetricsRead = 'metrics.read';
    case JobsRead = 'jobs.read';
    case GamesInventoryRead = 'games.inventory.read';
    case WebspaceInventoryRead = 'webspaces.inventory.read';
    case MailInventoryRead = 'mail.inventory.read';
    case DatabaseInventoryRead = 'database.inventory.read';
    case KvmInventoryRead = 'kvm.inventory.read';
    case ProxmoxInventoryRead = 'proxmox.inventory.read';
    case Teamspeak3InventoryRead = 'teamspeak3.inventory.read';
    case Teamspeak6InventoryRead = 'teamspeak6.inventory.read';
    case DnsInventoryRead = 'dns.inventory.read';
    case ShopProductsInventoryRead = 'shop.products.inventory.read';
    case ShopOrdersInventoryRead = 'shop.orders.inventory.read';
    case ShopContractsInventoryRead = 'shop.contracts.inventory.read';
    case BillingInvoiceInventoryRead = 'billing.invoices.inventory.read';
    case AgentInventoryRead = 'agents.inventory.read';
    case PortPoolInventoryRead = 'ports.pools.inventory.read';
    case BackupInventoryRead = 'backups.inventory.read';
}
