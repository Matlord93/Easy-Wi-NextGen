<?php

declare(strict_types=1);

namespace App\Module\Core\Domain\Enum;

enum UserType: string
{
    case Admin = 'admin';
    case Superadmin = 'superadmin';
    case AdminStaff = 'admin_staff';
    case Reseller = 'reseller';
    case ShopStaff = 'shop_staff';
    case Customer = 'customer';
    case CustomerSubaccount = 'customer_subaccount';

    public function isAdmin(): bool
    {
        return in_array($this, [self::Admin, self::Superadmin], true);
    }
}
