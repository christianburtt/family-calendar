<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import {
    AlertCircle,
    Calendar,
    Check,
    Loader2,
    Plus,
    RefreshCw,
    Route,
} from '@lucide/vue';
import { ref, watch } from 'vue';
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
import { acceptBulk, planTrips } from '@/routes/shopping/suggestions';
import type { ShoppingPlannedStoreRun } from '@/types';

type Props = {
    open: boolean;
    calendarId: number;
};

const props = defineProps<Props>();

const emit = defineEmits<{
    'update:open': [value: boolean];
}>();

const runs = ref<ShoppingPlannedStoreRun[]>([]);
const planCalendarId = ref<number | null>(null);
const error = ref<string | null>(null);
const acceptError = ref<string | null>(null);
const addingRunKey = ref<string | null>(null);
const addedRunKeys = ref<Set<string>>(new Set());
let requestSeq = 0;

const http = useHttp<{ calendar_id: number }>({
    calendar_id: props.calendarId,
});

function runKey(run: ShoppingPlannedStoreRun, index: number): string {
    return `${run.store_id ?? 'any'}-${index}`;
}

function resetPlanState(): void {
    runs.value = [];
    planCalendarId.value = null;
    error.value = null;
    acceptError.value = null;
    addingRunKey.value = null;
    addedRunKeys.value = new Set();
}

async function fetchPlan(): Promise<void> {
    const seq = ++requestSeq;
    const requestedCalendarId = props.calendarId;
    error.value = null;
    acceptError.value = null;
    addedRunKeys.value = new Set();
    http.calendar_id = requestedCalendarId;

    try {
        const response = (await http.post(planTrips().url)) as {
            runs: ShoppingPlannedStoreRun[];
            calendar_id: number;
        };

        if (
            seq !== requestSeq ||
            requestedCalendarId !== props.calendarId ||
            !props.open
        ) {
            return;
        }

        if (response.calendar_id !== props.calendarId) {
            resetPlanState();
            return;
        }

        runs.value = response.runs;
        planCalendarId.value = response.calendar_id;
    } catch {
        if (
            seq !== requestSeq ||
            requestedCalendarId !== props.calendarId ||
            !props.open
        ) {
            return;
        }

        error.value = 'Could not generate store runs right now.';
    }
}

watch(
    () => props.open,
    (isOpen) => {
        if (isOpen) {
            fetchPlan();
        } else {
            requestSeq++;
        }
    },
);

watch(
    () => props.calendarId,
    () => {
        requestSeq++;
        resetPlanState();
        if (props.open) {
            emit('update:open', false);
        }
    },
);

function addTripToList(run: ShoppingPlannedStoreRun, index: number): void {
    const targetCalendarId = planCalendarId.value;
    if (targetCalendarId === null || targetCalendarId !== props.calendarId) {
        return;
    }

    const allItemIds = run.items.map((item) => item.shopping_item_id);
    if (allItemIds.length === 0) {
        return;
    }

    const batches: number[][] = [];
    for (let i = 0; i < allItemIds.length; i += 100) {
        batches.push(allItemIds.slice(i, i + 100));
    }

    const key = runKey(run, index);
    addingRunKey.value = key;
    acceptError.value = null;

    const submitBatch = (batchIndex: number): void => {
        if (batchIndex >= batches.length) {
            addedRunKeys.value = new Set([...addedRunKeys.value, key]);
            addingRunKey.value = null;
            return;
        }

        router.post(
            acceptBulk().url,
            {
                calendar_id: targetCalendarId,
                store_id: run.store_id,
                item_ids: batches[batchIndex],
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    submitBatch(batchIndex + 1);
                },
                onError: (errors) => {
                    acceptError.value =
                        Object.values(errors)[0] ??
                        'Could not add this store run to the shopping list.';
                    addingRunKey.value = null;
                },
            },
        );
    };

    submitBatch(0);
}
</script>

<template>
    <Dialog :open="open" @update:open="(value) => emit('update:open', value)">
        <DialogContent class="max-h-[85vh] overflow-y-auto sm:max-w-xl">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <Route class="size-5 text-primary" />
                    Plan store runs
                </DialogTitle>
                <DialogDescription>
                    Group due items into smart store trips based on preferred
                    stores and recent prices.
                </DialogDescription>
            </DialogHeader>

            <div
                v-if="http.processing"
                class="flex flex-col items-center justify-center gap-3 py-10 text-center"
            >
                <Loader2 class="size-7 animate-spin text-primary" />
                <p class="text-sm text-muted-foreground">
                    Planning your store runs...
                </p>
            </div>

            <div
                v-else-if="error"
                class="flex flex-col items-center justify-center gap-3 rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-8 text-center"
            >
                <AlertCircle class="size-7 text-destructive" />
                <p class="text-sm text-destructive">{{ error }}</p>
                <Button variant="outline" size="sm" @click="fetchPlan">
                    <RefreshCw class="size-3.5" />
                    Try again
                </Button>
            </div>

            <div
                v-else-if="runs.length === 0"
                class="rounded-lg border border-dashed py-10 text-center text-sm text-muted-foreground"
            >
                No store runs needed right now — there are no due items to
                group.
            </div>

            <div v-else class="flex flex-col gap-3">
                <p
                    v-if="acceptError"
                    class="rounded-md border border-destructive/30 bg-destructive/5 px-3 py-2 text-xs text-destructive"
                >
                    {{ acceptError }}
                </p>

                <div
                    v-for="(run, index) in runs"
                    :key="runKey(run, index)"
                    class="flex flex-col gap-3 rounded-lg border bg-card p-4"
                >
                    <div
                        class="flex flex-wrap items-start justify-between gap-2"
                    >
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="size-2.5 shrink-0 rounded-full"
                                    :style="{
                                        backgroundColor:
                                            run.store_color ?? '#64748b',
                                    }"
                                />
                                <h3 class="font-semibold">
                                    {{ run.store_name }}
                                </h3>
                                <Badge variant="secondary" class="text-xs">
                                    <Calendar class="size-3" />
                                    {{ run.suggested_day }}
                                </Badge>
                            </div>
                            <p class="text-xs text-muted-foreground">
                                {{ run.reason }}
                            </p>
                        </div>

                        <Button
                            size="sm"
                            :variant="
                                addedRunKeys.has(runKey(run, index))
                                    ? 'secondary'
                                    : 'default'
                            "
                            :disabled="
                                addingRunKey === runKey(run, index) ||
                                addedRunKeys.has(runKey(run, index))
                            "
                            @click="addTripToList(run, index)"
                        >
                            <Check
                                v-if="addedRunKeys.has(runKey(run, index))"
                                class="size-3.5"
                            />
                            <Plus v-else class="size-3.5" />
                            {{
                                addedRunKeys.has(runKey(run, index))
                                    ? 'Added'
                                    : 'Add trip to list'
                            }}
                        </Button>
                    </div>

                    <ul class="divide-y rounded-md border bg-muted/30">
                        <li
                            v-for="item in run.items"
                            :key="item.shopping_item_id"
                            class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm"
                        >
                            <span class="font-medium">{{ item.name }}</span>
                            <span
                                v-if="item.note"
                                class="text-xs text-muted-foreground"
                            >
                                {{ item.note }}
                            </span>
                        </li>
                    </ul>
                </div>
            </div>

            <DialogFooter>
                <Button
                    type="button"
                    variant="outline"
                    @click="emit('update:open', false)"
                >
                    Close
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
