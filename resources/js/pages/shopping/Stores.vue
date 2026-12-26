<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { FolderKanban, ListChecks, Pencil, Plus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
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
import storeRoutes from '@/routes/shopping/stores';
import type { ShoppingStoreRecord } from '@/types';

type Props = {
    stores: ShoppingStoreRecord[];
    palette: string[];
};

const props = defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Shopping', href: shoppingRoutes.index() },
            { title: 'Stores', href: storeRoutes.index() },
        ],
    },
});

const dialogOpen = ref(false);
const editingStore = ref<ShoppingStoreRecord | null>(null);

const form = useForm({
    name: '',
    color: props.palette[0] ?? '#2563eb',
    sort_order: '0',
});

function openCreate(): void {
    editingStore.value = null;
    form.name = '';
    form.color = props.palette[0] ?? '#2563eb';
    form.sort_order = String(props.stores.length);
    dialogOpen.value = true;
}

function openEdit(store: ShoppingStoreRecord): void {
    editingStore.value = store;
    form.name = store.name;
    form.color = store.color;
    form.sort_order = String(store.sort_order);
    dialogOpen.value = true;
}

function submitForm(): void {
    const transformed = form.transform((data) => ({
        name: data.name,
        color: data.color,
        sort_order: Number(data.sort_order) || 0,
    }));

    if (editingStore.value) {
        transformed.patch(storeRoutes.update(editingStore.value.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                dialogOpen.value = false;
            },
        });
    } else {
        transformed.post(storeRoutes.store().url, {
            preserveScroll: true,
            onSuccess: () => {
                dialogOpen.value = false;
            },
        });
    }
}

function deleteStore(store: ShoppingStoreRecord): void {
    router.delete(storeRoutes.destroy(store.id).url, {
        preserveScroll: true,
    });
}
</script>

<template>
    <Head title="Shopping Stores" />

    <div class="mx-auto flex w-full max-w-3xl flex-col gap-6 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-1">
                <h1 class="text-xl font-semibold tracking-tight">Stores</h1>
                <p class="text-sm text-muted-foreground">
                    Organise your shopping list by the stores your household
                    visits.
                </p>
            </div>

            <div class="flex items-center gap-2">
                <Button variant="outline" size="sm" as-child>
                    <Link :href="shoppingRoutes.index()">
                        <ListChecks />
                        List
                    </Link>
                </Button>
                <Button variant="outline" size="sm" as-child>
                    <Link :href="catalogRoutes.index()">
                        <FolderKanban />
                        Catalog
                    </Link>
                </Button>
                <Button size="sm" @click="openCreate">
                    <Plus />
                    Add store
                </Button>
            </div>
        </div>

        <div
            v-if="stores.length === 0"
            class="rounded-lg border border-dashed py-12 text-center text-sm text-muted-foreground"
        >
            No stores yet. Add stores like Kaufland, Lidl, or Mega Image.
        </div>

        <div v-else class="divide-y rounded-lg border bg-card">
            <div
                v-for="store in stores"
                :key="store.id"
                class="flex items-center justify-between gap-3 px-4 py-3"
            >
                <div class="flex items-center gap-3">
                    <span
                        class="size-4 shrink-0 rounded-full"
                        :style="{ backgroundColor: store.color }"
                    />
                    <div>
                        <p class="font-medium">{{ store.name }}</p>
                        <p class="text-xs text-muted-foreground">
                            Order {{ store.sort_order }} ·
                            {{ store.preferred_items_count ?? 0 }} catalog items
                            · {{ store.list_entries_count ?? 0 }} list entries
                        </p>
                    </div>
                </div>

                <div class="flex items-center gap-1">
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="`Edit ${store.name}`"
                        @click="openEdit(store)"
                    >
                        <Pencil class="size-4" />
                    </Button>
                    <Button
                        variant="ghost"
                        size="icon"
                        :aria-label="`Delete ${store.name}`"
                        @click="deleteStore(store)"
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
                        {{ editingStore ? 'Edit store' : 'Add store' }}
                    </DialogTitle>
                    <DialogDescription>
                        Choose a name, colour, and display order.
                    </DialogDescription>
                </DialogHeader>

                <form class="flex flex-col gap-4" @submit.prevent="submitForm">
                    <div class="space-y-1.5">
                        <Label for="store-name">Name</Label>
                        <Input
                            id="store-name"
                            v-model="form.name"
                            placeholder="Kaufland"
                            required
                        />
                    </div>

                    <div class="space-y-1.5">
                        <Label>Colour</Label>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="swatch in palette"
                                :key="swatch"
                                type="button"
                                class="size-7 rounded-full border-2 transition"
                                :class="
                                    form.color === swatch
                                        ? 'scale-110 border-foreground'
                                        : 'border-transparent'
                                "
                                :style="{ backgroundColor: swatch }"
                                :aria-label="`Select colour ${swatch}`"
                                @click="form.color = swatch"
                            />
                        </div>
                    </div>

                    <div class="space-y-1.5">
                        <Label for="store-order">Sort order</Label>
                        <Input
                            id="store-order"
                            v-model="form.sort_order"
                            type="number"
                            min="0"
                        />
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
                            {{ editingStore ? 'Save' : 'Create' }}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
