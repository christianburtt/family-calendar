<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { Pencil, Plus, Search, Trash2 } from '@lucide/vue';
import { ref, watch } from 'vue';
import ShoppingPageLayout from '@/components/shopping/ShoppingPageLayout.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import shoppingRoutes from '@/routes/shopping';
import catalogRoutes from '@/routes/shopping/catalog';
import entryRoutes from '@/routes/shopping/entries';
import insightsRoutes from '@/routes/shopping/insights';
import type {
    ShoppingCadenceSuggestion,
    ShoppingCatalogItem,
    ShoppingCategoryOption,
    ShoppingCategoryValue,
    ShoppingStoreSummary,
} from '@/types';

type Props = {
    items: ShoppingCatalogItem[];
    stores: ShoppingStoreSummary[];
    categories: ShoppingCategoryOption[];
    filters: {
        q: string;
        store: number | null;
        category: string | null;
    };
};

const props = defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Shopping', href: shoppingRoutes.index() },
            { title: 'Catalog', href: catalogRoutes.index() },
        ],
    },
});

const search = ref(props.filters.q);
const filterStore = ref<string>(
    props.filters.store !== null ? String(props.filters.store) : '',
);
const filterCategory = ref<string>(props.filters.category ?? '');

let filterTimeout: number | undefined;

function applyFilters(): void {
    router.get(
        catalogRoutes.index().url,
        {
            ...(search.value.trim() !== '' ? { q: search.value.trim() } : {}),
            ...(filterStore.value !== '' ? { store: filterStore.value } : {}),
            ...(filterCategory.value !== ''
                ? { category: filterCategory.value }
                : {}),
        },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

watch(search, () => {
    window.clearTimeout(filterTimeout);
    filterTimeout = window.setTimeout(applyFilters, 250);
});

watch([filterStore, filterCategory], applyFilters);

const dialogOpen = ref(false);
const editingItem = ref<ShoppingCatalogItem | null>(null);

const form = useForm<{
    name: string;
    category: ShoppingCategoryValue;
    preferred_store_id: string;
    default_quantity: string;
    default_unit: string;
    restock_interval_days: string;
    notes: string;
}>({
    name: '',
    category: 'other',
    preferred_store_id: '',
    default_quantity: '1',
    default_unit: '',
    restock_interval_days: '',
    notes: '',
});

function openCreate(): void {
    editingItem.value = null;
    form.reset();
    form.category = 'other';
    form.default_quantity = '1';
    dialogOpen.value = true;
}

function openEdit(item: ShoppingCatalogItem): void {
    editingItem.value = item;
    form.name = item.name;
    form.category = item.category;
    form.preferred_store_id =
        item.preferred_store_id !== null ? String(item.preferred_store_id) : '';
    form.default_quantity =
        item.default_quantity !== null ? String(item.default_quantity) : '';
    form.default_unit = item.default_unit ?? '';
    form.restock_interval_days =
        item.restock_interval_days !== null
            ? String(item.restock_interval_days)
            : '';
    form.notes = item.notes ?? '';
    dialogOpen.value = true;
}

function submitForm(): void {
    const transformed = form.transform((data) => ({
        name: data.name,
        category: data.category,
        preferred_store_id:
            data.preferred_store_id !== ''
                ? Number(data.preferred_store_id)
                : null,
        default_quantity:
            data.default_quantity !== '' ? Number(data.default_quantity) : null,
        default_unit: data.default_unit.trim() || null,
        restock_interval_days:
            data.restock_interval_days !== ''
                ? Number(data.restock_interval_days)
                : null,
        notes: data.notes.trim() || null,
    }));

    if (editingItem.value) {
        transformed.patch(catalogRoutes.update(editingItem.value.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                dialogOpen.value = false;
            },
        });
    } else {
        transformed.post(catalogRoutes.store().url, {
            preserveScroll: true,
            onSuccess: () => {
                dialogOpen.value = false;
            },
        });
    }
}

function deleteItem(item: ShoppingCatalogItem): void {
    router.delete(catalogRoutes.destroy(item.id).url, {
        preserveScroll: true,
    });
}

function addToList(item: ShoppingCatalogItem): void {
    router.post(
        entryRoutes.store().url,
        { shopping_item_id: item.id },
        { preserveScroll: true },
    );
}

function cadenceLabel(cadence: ShoppingCadenceSuggestion): string {
    const interval =
        cadence.interval_source === 'manual'
            ? `Manual: ${cadence.interval_days}d`
            : `Every ~${cadence.interval_days}d`;

    if (cadence.is_snoozed) {
        return `${interval} · Snoozed`;
    }

    if (cadence.days_until_due === 0) {
        return `${interval} · Due today`;
    }

    if (cadence.days_until_due !== null && cadence.days_until_due < 0) {
        return `${interval} · Overdue`;
    }

    if (cadence.urgency === 'due_soon') {
        if (cadence.days_until_due !== null) {
            return `${interval} · Due in ${cadence.days_until_due}d`;
        }

        return `${interval} · Due soon`;
    }

    return interval;
}

function cadenceVariant(
    cadence: ShoppingCadenceSuggestion,
): 'destructive' | 'secondary' | 'outline' {
    if (cadence.is_snoozed) {
        return 'outline';
    }

    if (cadence.days_until_due === 0) {
        return 'secondary';
    }

    if (cadence.days_until_due !== null && cadence.days_until_due < 0) {
        return 'destructive';
    }

    if (cadence.urgency === 'due_soon') {
        return 'secondary';
    }

    return 'outline';
}
</script>

<template>
    <Head title="Shopping Catalog" />

    <ShoppingPageLayout
        active="catalog"
        title="Catalog"
        description="Household staples with default store, quantity, and restock cadence."
    >
        <template #actions>
            <Button size="sm" @click="openCreate">
                <Plus />
                Add item
            </Button>
        </template>

        <div class="flex flex-wrap gap-2">
            <div class="relative min-w-48 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    placeholder="Search catalog (diacritic-insensitive)..."
                    class="pl-9"
                />
            </div>

            <select
                v-model="filterStore"
                class="h-9 rounded-md border border-input bg-background px-2.5 text-sm"
                aria-label="Filter by store"
            >
                <option value="">All stores</option>
                <option
                    v-for="store in stores"
                    :key="store.id"
                    :value="String(store.id)"
                >
                    {{ store.name }}
                </option>
            </select>

            <select
                v-model="filterCategory"
                class="h-9 rounded-md border border-input bg-background px-2.5 text-sm"
                aria-label="Filter by category"
            >
                <option value="">All categories</option>
                <option
                    v-for="cat in categories"
                    :key="cat.value"
                    :value="cat.value"
                >
                    {{ cat.label }}
                </option>
            </select>
        </div>

        <div
            v-if="items.length === 0"
            class="rounded-lg border border-dashed py-12 text-center text-sm text-muted-foreground"
        >
            No catalog items match your filters.
        </div>

        <div v-else class="divide-y rounded-lg border bg-card">
            <div
                v-for="item in items"
                :key="item.id"
                class="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
            >
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-medium">{{ item.name }}</span>
                        <Badge variant="outline">
                            {{ item.category_label }}
                        </Badge>
                        <Badge v-if="item.preferred_store" variant="secondary">
                            <span
                                class="mr-1 size-1.5 rounded-full"
                                :style="{
                                    backgroundColor: item.preferred_store.color,
                                }"
                            />
                            {{ item.preferred_store.name }}
                        </Badge>
                        <span
                            v-if="item.default_quantity !== null"
                            class="text-xs text-muted-foreground"
                        >
                            {{ item.default_quantity }}
                            {{ item.default_unit ?? '' }}
                        </span>
                        <span
                            v-if="
                                !item.cadence_summary &&
                                item.restock_interval_days !== null
                            "
                            class="text-xs text-muted-foreground"
                        >
                            · Every {{ item.restock_interval_days }}d
                        </span>
                        <Badge
                            v-if="item.cadence_summary"
                            :variant="cadenceVariant(item.cadence_summary)"
                            class="text-xs"
                        >
                            {{ cadenceLabel(item.cadence_summary) }}
                        </Badge>
                        <Link
                            v-if="item.price_summary"
                            :href="
                                insightsRoutes.index({
                                    query: { item: item.id },
                                })
                            "
                            class="inline-flex items-center gap-1 rounded-full border bg-muted/50 px-2 py-0.5 text-xs text-muted-foreground transition-colors hover:bg-accent hover:text-accent-foreground"
                        >
                            <span>
                                {{ item.price_summary.last_price.toFixed(2) }}
                                {{ item.price_summary.currency }}
                            </span>
                            <span v-if="item.price_summary.best_store_name">
                                · Best:
                                {{ item.price_summary.best_price.toFixed(2) }} @
                                {{ item.price_summary.best_store_name }}
                            </span>
                        </Link>
                    </div>
                    <p v-if="item.notes" class="text-xs text-muted-foreground">
                        {{ item.notes }}
                    </p>
                </div>

                <div class="flex items-center gap-1.5">
                    <Button
                        size="sm"
                        variant="secondary"
                        @click="addToList(item)"
                    >
                        <Plus class="size-3.5" />
                        Add to list
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="`Edit ${item.name}`"
                        @click="openEdit(item)"
                    >
                        <Pencil class="size-4" />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="`Delete ${item.name}`"
                        @click="deleteItem(item)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
            </div>
        </div>

        <Dialog :open="dialogOpen" @update:open="(open) => (dialogOpen = open)">
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>
                        {{
                            editingItem
                                ? 'Edit catalog item'
                                : 'Add catalog item'
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        Save defaults so adding this item to the list takes one
                        tap.
                    </DialogDescription>
                </DialogHeader>

                <form class="flex flex-col gap-4" @submit.prevent="submitForm">
                    <div class="space-y-1.5">
                        <Label for="cat-name">Name</Label>
                        <Input id="cat-name" v-model="form.name" required />
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div class="space-y-1.5">
                            <Label for="cat-category">Category</Label>
                            <select
                                id="cat-category"
                                v-model="form.category"
                                class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option
                                    v-for="cat in categories"
                                    :key="cat.value"
                                    :value="cat.value"
                                >
                                    {{ cat.label }}
                                </option>
                            </select>
                        </div>

                        <div class="space-y-1.5">
                            <Label for="cat-store">Preferred store</Label>
                            <select
                                id="cat-store"
                                v-model="form.preferred_store_id"
                                class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option value="">None</option>
                                <option
                                    v-for="store in stores"
                                    :key="store.id"
                                    :value="String(store.id)"
                                >
                                    {{ store.name }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-3 gap-3">
                        <div class="space-y-1.5">
                            <Label for="cat-qty">Default qty</Label>
                            <Input
                                id="cat-qty"
                                v-model="form.default_quantity"
                                type="number"
                                step="any"
                                min="0.01"
                            />
                        </div>
                        <div class="space-y-1.5">
                            <Label for="cat-unit">Unit</Label>
                            <Input
                                id="cat-unit"
                                v-model="form.default_unit"
                                placeholder="buc, kg, l"
                            />
                        </div>
                        <div class="space-y-1.5">
                            <Label for="cat-restock">Restock (days)</Label>
                            <Input
                                id="cat-restock"
                                v-model="form.restock_interval_days"
                                type="number"
                                min="1"
                                placeholder="7"
                            />
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <Label for="cat-notes">Notes</Label>
                        <Input id="cat-notes" v-model="form.notes" />
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            @click="dialogOpen = false"
                        >
                            Cancel
                        </Button>
                        <Button type="submit" :disabled="form.processing">
                            {{ editingItem ? 'Save' : 'Create' }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </ShoppingPageLayout>
</template>
