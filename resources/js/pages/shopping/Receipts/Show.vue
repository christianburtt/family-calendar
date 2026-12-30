<script setup lang="ts">
import { Head, Link, router, useForm, usePoll } from '@inertiajs/vue3';
import {
    AlertTriangle,
    ArrowLeft,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    ExternalLink,
    FileText,
    Loader2,
    Plus,
    RefreshCw,
    Trash2,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ShoppingPageLayout from '@/components/shopping/ShoppingPageLayout.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import receiptRoutes from '@/routes/shopping/receipts';
import fileRoutes from '@/routes/shopping/receipts/files';
import type {
    ShoppingCategoryOption,
    ShoppingCategoryValue,
    ShoppingReceiptCatalogOption,
    ShoppingReceiptDetail,
    ShoppingStoreSummary,
} from '@/types';

type Props = {
    calendarId: number;
    receipt: ShoppingReceiptDetail;
    stores: ShoppingStoreSummary[];
    catalogItems: ShoppingReceiptCatalogOption[];
    categories: ShoppingCategoryOption[];
    defaultCurrency: string;
    matchingActiveListCount: number;
};

interface EditableLine {
    key: string;
    shopping_item_id: string;
    create_catalog_item: boolean;
    catalog_item_name: string;
    raw_name: string;
    normalized_name: string;
    category: ShoppingCategoryValue;
    quantity: string;
    unit: string;
    unit_price: string;
    line_total: string;
    is_ignored: boolean;
}

const props = defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Shopping', href: shoppingRoutes.index() },
            { title: 'Receipts', href: receiptRoutes.index() },
            { title: 'Review', href: '#' },
        ],
    },
});

const isProcessing = computed(
    () =>
        props.receipt.status === 'pending' ||
        props.receipt.status === 'processing',
);

const { start: startPolling, stop: stopPolling } = usePoll(
    5_000,
    { only: ['calendarId', 'receipt', 'matchingActiveListCount'] },
    { autoStart: false },
);

watch(
    isProcessing,
    (processing) => {
        if (processing) {
            startPolling();
        } else {
            stopPolling();
        }
    },
    { immediate: true },
);

const showPhotosMobile = ref(false);
const createNewStore = ref(false);
const deleteDialogOpen = ref(false);
const lineKeyCounter = ref(0);

function nextLineKey(): string {
    lineKeyCounter.value += 1;
    return `line-${lineKeyCounter.value}`;
}

function buildEditableLines(receipt: ShoppingReceiptDetail): EditableLine[] {
    return receipt.lines.map((line) => ({
        key: `existing-${line.id}`,
        shopping_item_id:
            line.shopping_item_id !== null ? String(line.shopping_item_id) : '',
        create_catalog_item: false,
        catalog_item_name: line.normalized_name ?? line.raw_name,
        raw_name: line.raw_name,
        normalized_name: line.normalized_name ?? line.raw_name,
        category: line.category,
        quantity: String(line.quantity),
        unit: line.unit ?? '',
        unit_price: line.unit_price !== null ? String(line.unit_price) : '',
        line_total: line.line_total !== null ? String(line.line_total) : '',
        is_ignored: line.is_ignored,
    }));
}

const form = useForm<{
    calendar_id: number;
    expected_revision: number;
    store_id: string;
    new_store_name: string;
    purchased_at: string;
    currency: string;
    total_amount: string;
    notes: string;
    lines: EditableLine[];
}>({
    calendar_id: props.calendarId,
    expected_revision: props.receipt.revision,
    store_id:
        props.receipt.store_id !== null ? String(props.receipt.store_id) : '',
    new_store_name: '',
    purchased_at: props.receipt.purchased_at ?? '',
    currency: props.receipt.currency || props.defaultCurrency || 'RON',
    total_amount:
        props.receipt.total_amount !== null
            ? String(props.receipt.total_amount)
            : '',
    notes: props.receipt.notes ?? '',
    lines: buildEditableLines(props.receipt),
});

function syncFormFromReceipt(receipt: ShoppingReceiptDetail): void {
    form.expected_revision = receipt.revision;
    form.store_id = receipt.store_id !== null ? String(receipt.store_id) : '';
    form.new_store_name = '';
    form.purchased_at = receipt.purchased_at ?? '';
    form.currency = receipt.currency || props.defaultCurrency || 'RON';
    form.total_amount =
        receipt.total_amount !== null ? String(receipt.total_amount) : '';
    form.notes = receipt.notes ?? '';
    form.lines = buildEditableLines(receipt);
}

watch(
    () => props.receipt,
    (nextReceipt) => {
        if (!form.isDirty) {
            syncFormFromReceipt(nextReceipt);
        }
    },
);

function addLine(): void {
    form.lines.push({
        key: nextLineKey(),
        shopping_item_id: '',
        create_catalog_item: false,
        catalog_item_name: '',
        raw_name: '',
        normalized_name: '',
        category: 'other',
        quantity: '1',
        unit: '',
        unit_price: '',
        line_total: '',
        is_ignored: false,
    });
}

function removeLine(index: number): void {
    form.lines.splice(index, 1);
}

function toggleCreateCatalogItem(line: EditableLine): void {
    line.create_catalog_item = !line.create_catalog_item;
    if (line.create_catalog_item) {
        line.shopping_item_id = '';
        if (!line.catalog_item_name) {
            line.catalog_item_name = line.normalized_name || line.raw_name;
        }
    }
}

function onCatalogSelect(line: EditableLine): void {
    if (line.shopping_item_id !== '') {
        line.create_catalog_item = false;
        const matched = props.catalogItems.find(
            (item) => String(item.id) === line.shopping_item_id,
        );
        if (matched) {
            line.category = matched.category;
            if (!line.unit && matched.default_unit) {
                line.unit = matched.default_unit;
            }
        }
    }
}

function submitConfirm(): void {
    form.transform((data) => ({
        calendar_id: props.calendarId,
        expected_revision: data.expected_revision,
        store_id:
            !createNewStore.value && data.store_id !== ''
                ? Number(data.store_id)
                : null,
        new_store_name: createNewStore.value
            ? data.new_store_name.trim() || null
            : null,
        purchased_at: data.purchased_at || null,
        currency: data.currency.trim().toUpperCase() || props.defaultCurrency,
        total_amount:
            data.total_amount !== '' ? Number(data.total_amount) : null,
        notes: data.notes.trim() || null,
        lines: data.lines
            .filter((line) => line.raw_name.trim() !== '')
            .map((line) => ({
                shopping_item_id:
                    !line.create_catalog_item && line.shopping_item_id !== ''
                        ? Number(line.shopping_item_id)
                        : null,
                create_catalog_item: line.create_catalog_item,
                catalog_item_name: line.create_catalog_item
                    ? line.catalog_item_name.trim() ||
                      line.normalized_name.trim() ||
                      line.raw_name.trim()
                    : null,
                raw_name: line.raw_name.trim(),
                normalized_name: line.normalized_name.trim() || null,
                category: line.category,
                quantity:
                    line.quantity !== '' && Number(line.quantity) > 0
                        ? Number(line.quantity)
                        : 1,
                unit: line.unit.trim() || null,
                unit_price:
                    line.unit_price !== '' ? Number(line.unit_price) : null,
                line_total:
                    line.line_total !== '' ? Number(line.line_total) : null,
                is_ignored: line.is_ignored,
            })),
    })).post(receiptRoutes.confirm(props.receipt.id).url, {
        preserveScroll: true,
    });
}

function retryOcr(): void {
    router.post(
        receiptRoutes.retry(props.receipt.id).url,
        {},
        { preserveScroll: true },
    );
}

function deleteReceipt(): void {
    router.delete(receiptRoutes.destroy(props.receipt.id).url);
}

function reloadReceipt(): void {
    form.clearErrors('expected_revision');
    router.reload({
        only: ['calendarId', 'receipt', 'matchingActiveListCount'],
        onSuccess: () => {
            syncFormFromReceipt(props.receipt);
        },
    });
}
</script>

<template>
    <Head
        :title="`Receipt · ${receipt.store?.name ?? receipt.store_name_raw ?? 'Review'}`"
    />

    <ShoppingPageLayout active="receipts">
        <template #header>
            <div class="flex flex-wrap items-center gap-2">
                <Button variant="ghost" size="sm" as-child>
                    <Link :href="receiptRoutes.index()">
                        <ArrowLeft />
                        Receipts
                    </Link>
                </Button>
                <h1 class="text-xl font-semibold tracking-tight">
                    {{
                        receipt.store?.name ??
                        receipt.store_name_raw ??
                        'Receipt Review'
                    }}
                </h1>
                <Badge v-if="receipt.status === 'confirmed'" variant="default">
                    Confirmed
                </Badge>
            </div>
        </template>

        <template #actions>
            <Button
                v-if="
                    receipt.status === 'review' || receipt.status === 'failed'
                "
                variant="outline"
                size="sm"
                @click="retryOcr"
            >
                <RefreshCw />
                Re-run OCR
            </Button>
            <Button
                variant="outline"
                size="sm"
                class="text-destructive hover:text-destructive"
                @click="deleteDialogOpen = true"
            >
                <Trash2 />
                Delete
            </Button>
        </template>

        <Alert v-if="form.errors.expected_revision" variant="destructive">
            <AlertTriangle class="size-4" />
            <AlertTitle>Receipt changed elsewhere</AlertTitle>
            <AlertDescription class="flex flex-wrap items-center gap-3">
                <span>{{ form.errors.expected_revision }}</span>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @click="reloadReceipt"
                >
                    <RefreshCw class="size-3.5" />
                    Reload receipt
                </Button>
            </AlertDescription>
        </Alert>

        <Alert v-if="isProcessing">
            <Loader2 class="size-4 animate-spin" />
            <AlertTitle>Reading receipt...</AlertTitle>
            <AlertDescription>
                OCR and line-item extraction are running in the background. This
                page refreshes automatically.
            </AlertDescription>
        </Alert>

        <Alert v-if="receipt.status === 'failed'" variant="destructive">
            <AlertTriangle class="size-4" />
            <AlertTitle>Could not read receipt automatically</AlertTitle>
            <AlertDescription class="flex flex-wrap items-center gap-3">
                <span>
                    {{
                        receipt.ocr_error ??
                        'You can retry OCR or enter the receipt lines manually below.'
                    }}
                </span>
                <Button size="sm" variant="outline" @click="retryOcr">
                    <RefreshCw class="size-3.5" />
                    Retry OCR
                </Button>
            </AlertDescription>
        </Alert>

        <Alert
            v-if="receipt.is_duplicate && receipt.duplicate_of"
            class="border-amber-500/50"
        >
            <AlertTriangle class="size-4 text-amber-600" />
            <AlertTitle>Possible duplicate receipt</AlertTitle>
            <AlertDescription>
                A file on this receipt matches
                <Link
                    :href="receiptRoutes.show(receipt.duplicate_of.id)"
                    class="underline underline-offset-2"
                >
                    receipt #{{ receipt.duplicate_of.id }}
                    <span v-if="receipt.duplicate_of.store_name_raw">
                        ({{ receipt.duplicate_of.store_name_raw }})
                    </span>
                </Link>
                .
            </AlertDescription>
        </Alert>

        <div class="grid gap-6 lg:grid-cols-[minmax(0,360px)_minmax(0,1fr)]">
            <div class="flex flex-col gap-3">
                <Button
                    type="button"
                    variant="outline"
                    class="justify-between lg:hidden"
                    @click="showPhotosMobile = !showPhotosMobile"
                >
                    <span> Receipt files ({{ receipt.files.length }}) </span>
                    <ChevronUp v-if="showPhotosMobile" />
                    <ChevronDown v-else />
                </Button>

                <Card
                    :class="[showPhotosMobile ? 'block' : 'hidden', 'lg:block']"
                >
                    <CardHeader class="pb-3">
                        <CardTitle class="text-base">
                            Receipt Photos ({{ receipt.files.length }})
                        </CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div
                            v-for="file in receipt.files"
                            :key="file.id"
                            class="space-y-2 rounded-lg border p-2"
                        >
                            <div
                                class="flex items-center justify-between gap-2 text-xs text-muted-foreground"
                            >
                                <span class="truncate font-medium">
                                    Page {{ file.page_order + 1 }} ·
                                    {{ file.original_name }}
                                </span>
                                <a
                                    :href="
                                        fileRoutes.show({
                                            receipt: receipt.id,
                                            file: file.id,
                                        }).url
                                    "
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex shrink-0 items-center gap-1 text-primary hover:underline"
                                >
                                    Open
                                    <ExternalLink class="size-3" />
                                </a>
                            </div>

                            <div
                                v-if="file.is_pdf"
                                class="flex items-center justify-center rounded-md bg-muted/40 py-8"
                            >
                                <a
                                    :href="
                                        fileRoutes.show({
                                            receipt: receipt.id,
                                            file: file.id,
                                        }).url
                                    "
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex items-center gap-2 text-sm font-medium text-primary hover:underline"
                                >
                                    <FileText class="size-5" />
                                    Open PDF receipt
                                </a>
                            </div>

                            <a
                                v-else
                                :href="
                                    fileRoutes.show({
                                        receipt: receipt.id,
                                        file: file.id,
                                    }).url
                                "
                                target="_blank"
                                rel="noopener noreferrer"
                                class="block overflow-hidden rounded-md bg-muted/30"
                            >
                                <img
                                    :src="
                                        file.has_thumbnail
                                            ? fileRoutes.thumbnail({
                                                  receipt: receipt.id,
                                                  file: file.id,
                                              }).url
                                            : fileRoutes.show({
                                                  receipt: receipt.id,
                                                  file: file.id,
                                              }).url
                                    "
                                    :alt="file.original_name"
                                    class="max-h-96 w-full object-contain"
                                    loading="lazy"
                                />
                            </a>
                        </div>
                    </CardContent>
                </Card>
            </div>

            <form class="flex flex-col gap-5" @submit.prevent="submitConfirm">
                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle class="text-base">Receipt Details</CardTitle>
                    </CardHeader>
                    <CardContent class="grid gap-4 sm:grid-cols-2">
                        <div class="space-y-1.5 sm:col-span-2">
                            <div class="flex items-center justify-between">
                                <Label for="receipt-store">Store</Label>
                                <button
                                    type="button"
                                    class="text-xs font-medium text-primary hover:underline"
                                    @click="createNewStore = !createNewStore"
                                >
                                    {{
                                        createNewStore
                                            ? 'Select existing store'
                                            : '+ Create new store'
                                    }}
                                </button>
                            </div>

                            <Input
                                v-if="createNewStore"
                                id="receipt-store"
                                v-model="form.new_store_name"
                                placeholder="e.g. Kaufland, Lidl, Mega Image"
                            />
                            <select
                                v-else
                                id="receipt-store"
                                v-model="form.store_id"
                                class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                            >
                                <option value="">
                                    Unknown / Unassigned
                                    <template v-if="receipt.store_name_raw">
                                        ({{ receipt.store_name_raw }})
                                    </template>
                                </option>
                                <option
                                    v-for="store in stores"
                                    :key="store.id"
                                    :value="String(store.id)"
                                >
                                    {{ store.name }}
                                </option>
                            </select>
                            <p
                                v-if="
                                    form.errors.store_id ||
                                    form.errors.new_store_name
                                "
                                class="text-xs text-destructive"
                            >
                                {{
                                    form.errors.store_id ||
                                    form.errors.new_store_name
                                }}
                            </p>
                        </div>

                        <div class="space-y-1.5">
                            <Label for="receipt-date">Purchase Date</Label>
                            <Input
                                id="receipt-date"
                                v-model="form.purchased_at"
                                type="date"
                            />
                        </div>

                        <div class="grid grid-cols-2 gap-2">
                            <div class="space-y-1.5">
                                <Label for="receipt-currency">Currency</Label>
                                <Input
                                    id="receipt-currency"
                                    v-model="form.currency"
                                    maxlength="3"
                                    placeholder="RON"
                                />
                            </div>
                            <div class="space-y-1.5">
                                <Label for="receipt-total">Total</Label>
                                <Input
                                    id="receipt-total"
                                    v-model="form.total_amount"
                                    type="number"
                                    step="0.01"
                                    min="0"
                                />
                            </div>
                        </div>

                        <div class="space-y-1.5 sm:col-span-2">
                            <Label for="receipt-notes">Notes</Label>
                            <Input
                                id="receipt-notes"
                                v-model="form.notes"
                                placeholder="Optional notes..."
                            />
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader
                        class="flex flex-row items-center justify-between pb-3"
                    >
                        <CardTitle class="text-base">
                            Line Items ({{ form.lines.length }})
                        </CardTitle>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="addLine"
                        >
                            <Plus />
                            Add line
                        </Button>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-3">
                        <div
                            v-if="form.lines.length === 0"
                            class="rounded-lg border border-dashed py-8 text-center text-sm text-muted-foreground"
                        >
                            No line items yet. Add one manually or wait for OCR.
                        </div>

                        <div
                            v-for="(line, index) in form.lines"
                            :key="line.key"
                            :class="[
                                'flex flex-col gap-3 rounded-lg border p-3',
                                line.is_ignored ? 'bg-muted/40 opacity-65' : '',
                            ]"
                        >
                            <div class="flex flex-wrap items-start gap-2">
                                <div class="min-w-44 flex-1 space-y-1">
                                    <Label
                                        class="text-xs text-muted-foreground"
                                    >
                                        Receipt label
                                    </Label>
                                    <Input
                                        v-model="line.raw_name"
                                        placeholder="LAPTE ZUZU 3.5%"
                                        required
                                    />
                                </div>

                                <div class="min-w-48 flex-1 space-y-1">
                                    <div
                                        class="flex items-center justify-between"
                                    >
                                        <Label
                                            class="text-xs text-muted-foreground"
                                        >
                                            Catalog item
                                        </Label>
                                        <button
                                            type="button"
                                            class="text-xs font-medium text-primary hover:underline"
                                            @click="
                                                toggleCreateCatalogItem(line)
                                            "
                                        >
                                            {{
                                                line.create_catalog_item
                                                    ? 'Pick existing'
                                                    : '+ Create item'
                                            }}
                                        </button>
                                    </div>

                                    <Input
                                        v-if="line.create_catalog_item"
                                        v-model="line.catalog_item_name"
                                        placeholder="New catalog item name"
                                    />
                                    <select
                                        v-else
                                        v-model="line.shopping_item_id"
                                        class="h-9 w-full rounded-md border border-input bg-background px-2.5 text-sm"
                                        @change="onCatalogSelect(line)"
                                    >
                                        <option value="">Unmatched</option>
                                        <option
                                            v-for="item in catalogItems"
                                            :key="item.id"
                                            :value="String(item.id)"
                                        >
                                            {{ item.name }}
                                        </option>
                                    </select>
                                </div>

                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    class="mt-5 shrink-0"
                                    aria-label="Remove line"
                                    @click="removeLine(index)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </div>

                            <div class="grid grid-cols-2 gap-2 sm:grid-cols-6">
                                <div class="space-y-1 sm:col-span-2">
                                    <Label
                                        class="text-xs text-muted-foreground"
                                    >
                                        Category
                                    </Label>
                                    <select
                                        v-model="line.category"
                                        class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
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

                                <div class="space-y-1">
                                    <Label
                                        class="text-xs text-muted-foreground"
                                    >
                                        Qty
                                    </Label>
                                    <Input
                                        v-model="line.quantity"
                                        type="number"
                                        step="0.001"
                                        min="0.001"
                                    />
                                </div>

                                <div class="space-y-1">
                                    <Label
                                        class="text-xs text-muted-foreground"
                                    >
                                        Unit
                                    </Label>
                                    <Input
                                        v-model="line.unit"
                                        placeholder="buc, kg"
                                    />
                                </div>

                                <div class="space-y-1">
                                    <Label
                                        class="text-xs text-muted-foreground"
                                    >
                                        Unit price
                                    </Label>
                                    <Input
                                        v-model="line.unit_price"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                    />
                                </div>

                                <div class="space-y-1">
                                    <Label
                                        class="text-xs text-muted-foreground"
                                    >
                                        Line total
                                    </Label>
                                    <Input
                                        v-model="line.line_total"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                    />
                                </div>
                            </div>

                            <div
                                class="flex flex-wrap items-center justify-between gap-2"
                            >
                                <label
                                    class="flex items-center gap-2 text-xs text-muted-foreground"
                                >
                                    <input
                                        v-model="line.is_ignored"
                                        type="checkbox"
                                        class="size-3.5 rounded border-input"
                                    />
                                    Ignore line (e.g. deposit, bag, discount)
                                </label>

                                <span
                                    v-if="line.create_catalog_item"
                                    class="text-xs text-primary"
                                >
                                    Will create new catalog item &amp; learn
                                    alias
                                </span>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                <div
                    class="flex flex-wrap items-center justify-between gap-3 rounded-lg border bg-card p-4"
                >
                    <p class="text-sm text-muted-foreground">
                        <template v-if="receipt.status === 'confirmed'">
                            Confirmed
                            <span v-if="receipt.confirmed_by">
                                by {{ receipt.confirmed_by }}
                            </span>
                            . Editing updates price history and aliases.
                        </template>
                        <template v-else-if="matchingActiveListCount > 0">
                            Confirming will auto-check
                            <strong>{{ matchingActiveListCount }}</strong>
                            matching
                            {{
                                matchingActiveListCount === 1 ? 'item' : 'items'
                            }}
                            on your active shopping list.
                        </template>
                        <template v-else>
                            Confirming saves learned aliases and records price
                            history.
                        </template>
                    </p>

                    <Button type="submit" :disabled="form.processing">
                        <Loader2 v-if="form.processing" class="animate-spin" />
                        <CheckCircle2 v-else />
                        {{
                            receipt.status === 'confirmed'
                                ? 'Save changes'
                                : 'Confirm receipt'
                        }}
                    </Button>
                </div>
            </form>
        </div>

        <details
            v-if="receipt.ocr_text"
            class="group rounded-lg border bg-card text-card-foreground"
        >
            <summary
                class="flex cursor-pointer list-none items-center justify-between gap-3 px-4 py-3 text-sm font-medium select-none [&::-webkit-details-marker]:hidden"
            >
                <span class="flex items-center gap-2">
                    <FileText class="size-4 text-muted-foreground" />
                    Raw OCR text
                </span>
                <span
                    class="flex items-center gap-3 text-xs font-normal text-muted-foreground"
                >
                    <span v-if="receipt.ocr_model || receipt.extractor_model">
                        <template v-if="receipt.ocr_model">
                            OCR: {{ receipt.ocr_model }}
                        </template>
                        <template
                            v-if="receipt.ocr_model && receipt.extractor_model"
                        >
                            ·
                        </template>
                        <template v-if="receipt.extractor_model">
                            Extractor: {{ receipt.extractor_model }}
                        </template>
                    </span>
                    <ChevronDown
                        class="size-4 transition-transform group-open:rotate-180"
                    />
                </span>
            </summary>
            <div class="border-t px-4 py-3">
                <pre
                    class="max-h-96 overflow-auto rounded-md bg-muted/50 p-3 font-mono text-xs break-words whitespace-pre-wrap"
                    >{{ receipt.ocr_text }}</pre>
            </div>
        </details>

        <Dialog
            :open="deleteDialogOpen"
            @update:open="(open) => (deleteDialogOpen = open)"
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Delete receipt?</DialogTitle>
                    <DialogDescription>
                        This permanently deletes the receipt, its uploaded
                        photos, and its line items.
                    </DialogDescription>
                </DialogHeader>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="deleteDialogOpen = false"
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        @click="deleteReceipt"
                    >
                        Delete receipt
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    </ShoppingPageLayout>
</template>
