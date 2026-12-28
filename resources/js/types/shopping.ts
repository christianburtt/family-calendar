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

export interface ShoppingPriceSummary {
    last_price: number;
    best_price: number;
    best_store_name: string | null;
    currency: string;
}

export interface ShoppingCadenceSuggestion {
    shopping_item_id: number;
    name: string;
    category: ShoppingCategoryValue;
    category_label: string;
    preferred_store_id: number | null;
    preferred_store_name: string | null;
    preferred_store_color: string | null;
    recommended_store_id: number | null;
    recommended_store_name: string | null;
    recommended_store_color: string | null;
    default_quantity: number | null;
    default_unit: string | null;
    interval_days: number;
    interval_source: 'manual' | 'learned';
    confidence: 'manual' | 'low' | 'medium' | 'high';
    purchase_count: number;
    last_purchased_at: string | null;
    days_since_purchase: number | null;
    next_due_at: string | null;
    days_until_due: number | null;
    urgency: 'overdue' | 'due_soon' | 'ok';
    reason: string;
    best_price: number | null;
    best_price_store_id: number | null;
    best_price_store_name: string | null;
    currency: string | null;
    is_snoozed: boolean;
    snoozed_until: string | null;
    already_on_list: boolean;
}

export interface ShoppingPlannedRunItem {
    shopping_item_id: number;
    name: string;
    note: string | null;
}

export interface ShoppingPlannedStoreRun {
    store_id: number | null;
    store_name: string;
    store_color: string | null;
    reason: string;
    suggested_day: string;
    items: ShoppingPlannedRunItem[];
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
    price_summary?: ShoppingPriceSummary | null;
    cadence_summary?: ShoppingCadenceSuggestion | null;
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

export type ReceiptStatusValue =
    | 'pending'
    | 'processing'
    | 'review'
    | 'confirmed'
    | 'failed';

export interface ShoppingReceiptSummary {
    id: number;
    store_id: number | null;
    store: ShoppingStoreSummary | null;
    store_name_raw: string | null;
    purchased_at: string | null;
    currency: string;
    total_amount: number | null;
    status: ReceiptStatusValue;
    ocr_error: string | null;
    is_duplicate: boolean;
    duplicate_of_id: number | null;
    files_count: number;
    lines_count: number;
    uploaded_by: string | null;
    confirmed_at: string | null;
    created_at: string | null;
}

export interface ShoppingReceiptFile {
    id: number;
    page_order: number;
    original_name: string;
    mime_type: string;
    is_pdf: boolean;
    size: number;
    has_thumbnail: boolean;
    ocr_markdown: string | null;
}

export interface ShoppingReceiptLine {
    id: number;
    shopping_item_id: number | null;
    line_order: number;
    raw_name: string;
    normalized_name: string | null;
    category: ShoppingCategoryValue;
    quantity: number;
    unit: string | null;
    unit_price: number | null;
    line_total: number | null;
    is_ignored: boolean;
}

export interface ShoppingReceiptDuplicateRef {
    id: number;
    purchased_at: string | null;
    created_at: string | null;
    store_name_raw: string | null;
}

export interface ShoppingReceiptDetail {
    id: number;
    store_id: number | null;
    store: ShoppingStoreSummary | null;
    store_name_raw: string | null;
    purchased_at: string | null;
    currency: string;
    total_amount: number | null;
    status: ReceiptStatusValue;
    ocr_text: string | null;
    ocr_error: string | null;
    ocr_model: string | null;
    extractor_model: string | null;
    notes: string | null;
    uploaded_by: string | null;
    confirmed_by: string | null;
    confirmed_at: string | null;
    revision: number;
    created_at: string | null;
    is_duplicate: boolean;
    duplicate_of: ShoppingReceiptDuplicateRef | null;
    files: ShoppingReceiptFile[];
    lines: ShoppingReceiptLine[];
}

export interface ShoppingReceiptCatalogOption {
    id: number;
    name: string;
    search_text: string;
    category: ShoppingCategoryValue;
    default_unit: string | null;
}

export interface ShoppingMonthlyStoreSpend {
    id: number | null;
    name: string;
    color: string | null;
    total: number;
    receipt_count: number;
}

export interface ShoppingMonthlySpend {
    month: string;
    total: number;
    receipt_count: number;
    stores: ShoppingMonthlyStoreSpend[];
}

export interface ShoppingInsightsItemSummary {
    id: number;
    name: string;
    category: ShoppingCategoryValue;
    category_label: string;
    default_unit: string | null;
    price_summary?: ShoppingPriceSummary | null;
}

export interface ShoppingItemPriceEntry {
    id: number;
    receipt_id: number;
    date: string | null;
    store: {
        id: number | null;
        name: string;
        color: string | null;
    } | null;
    quantity: number;
    unit: string | null;
    unit_price: number | null;
    line_total: number | null;
    currency: string;
}

export interface ShoppingItemPricePoint {
    price: number;
    currency: string;
    date: string | null;
    store_name: string | null;
    store_color: string | null;
    unit: string | null;
}

export interface ShoppingItemPriceHistory {
    entries: ShoppingItemPriceEntry[];
    best_price: ShoppingItemPricePoint | null;
    last_price: ShoppingItemPricePoint | null;
}
