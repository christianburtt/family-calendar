<script setup lang="ts">
import { Head, router, useForm, usePoll } from '@inertiajs/vue3';
import {
    Check,
    ChevronDown,
    Pencil,
    Plus,
    ShoppingBag,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ReplenishmentPanel from '@/components/shopping/ReplenishmentPanel.vue';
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
import entryRoutes from '@/routes/shopping/entries';
import type {
    ShoppingCadenceSuggestion,
    ShoppingCategoryOption,
    ShoppingCategoryValue,
    ShoppingListEntryRecord,
    ShoppingQuickAddItem,
    ShoppingStoreRecord,
} from '@/types';

type Props = {
    calendarId: number;
    entries: ShoppingListEntryRecord[];
    stores: ShoppingStoreRecord[];
    catalogItems: ShoppingQuickAddItem[];
    suggestions: ShoppingCadenceSuggestion[];
    categories: ShoppingCategoryOption[];
};

const props = defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Shopping', href: shoppingRoutes.index() }],
    },
});

usePoll(20_000, {
    only: ['calendarId', 'entries', 'stores', 'catalogItems', 'suggestions'],
});

const groupBy = ref<'store' | 'category'>('store');
const selectedStoreId = ref<number | 'none' | null>(null);
const showChecked = ref(true);

const quickName = ref('');
const quickQty = ref<string>('1');
const quickUnit = ref('');
const quickQtyEdited = ref(false);
const quickUnitEdited = ref(false);
const quickStoreId = ref<string>('');
const saveToCatalog = ref(false);
const showSuggestions = ref(false);
const draftCalendarId = ref<number>(props.calendarId);
const draftClearedNotice = ref<string | null>(null);

function touchQuickAddDraft(): void {
    draftCalendarId.value = props.calendarId;
    draftClearedNotice.value = null;
}

function foldText(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}

const suggestions = computed(() => {
    const query = foldText(quickName.value);

    if (query === '') {
        return [];
    }

    return props.catalogItems
        .filter((item) => {
            const haystack = item.search_text || foldText(item.name);
            return haystack.includes(query);
        })
        .slice(0, 6);
});

function resetQuickAdd(): void {
    quickName.value = '';
    quickQty.value = '1';
    quickUnit.value = '';
    quickQtyEdited.value = false;
    quickUnitEdited.value = false;
    saveToCatalog.value = false;
    showSuggestions.value = false;
}

watch(
    () => props.calendarId,
    (nextCalendarId) => {
        const hadDraft = quickName.value.trim() !== '';
        resetQuickAdd();
        quickStoreId.value = '';
        editingEntry.value = null;
        draftCalendarId.value = nextCalendarId;
        draftClearedNotice.value = hadDraft
            ? 'Household changed — quick-add draft was cleared.'
            : null;
    },
);

function addFromCatalog(item: ShoppingQuickAddItem): void {
    const payload: {
        calendar_id: number;
        shopping_item_id: number;
        store_id: number | null;
        quantity?: number;
        unit?: string | null;
    } = {
        calendar_id: draftCalendarId.value,
        shopping_item_id: item.id,
        store_id:
            quickStoreId.value !== ''
                ? Number(quickStoreId.value)
                : item.preferred_store_id,
    };

    if (quickQtyEdited.value) {
        const parsedQty = Number(quickQty.value);
        if (Number.isFinite(parsedQty) && parsedQty > 0) {
            payload.quantity = parsedQty;
        }
    }

    if (quickUnitEdited.value) {
        payload.unit = quickUnit.value.trim() || null;
    }

    router.post(entryRoutes.store().url, payload, {
        preserveScroll: true,
        onSuccess: resetQuickAdd,
    });
}

function submitQuickAdd(): void {
    const trimmed = quickName.value.trim();

    if (trimmed === '') {
        return;
    }

    const parsedQty = Number(quickQty.value);

    router.post(
        entryRoutes.store().url,
        {
            calendar_id: draftCalendarId.value,
            name: trimmed,
            quantity:
                Number.isFinite(parsedQty) && parsedQty > 0 ? parsedQty : 1,
            unit: quickUnit.value.trim() || null,
            store_id:
                quickStoreId.value !== '' ? Number(quickStoreId.value) : null,
            save_to_catalog: saveToCatalog.value,
        },
        {
            preserveScroll: true,
            onSuccess: resetQuickAdd,
        },
    );
}

const activeEntries = computed(() =>
    props.entries.filter((entry) => {
        if (entry.is_checked) {
            return false;
        }

        if (selectedStoreId.value === 'none') {
            return entry.store_id === null;
        }

        if (selectedStoreId.value !== null) {
            return entry.store_id === selectedStoreId.value;
        }

        return true;
    }),
);

const checkedEntries = computed(() =>
    props.entries.filter((entry) => entry.is_checked),
);

interface EntryGroup {
    key: string;
    label: string;
    color: string | null;
    items: ShoppingListEntryRecord[];
}

const groupedActiveEntries = computed<EntryGroup[]>(() => {
    const map = new Map<string, EntryGroup>();

    if (groupBy.value === 'store') {
        for (const store of props.stores) {
            map.set(`store-${store.id}`, {
                key: `store-${store.id}`,
                label: store.name,
                color: store.color,
                items: [],
            });
        }

        for (const entry of activeEntries.value) {
            const key =
                entry.store_id !== null
                    ? `store-${entry.store_id}`
                    : 'store-none';

            if (!map.has(key)) {
                map.set(key, {
                    key,
                    label: entry.store?.name ?? 'Any store',
                    color: entry.store?.color ?? null,
                    items: [],
                });
            }

            map.get(key)!.items.push(entry);
        }

        return Array.from(map.values()).filter((g) => g.items.length > 0);
    }

    for (const entry of activeEntries.value) {
        const key = `cat-${entry.category}`;

        if (!map.has(key)) {
            map.set(key, {
                key,
                label: entry.category_label,
                color: null,
                items: [],
            });
        }

        map.get(key)!.items.push(entry);
    }

    return Array.from(map.values());
});

function toggleEntry(entry: ShoppingListEntryRecord): void {
    router.post(
        entryRoutes.toggle(entry.id).url,
        { is_checked: !entry.is_checked },
        { preserveScroll: true },
    );
}

function deleteEntry(entry: ShoppingListEntryRecord): void {
    router.delete(entryRoutes.destroy(entry.id).url, {
        preserveScroll: true,
    });
}

function clearChecked(): void {
    router.delete(entryRoutes.clearChecked().url, {
        data: { calendar_id: props.calendarId },
        preserveScroll: true,
    });
}

const editingEntry = ref<ShoppingListEntryRecord | null>(null);
const editForm = useForm<{
    name: string;
    category: ShoppingCategoryValue;
    store_id: string;
    quantity: string;
    unit: string;
    notes: string;
}>({
    name: '',
    category: 'other',
    store_id: '',
    quantity: '1',
    unit: '',
    notes: '',
});

function openEdit(entry: ShoppingListEntryRecord): void {
    editingEntry.value = entry;
    editForm.name = entry.name;
    editForm.category = entry.category;
    editForm.store_id = entry.store_id !== null ? String(entry.store_id) : '';
    editForm.quantity = String(entry.quantity);
    editForm.unit = entry.unit ?? '';
    editForm.notes = entry.notes ?? '';
}

function submitEdit(): void {
    if (!editingEntry.value) {
        return;
    }

    editForm
        .transform((data) => ({
            name: data.name,
            category: data.category,
            store_id: data.store_id !== '' ? Number(data.store_id) : null,
            quantity: Number(data.quantity) || 1,
            unit: data.unit.trim() || null,
            notes: data.notes.trim() || null,
        }))
        .patch(entryRoutes.update(editingEntry.value.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                editingEntry.value = null;
            },
        });
}

function formatQty(qty: number, unit: string | null): string {
    const cleanQty = Number.isInteger(qty) ? String(qty) : String(qty);
    return unit ? `${cleanQty} ${unit}` : cleanQty;
}
</script>

<template>
    <Head title="Shopping List" />

    <ShoppingPageLayout
        active="list"
        title="Shopping List"
        :description="`${activeEntries.length} active ${activeEntries.length === 1 ? 'item' : 'items'}`"
    >
        <form
            class="relative flex flex-col gap-2 rounded-lg border bg-card p-3"
            @submit.prevent="submitQuickAdd"
        >
            <div class="flex flex-wrap gap-2">
                <div class="relative min-w-48 flex-1">
                    <Input
                        v-model="quickName"
                        type="text"
                        placeholder="Add item (e.g. Lapte, Ouă, Pâine)..."
                        autocomplete="off"
                        @focus="
                            showSuggestions = true;
                            touchQuickAddDraft();
                        "
                        @input="
                            showSuggestions = true;
                            touchQuickAddDraft();
                        "
                    />
                    <div
                        v-if="showSuggestions && suggestions.length > 0"
                        class="absolute top-full right-0 left-0 z-20 mt-1 overflow-hidden rounded-md border bg-popover shadow-md"
                    >
                        <button
                            v-for="item in suggestions"
                            :key="item.id"
                            type="button"
                            class="flex w-full items-center justify-between gap-2 px-3 py-2 text-left text-sm hover:bg-accent"
                            @click="addFromCatalog(item)"
                        >
                            <span class="font-medium">{{ item.name }}</span>
                            <span class="text-xs text-muted-foreground">
                                {{
                                    formatQty(
                                        item.default_quantity,
                                        item.default_unit,
                                    )
                                }}
                            </span>
                        </button>
                    </div>
                </div>

                <Input
                    v-model="quickQty"
                    type="number"
                    step="any"
                    min="0.01"
                    class="w-20"
                    aria-label="Quantity"
                    @input="
                        quickQtyEdited = true;
                        touchQuickAddDraft();
                    "
                />
                <Input
                    v-model="quickUnit"
                    type="text"
                    placeholder="unit"
                    class="w-24"
                    aria-label="Unit"
                    @input="
                        quickUnitEdited = true;
                        touchQuickAddDraft();
                    "
                />
                <select
                    v-model="quickStoreId"
                    class="h-9 rounded-md border border-input bg-background px-2.5 text-sm"
                    aria-label="Store"
                    @change="touchQuickAddDraft()"
                >
                    <option value="">Any store</option>
                    <option
                        v-for="store in stores"
                        :key="store.id"
                        :value="String(store.id)"
                    >
                        {{ store.name }}
                    </option>
                </select>
                <Button type="submit">
                    <Plus />
                    Add
                </Button>
            </div>

            <label
                v-if="quickName.trim() !== ''"
                class="flex items-center gap-2 text-xs text-muted-foreground"
            >
                <input
                    v-model="saveToCatalog"
                    type="checkbox"
                    class="size-3.5 rounded border-input"
                    @change="touchQuickAddDraft()"
                />
                Save "{{ quickName.trim() }}" to household catalog
            </label>
            <p
                v-if="draftClearedNotice"
                class="text-xs text-amber-600 dark:text-amber-400"
            >
                {{ draftClearedNotice }}
            </p>
        </form>

        <ReplenishmentPanel
            :calendar-id="calendarId"
            :suggestions="props.suggestions"
        />

        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="flex flex-wrap items-center gap-1.5">
                <Button
                    size="sm"
                    :variant="selectedStoreId === null ? 'default' : 'outline'"
                    @click="selectedStoreId = null"
                >
                    All
                </Button>
                <Button
                    v-for="store in stores"
                    :key="store.id"
                    size="sm"
                    :variant="
                        selectedStoreId === store.id ? 'default' : 'outline'
                    "
                    @click="selectedStoreId = store.id"
                >
                    <span
                        class="size-2 rounded-full"
                        :style="{ backgroundColor: store.color }"
                    />
                    {{ store.name }}
                </Button>
                <Button
                    size="sm"
                    :variant="
                        selectedStoreId === 'none' ? 'default' : 'outline'
                    "
                    @click="selectedStoreId = 'none'"
                >
                    Unassigned
                </Button>
            </div>

            <div class="flex items-center gap-1 rounded-md border p-0.5">
                <Button
                    size="sm"
                    :variant="groupBy === 'store' ? 'secondary' : 'ghost'"
                    @click="groupBy = 'store'"
                >
                    By Store
                </Button>
                <Button
                    size="sm"
                    :variant="groupBy === 'category' ? 'secondary' : 'ghost'"
                    @click="groupBy = 'category'"
                >
                    By Category
                </Button>
            </div>
        </div>

        <div
            v-if="groupedActiveEntries.length === 0"
            class="flex flex-col items-center justify-center gap-2 rounded-lg border border-dashed py-12 text-center"
        >
            <ShoppingBag class="size-8 text-muted-foreground" />
            <p class="text-sm font-medium">Your shopping list is empty</p>
            <p class="text-xs text-muted-foreground">
                Add items above or pick staples from your Catalog.
            </p>
        </div>

        <div v-else class="flex flex-col gap-5">
            <section
                v-for="group in groupedActiveEntries"
                :key="group.key"
                class="flex flex-col gap-2"
            >
                <div class="flex items-center gap-2">
                    <span
                        v-if="group.color"
                        class="size-2.5 rounded-full"
                        :style="{ backgroundColor: group.color }"
                    />
                    <h2
                        class="text-xs font-semibold tracking-wider text-muted-foreground uppercase"
                    >
                        {{ group.label }} ({{ group.items.length }})
                    </h2>
                </div>

                <div class="divide-y rounded-lg border bg-card">
                    <div
                        v-for="entry in group.items"
                        :key="entry.id"
                        class="flex items-center gap-3 px-3 py-2.5"
                    >
                        <button
                            type="button"
                            class="flex size-7 shrink-0 items-center justify-center rounded-md border-2 border-muted-foreground/40 transition hover:border-primary"
                            :aria-label="`Check ${entry.name}`"
                            @click="toggleEntry(entry)"
                        />

                        <div
                            class="min-w-0 flex-1 cursor-pointer"
                            @click="toggleEntry(entry)"
                        >
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">
                                    {{ entry.name }}
                                </span>
                                <Badge variant="secondary">
                                    {{ formatQty(entry.quantity, entry.unit) }}
                                </Badge>
                                <Badge
                                    v-if="groupBy === 'store'"
                                    variant="outline"
                                    class="text-xs"
                                >
                                    {{ entry.category_label }}
                                </Badge>
                                <Badge
                                    v-else-if="entry.store"
                                    variant="outline"
                                    class="text-xs"
                                >
                                    <span
                                        class="mr-1 size-1.5 rounded-full"
                                        :style="{
                                            backgroundColor: entry.store.color,
                                        }"
                                    />
                                    {{ entry.store.name }}
                                </Badge>
                            </div>
                            <p
                                v-if="entry.notes"
                                class="mt-0.5 text-xs text-muted-foreground"
                            >
                                {{ entry.notes }}
                            </p>
                        </div>

                        <div class="flex shrink-0 items-center gap-1">
                            <Button
                                variant="ghost"
                                size="icon"
                                :aria-label="`Edit ${entry.name}`"
                                @click="openEdit(entry)"
                            >
                                <Pencil class="size-4" />
                            </Button>
                            <Button
                                variant="ghost"
                                size="icon"
                                :aria-label="`Remove ${entry.name}`"
                                @click="deleteEntry(entry)"
                            >
                                <Trash2 class="size-4" />
                            </Button>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <section v-if="checkedEntries.length > 0" class="flex flex-col gap-2">
            <div class="flex items-center justify-between">
                <button
                    type="button"
                    class="flex items-center gap-1.5 text-sm font-medium text-muted-foreground hover:text-foreground"
                    @click="showChecked = !showChecked"
                >
                    <ChevronDown
                        class="size-4 transition-transform"
                        :class="{ '-rotate-90': !showChecked }"
                    />
                    Checked off ({{ checkedEntries.length }})
                </button>

                <Button variant="ghost" size="sm" @click="clearChecked">
                    Clear checked
                </Button>
            </div>

            <div
                v-if="showChecked"
                class="divide-y rounded-lg border bg-muted/30"
            >
                <div
                    v-for="entry in checkedEntries"
                    :key="entry.id"
                    class="flex items-center gap-3 px-3 py-2 text-muted-foreground"
                >
                    <button
                        type="button"
                        class="flex size-7 shrink-0 items-center justify-center rounded-md border-2 border-primary bg-primary text-primary-foreground"
                        :aria-label="`Uncheck ${entry.name}`"
                        @click="toggleEntry(entry)"
                    >
                        <Check class="size-4" />
                    </button>

                    <div
                        class="min-w-0 flex-1 cursor-pointer"
                        @click="toggleEntry(entry)"
                    >
                        <span class="line-through">{{ entry.name }}</span>
                        <span class="ml-2 text-xs">
                            {{ formatQty(entry.quantity, entry.unit) }}
                        </span>
                    </div>

                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="`Remove ${entry.name}`"
                        @click="deleteEntry(entry)"
                    >
                        <Trash2 class="size-4" />
                    </Button>
                </div>
            </div>
        </section>

        <Dialog
            :open="editingEntry !== null"
            @update:open="(open) => !open && (editingEntry = null)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Edit item</DialogTitle>
                    <DialogDescription>
                        Adjust quantity, store, or notes for this list entry.
                    </DialogDescription>
                </DialogHeader>

                <form class="flex flex-col gap-4" @submit.prevent="submitEdit">
                    <div class="space-y-1.5">
                        <Label for="edit-entry-name">Name</Label>
                        <Input
                            id="edit-entry-name"
                            v-model="editForm.name"
                            required
                        />
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div class="space-y-1.5">
                            <Label for="edit-entry-qty">Quantity</Label>
                            <Input
                                id="edit-entry-qty"
                                v-model="editForm.quantity"
                                type="number"
                                step="any"
                                min="0.01"
                                required
                            />
                        </div>
                        <div class="space-y-1.5">
                            <Label for="edit-entry-unit">Unit</Label>
                            <Input
                                id="edit-entry-unit"
                                v-model="editForm.unit"
                                placeholder="buc, kg, l"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div class="space-y-1.5">
                            <Label for="edit-entry-store">Store</Label>
                            <select
                                id="edit-entry-store"
                                v-model="editForm.store_id"
                                class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option value="">Any store</option>
                                <option
                                    v-for="store in stores"
                                    :key="store.id"
                                    :value="String(store.id)"
                                >
                                    {{ store.name }}
                                </option>
                            </select>
                        </div>
                        <div class="space-y-1.5">
                            <Label for="edit-entry-category">Category</Label>
                            <select
                                id="edit-entry-category"
                                v-model="editForm.category"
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
                    </div>

                    <div class="space-y-1.5">
                        <Label for="edit-entry-notes">Notes</Label>
                        <Input id="edit-entry-notes" v-model="editForm.notes" />
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            @click="editingEntry = null"
                        >
                            Cancel
                        </Button>
                        <Button type="submit" :disabled="editForm.processing">
                            Save
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </ShoppingPageLayout>
</template>
