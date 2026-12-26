export type ShoppingCategoryValue =
    | 'produce'
    | 'dairy'
    | 'meat'
    | 'bakery'
    | 'pantry'
    | 'beverages'
    | 'household'
    | 'personal_care'
    | 'pharmacy'
    | 'baby'
    | 'pet'
    | 'other';

export interface ShoppingCategoryOption {
    value: ShoppingCategoryValue;
    label: string;
}

export interface ShoppingStoreSummary {
    id: number;
    name: string;
    color: string;
}

export interface ShoppingStoreRecord extends ShoppingStoreSummary {
    sort_order: number;
    preferred_items_count?: number;
    list_entries_count?: number;
}

export interface ShoppingCatalogItem {
    id: number;
    name: string;
    category: ShoppingCategoryValue;
    category_label: string;
    preferred_store_id: number | null;
    preferred_store: ShoppingStoreSummary | null;
    default_quantity: number | null;
    default_unit: string | null;
    restock_interval_days: number | null;
    notes: string | null;
}

export interface ShoppingQuickAddItem {
    id: number;
    name: string;
    search_text: string;
    category: ShoppingCategoryValue;
    preferred_store_id: number | null;
    default_quantity: number;
    default_unit: string | null;
}

export interface ShoppingListEntryRecord {
    id: number;
    shopping_item_id: number | null;
    store_id: number | null;
    store: ShoppingStoreSummary | null;
    name: string;
    category: ShoppingCategoryValue;
    category_label: string;
    quantity: number;
    unit: string | null;
    notes: string | null;
    is_checked: boolean;
    checked_at: string | null;
    added_by: string | null;
    checked_by: string | null;
}
