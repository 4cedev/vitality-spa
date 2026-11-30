<?php

namespace App\Enums;

enum ExpenseCategory: string
{
    case Laundry = 'laundry';
    case Utilities = 'utilities';
    case Supplies = 'supplies';
    case Rent = 'rent';
    case RepairsMaintenance = 'repairs_maintenance';
    case Marketing = 'marketing';
    case Transportation = 'transportation';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Laundry => 'Laundry',
            self::Utilities => 'Utilities',
            self::Supplies => 'Supplies',
            self::Rent => 'Rent',
            self::RepairsMaintenance => 'Repairs & Maintenance',
            self::Marketing => 'Marketing',
            self::Transportation => 'Transportation',
            self::Other => 'Other',
        };
    }
}