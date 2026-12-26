<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    BarChart3,
    FolderKanban,
    ListChecks,
    Receipt,
    Store as StoreIcon,
} from '@lucide/vue';
import { Button } from '@/components/ui/button';
import shoppingRoutes from '@/routes/shopping';
import catalogRoutes from '@/routes/shopping/catalog';
import insightsRoutes from '@/routes/shopping/insights';
import receiptRoutes from '@/routes/shopping/receipts';
import storeRoutes from '@/routes/shopping/stores';
import type { RouteDefinition } from '@/wayfinder';

export type ShoppingNavTab =
    | 'list'
    | 'catalog'
    | 'stores'
    | 'receipts'
    | 'insights';

defineProps<{
    active: ShoppingNavTab;
}>();

const tabs: {
    key: ShoppingNavTab;
    label: string;
    href: () => RouteDefinition<'get'>;
    icon: typeof ListChecks;
}[] = [
    {
        key: 'list',
        label: 'List',
        href: () => shoppingRoutes.index(),
        icon: ListChecks,
    },
    {
        key: 'catalog',
        label: 'Catalog',
        href: () => catalogRoutes.index(),
        icon: FolderKanban,
    },
    {
        key: 'stores',
        label: 'Stores',
        href: () => storeRoutes.index(),
        icon: StoreIcon,
    },
    {
        key: 'receipts',
        label: 'Receipts',
        href: () => receiptRoutes.index(),
        icon: Receipt,
    },
    {
        key: 'insights',
        label: 'Spend',
        href: () => insightsRoutes.index(),
        icon: BarChart3,
    },
];
</script>

<template>
    <nav
        aria-label="Shopping sections"
        class="flex flex-wrap items-center gap-1.5"
    >
        <Button
            v-for="tab in tabs"
            :key="tab.key"
            :variant="active === tab.key ? 'default' : 'outline'"
            size="sm"
            as-child
        >
            <Link :href="tab.href()">
                <component :is="tab.icon" />
                {{ tab.label }}
            </Link>
        </Button>
    </nav>
</template>
