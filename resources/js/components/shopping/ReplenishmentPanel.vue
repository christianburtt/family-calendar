<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { ChevronDown, Clock, Plus, Route, Sparkles } from '@lucide/vue';
import { ref } from 'vue';
import TripPlannerDialog from '@/components/shopping/TripPlannerDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { accept, acceptBulk, snooze } from '@/routes/shopping/suggestions';
import type { ShoppingCadenceSuggestion } from '@/types';

type Props = {
    calendarId: number;
    suggestions: ShoppingCadenceSuggestion[];
};

const props = defineProps<Props>();

const expanded = ref(true);
const plannerOpen = ref(false);
const busyItemId = ref<number | null>(null);
const bulkProcessing = ref(false);
const bulkError = ref<string | null>(null);

const SNOOZE_OPTIONS = [3, 7, 14] as const;

function isOverdue(suggestion: ShoppingCadenceSuggestion): boolean {
    return suggestion.days_until_due !== null && suggestion.days_until_due < 0;
}

function urgencyLabel(suggestion: ShoppingCadenceSuggestion): string {
    if (suggestion.days_until_due === 0) {
        return 'Due today';
    }

    if (isOverdue(suggestion)) {
        const days = Math.abs(suggestion.days_until_due!);
        return `Overdue ${days}d`;
    }

    if (suggestion.days_until_due !== null) {
        return `Due in ${suggestion.days_until_due}d`;
    }

    return 'Due soon';
}

function acceptOne(suggestion: ShoppingCadenceSuggestion): void {
    busyItemId.value = suggestion.shopping_item_id;
    router.post(
        accept(suggestion.shopping_item_id).url,
        { calendar_id: props.calendarId },
        {
            preserveScroll: true,
            onFinish: () => {
                busyItemId.value = null;
            },
        },
    );
}

function snoozeOne(suggestion: ShoppingCadenceSuggestion, days: number): void {
    busyItemId.value = suggestion.shopping_item_id;
    router.post(
        snooze(suggestion.shopping_item_id).url,
        {
            calendar_id: props.calendarId,
            days,
        },
        {
            preserveScroll: true,
            onFinish: () => {
                busyItemId.value = null;
            },
        },
    );
}

function addAllDue(): void {
    if (props.suggestions.length === 0) {
        return;
    }

    const allItemIds = props.suggestions.map((s) => s.shopping_item_id);
    const batches: number[][] = [];
    for (let i = 0; i < allItemIds.length; i += 100) {
        batches.push(allItemIds.slice(i, i + 100));
    }

    bulkProcessing.value = true;
    bulkError.value = null;

    const submitBatch = (batchIndex: number): void => {
        if (batchIndex >= batches.length) {
            bulkProcessing.value = false;
            return;
        }

        router.post(
            acceptBulk().url,
            {
                calendar_id: props.calendarId,
                item_ids: batches[batchIndex],
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    submitBatch(batchIndex + 1);
                },
                onError: (errors) => {
                    bulkError.value =
                        Object.values(errors)[0] ??
                        'Could not add due items to the shopping list.';
                    bulkProcessing.value = false;
                },
            },
        );
    };

    submitBatch(0);
}
</script>

<template>
    <div v-if="suggestions.length > 0">
        <section class="rounded-lg border bg-card">
            <div
                class="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5"
            >
                <button
                    type="button"
                    class="flex items-center gap-2 text-left text-sm font-semibold hover:text-primary"
                    @click="expanded = !expanded"
                >
                    <ChevronDown
                        class="size-4 text-muted-foreground transition-transform"
                        :class="{ '-rotate-90': !expanded }"
                    />
                    <Sparkles class="size-4 text-amber-500" />
                    <span>Running low</span>
                    <Badge variant="secondary">
                        {{ suggestions.length }}
                    </Badge>
                </button>

                <div class="flex flex-wrap items-center gap-1.5">
                    <Button
                        size="sm"
                        variant="outline"
                        @click="plannerOpen = true"
                    >
                        <Route class="size-3.5" />
                        Plan store runs
                    </Button>
                    <Button
                        size="sm"
                        :disabled="bulkProcessing"
                        @click="addAllDue"
                    >
                        <Plus class="size-3.5" />
                        Add all due
                    </Button>
                </div>
            </div>

            <p
                v-if="bulkError && expanded"
                class="border-t px-3 py-2 text-xs text-destructive"
            >
                {{ bulkError }}
            </p>

            <div v-if="expanded" class="divide-y border-t">
                <div
                    v-for="suggestion in suggestions"
                    :key="suggestion.shopping_item_id"
                    class="flex flex-wrap items-center justify-between gap-3 px-3 py-2.5"
                >
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="font-medium">
                                {{ suggestion.name }}
                            </span>
                            <Badge
                                :variant="
                                    isOverdue(suggestion)
                                        ? 'destructive'
                                        : 'secondary'
                                "
                            >
                                {{ urgencyLabel(suggestion) }}
                            </Badge>
                            <Badge
                                v-if="suggestion.recommended_store_name"
                                variant="outline"
                                class="text-xs"
                            >
                                <span
                                    v-if="suggestion.recommended_store_color"
                                    class="size-1.5 rounded-full"
                                    :style="{
                                        backgroundColor:
                                            suggestion.recommended_store_color,
                                    }"
                                />
                                {{ suggestion.recommended_store_name }}
                            </Badge>
                            <span
                                v-if="suggestion.best_price !== null"
                                class="text-xs text-muted-foreground"
                            >
                                Best: {{ suggestion.best_price.toFixed(2) }}
                                {{ suggestion.currency ?? '' }}
                                <template
                                    v-if="suggestion.best_price_store_name"
                                >
                                    @ {{ suggestion.best_price_store_name }}
                                </template>
                            </span>
                        </div>
                        <p class="text-xs text-muted-foreground">
                            {{ suggestion.reason }}
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-1.5">
                        <div
                            class="flex items-center gap-0.5 rounded-md border bg-muted/40 px-1.5 py-0.5"
                        >
                            <Clock
                                class="mr-0.5 size-3 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <button
                                v-for="days in SNOOZE_OPTIONS"
                                :key="days"
                                type="button"
                                class="rounded px-1.5 py-0.5 text-xs text-muted-foreground transition hover:bg-background hover:text-foreground disabled:opacity-50"
                                :disabled="
                                    busyItemId === suggestion.shopping_item_id
                                "
                                :aria-label="`Snooze ${suggestion.name} for ${days} days`"
                                @click="snoozeOne(suggestion, days)"
                            >
                                {{ days }}d
                            </button>
                        </div>

                        <Button
                            size="sm"
                            variant="secondary"
                            :disabled="
                                busyItemId === suggestion.shopping_item_id
                            "
                            @click="acceptOne(suggestion)"
                        >
                            <Plus class="size-3.5" />
                            Add
                        </Button>
                    </div>
                </div>
            </div>
        </section>

        <TripPlannerDialog
            v-model:open="plannerOpen"
            :calendar-id="calendarId"
        />
    </div>
</template>
