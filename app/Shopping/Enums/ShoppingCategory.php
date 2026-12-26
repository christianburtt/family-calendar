<?php

namespace App\Shopping\Enums;

/**
 * Categories for household shopping items and list entries.
 */
enum ShoppingCategory: string
{
    case Produce = 'produce';
    case Dairy = 'dairy';
    case Meat = 'meat';
    case Bakery = 'bakery';
    case Pantry = 'pantry';
    case Beverages = 'beverages';
    case Household = 'household';
    case PersonalCare = 'personal_care';
    case Pharmacy = 'pharmacy';
    case Baby = 'baby';
    case Pet = 'pet';
    case Other = 'other';

    /**
     * Human-readable category label.
     */
    public function label(): string
    {
        return match ($this) {
            self::Produce => 'Produce',
            self::Dairy => 'Dairy',
            self::Meat => 'Meat & Fish',
            self::Bakery => 'Bakery',
            self::Pantry => 'Pantry',
            self::Beverages => 'Beverages',
            self::Household => 'Household',
            self::PersonalCare => 'Personal Care',
            self::Pharmacy => 'Pharmacy',
            self::Baby => 'Baby',
            self::Pet => 'Pet',
            self::Other => 'Other',
        };
    }

    /**
     * All category string values.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $category): string => $category->value, self::cases());
    }
}
