<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Award, Clock, ExternalLink, Search, TrendingDown } from '@lucide/vue';
import { computed, ref } from 'vue';
import ShoppingNav from '@/components/shopping/ShoppingNav.vue';
import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import shoppingRoutes from '@/routes/shopping';
import insightsRoutes from '@/routes/shopping/insights';
import receiptRoutes from '@/routes/shopping/receipts';
import type {
    ShoppingInsightsItemSummary,
    ShoppingItemPriceHistory,
    ShoppingMonthlySpend,
} from '@/types';

type Props = {
    monthlySpend: Record<string, ShoppingMonthlySpend[]>;
    items: ShoppingInsightsItemSummary[];
    selectedItem: ShoppingInsightsItemSummary | null;
    itemHistory: ShoppingItemPriceHistory | null;
    defaultCurrency: string;
};

const props = defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Shopping', href: shoppingRoutes.index() },
            { title: 'Spend & Prices', href: insightsRoutes.index() },
        ],
    },
});

const itemSearch = ref('');

function foldText(value: string): string {
    return value
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}

const filteredItems = computed(() => {
    const query = foldText(itemSearch.value);
    if (query === '') {
        return props.items;
    }

    return props.items.filter((item) => foldText(item.name).includes(query));
});

const currencies = computed(() => Object.keys(props.monthlySpend));

function formatMonth(monthKey: string): string {
    const [year, month] = monthKey.split('-').map(Number);
    if (!year || !month) {
        return monthKey;
    }

    return new Date(year, month - 1, 1).toLocaleDateString(undefined, {
        year: 'numeric',
        month: 'long',
    });
}

function selectItem(itemId: number): void {
    router.get(
        insightsRoutes.index({ query: { item: itemId } }).url,
        {},
        {
            only: ['selectedItem', 'itemHistory'],
            preserveState: true,
            preserveScroll: true,
        },
    );
}
</script>

<template>
    <Head title="Shopping Spend & Price History" />

    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-1">
                <h1 class="text-xl font-semibold tracking-tight">
                    Spend &amp; Price History
                </h1>
                <p class="text-sm text-muted-foreground">
                    Monthly household spend by store and per-item price trends
                    from confirmed receipts.
                </p>
            </div>

            <ShoppingNav active="insights" />
        </div>

        <section class="flex flex-col gap-4">
            <h2 class="text-base font-semibold">Monthly Spend</h2>

            <div
                v-if="currencies.length === 0"
                class="rounded-lg border border-dashed py-10 text-center text-sm text-muted-foreground"
            >
                No confirmed receipts yet. Confirm a receipt to see monthly
                spend by store.
            </div>

            <div
                v-for="currency in currencies"
                :key="currency"
                class="flex flex-col gap-3"
            >
                <div class="flex items-center gap-2">
                    <Badge variant="outline">{{ currency }}</Badge>
                </div>

                <div class="grid gap-4 md:grid-cols-2">
                    <Card
                        v-for="monthData in monthlySpend[currency]"
                        :key="`${currency}-${monthData.month}`"
                    >
                        <CardHeader
                            class="flex flex-row items-center justify-between pb-2"
                        >
                            <CardTitle class="text-base">
                                {{ formatMonth(monthData.month) }}
                            </CardTitle>
                            <div class="text-right">
                                <p class="font-semibold tabular-nums">
                                    {{ monthData.total.toFixed(2) }}
                                    {{ currency }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{ monthData.receipt_count }}
                                    {{
                                        monthData.receipt_count === 1
                                            ? 'receipt'
                                            : 'receipts'
                                    }}
                                </p>
                            </div>
                        </CardHeader>
                        <CardContent class="flex flex-col gap-2">
                            <div
                                v-for="store in monthData.stores"
                                :key="`${monthData.month}-${store.id ?? store.name}`"
                                class="flex items-center justify-between gap-2 text-sm"
                            >
                                <div class="flex min-w-0 items-center gap-2">
                                    <span
                                        class="size-2.5 shrink-0 rounded-full"
                                        :style="{
                                            backgroundColor:
                                                store.color ?? '#94a3b8',
                                        }"
                                    />
                                    <span class="truncate font-medium">
                                        {{ store.name }}
                                    </span>
                                    <span class="text-xs text-muted-foreground">
                                        ({{ store.receipt_count }})
                                    </span>
                                </div>
                                <span class="shrink-0 tabular-nums">
                                    {{ store.total.toFixed(2) }} {{ currency }}
                                </span>
                            </div>
                        </CardContent>
                    </Card>
                </div>
            </div>
        </section>

        <section class="flex flex-col gap-4">
            <h2 class="text-base font-semibold">Item Price History</h2>

            <div
                class="grid gap-4 md:grid-cols-[minmax(0,280px)_minmax(0,1fr)]"
            >
                <Card>
                    <CardHeader class="pb-3">
                        <div class="relative">
                            <Search
                                class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            />
                            <Input
                                v-model="itemSearch"
                                type="search"
                                placeholder="Search catalog items..."
                                class="pl-9"
                            />
                        </div>
                    </CardHeader>
                    <CardContent class="max-h-96 divide-y overflow-y-auto p-0">
                        <div
                            v-if="filteredItems.length === 0"
                            class="px-4 py-8 text-center text-sm text-muted-foreground"
                        >
                            No matching items.
                        </div>
                        <button
                            v-for="item in filteredItems"
                            :key="item.id"
                            type="button"
                            :class="[
                                'flex w-full items-center justify-between gap-2 px-4 py-2.5 text-left text-sm transition-colors hover:bg-accent/60',
                                selectedItem?.id === item.id
                                    ? 'bg-accent font-medium'
                                    : '',
                            ]"
                            @click="selectItem(item.id)"
                        >
                            <span class="truncate">{{ item.name }}</span>
                            <span
                                v-if="item.price_summary"
                                class="shrink-0 text-xs text-muted-foreground tabular-nums"
                            >
                                {{ item.price_summary.best_price.toFixed(2) }}
                                {{ item.price_summary.currency }}
                            </span>
                        </button>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader class="pb-3">
                        <CardTitle class="text-base">
                            {{
                                selectedItem
                                    ? selectedItem.name
                                    : 'Select an item to inspect prices'
                            }}
                        </CardTitle>
                    </CardHeader>
                    <CardContent class="flex flex-col gap-4">
                        <div
                            v-if="!selectedItem || !itemHistory"
                            class="flex flex-col items-center gap-2 py-10 text-center text-sm text-muted-foreground"
                        >
                            <TrendingDown class="size-7 opacity-40" />
                            <p>
                                Pick any catalog item on the left to compare
                                prices across stores.
                            </p>
                        </div>

                        <template v-else>
                            <div class="grid gap-3 sm:grid-cols-2">
                                <div
                                    class="rounded-lg border bg-emerald-500/5 p-3"
                                >
                                    <div
                                        class="flex items-center gap-1.5 text-xs font-medium text-emerald-700 dark:text-emerald-400"
                                    >
                                        <Award class="size-3.5" />
                                        Best price
                                    </div>
                                    <p
                                        v-if="itemHistory.best_price"
                                        class="mt-1 text-lg font-semibold tabular-nums"
                                    >
                                        {{
                                            itemHistory.best_price.price.toFixed(
                                                2,
                                            )
                                        }}
                                        {{ itemHistory.best_price.currency }}
                                        <span
                                            v-if="itemHistory.best_price.unit"
                                            class="text-xs font-normal text-muted-foreground"
                                        >
                                            / {{ itemHistory.best_price.unit }}
                                        </span>
                                    </p>
                                    <p
                                        v-if="itemHistory.best_price"
                                        class="text-xs text-muted-foreground"
                                    >
                                        {{
                                            itemHistory.best_price.store_name ??
                                            'Unknown store'
                                        }}
                                        <span
                                            v-if="itemHistory.best_price.date"
                                        >
                                            · {{ itemHistory.best_price.date }}
                                        </span>
                                    </p>
                                    <p
                                        v-else
                                        class="mt-1 text-sm text-muted-foreground"
                                    >
                                        No price data yet
                                    </p>
                                </div>

                                <div class="rounded-lg border p-3">
                                    <div
                                        class="flex items-center gap-1.5 text-xs font-medium text-muted-foreground"
                                    >
                                        <Clock class="size-3.5" />
                                        Last price
                                    </div>
                                    <p
                                        v-if="itemHistory.last_price"
                                        class="mt-1 text-lg font-semibold tabular-nums"
                                    >
                                        {{
                                            itemHistory.last_price.price.toFixed(
                                                2,
                                            )
                                        }}
                                        {{ itemHistory.last_price.currency }}
                                        <span
                                            v-if="itemHistory.last_price.unit"
                                            class="text-xs font-normal text-muted-foreground"
                                        >
                                            / {{ itemHistory.last_price.unit }}
                                        </span>
                                    </p>
                                    <p
                                        v-if="itemHistory.last_price"
                                        class="text-xs text-muted-foreground"
                                    >
                                        {{
                                            itemHistory.last_price.store_name ??
                                            'Unknown store'
                                        }}
                                        <span
                                            v-if="itemHistory.last_price.date"
                                        >
                                            · {{ itemHistory.last_price.date }}
                                        </span>
                                    </p>
                                    <p
                                        v-else
                                        class="mt-1 text-sm text-muted-foreground"
                                    >
                                        No price data yet
                                    </p>
                                </div>
                            </div>

                            <div
                                v-if="itemHistory.entries.length === 0"
                                class="rounded-lg border border-dashed py-8 text-center text-sm text-muted-foreground"
                            >
                                No confirmed receipt purchases for this item
                                yet.
                            </div>

                            <div
                                v-else
                                class="overflow-x-auto rounded-lg border"
                            >
                                <table class="w-full text-sm">
                                    <thead
                                        class="border-b bg-muted/40 text-left text-xs text-muted-foreground"
                                    >
                                        <tr>
                                            <th class="px-3 py-2 font-medium">
                                                Date
                                            </th>
                                            <th class="px-3 py-2 font-medium">
                                                Store
                                            </th>
                                            <th
                                                class="px-3 py-2 text-right font-medium"
                                            >
                                                Qty
                                            </th>
                                            <th
                                                class="px-3 py-2 text-right font-medium"
                                            >
                                                Unit price
                                            </th>
                                            <th
                                                class="px-3 py-2 text-right font-medium"
                                            >
                                                Total
                                            </th>
                                            <th class="px-3 py-2" />
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y">
                                        <tr
                                            v-for="entry in itemHistory.entries"
                                            :key="entry.id"
                                        >
                                            <td
                                                class="px-3 py-2 whitespace-nowrap"
                                            >
                                                {{ entry.date ?? '—' }}
                                            </td>
                                            <td class="px-3 py-2">
                                                <div
                                                    class="flex items-center gap-1.5"
                                                >
                                                    <span
                                                        v-if="
                                                            entry.store?.color
                                                        "
                                                        class="size-2 shrink-0 rounded-full"
                                                        :style="{
                                                            backgroundColor:
                                                                entry.store
                                                                    .color,
                                                        }"
                                                    />
                                                    <span>
                                                        {{
                                                            entry.store?.name ??
                                                            'Unknown'
                                                        }}
                                                    </span>
                                                </div>
                                            </td>
                                            <td
                                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                            >
                                                {{ entry.quantity }}
                                                {{ entry.unit ?? '' }}
                                            </td>
                                            <td
                                                class="px-3 py-2 text-right whitespace-nowrap tabular-nums"
                                            >
                                                <template
                                                    v-if="
                                                        entry.unit_price !==
                                                        null
                                                    "
                                                >
                                                    {{
                                                        entry.unit_price.toFixed(
                                                            2,
                                                        )
                                                    }}
                                                    {{ entry.currency }}
                                                </template>
                                                <span
                                                    v-else
                                                    class="text-muted-foreground"
                                                >
                                                    —
                                                </span>
                                            </td>
                                            <td
                                                class="px-3 py-2 text-right font-medium whitespace-nowrap tabular-nums"
                                            >
                                                <template
                                                    v-if="
                                                        entry.line_total !==
                                                        null
                                                    "
                                                >
                                                    {{
                                                        entry.line_total.toFixed(
                                                            2,
                                                        )
                                                    }}
                                                    {{ entry.currency }}
                                                </template>
                                                <span
                                                    v-else
                                                    class="text-muted-foreground"
                                                >
                                                    —
                                                </span>
                                            </td>
                                            <td class="px-3 py-2 text-right">
                                                <Link
                                                    :href="
                                                        receiptRoutes.show(
                                                            entry.receipt_id,
                                                        )
                                                    "
                                                    class="inline-flex items-center gap-1 text-xs text-primary hover:underline"
                                                >
                                                    Receipt
                                                    <ExternalLink
                                                        class="size-3"
                                                    />
                                                </Link>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </template>
                    </CardContent>
                </Card>
            </div>
        </section>
    </div>
</template>
