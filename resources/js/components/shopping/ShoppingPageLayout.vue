<script setup lang="ts">
import ShoppingNav, {
    type ShoppingNavTab,
} from '@/components/shopping/ShoppingNav.vue';

defineProps<{
    active: ShoppingNavTab;
    title?: string;
    description?: string;
}>();
</script>

<template>
    <div class="mx-auto flex w-full max-w-5xl flex-col gap-6 p-4 sm:p-6">
        <div class="border-b pb-4">
            <ShoppingNav :active="active" />
        </div>

        <div class="flex flex-wrap items-start justify-between gap-3">
            <slot name="header">
                <div class="space-y-1">
                    <slot name="title">
                        <h1
                            v-if="title"
                            class="text-xl font-semibold tracking-tight"
                        >
                            {{ title }}
                        </h1>
                    </slot>
                    <p v-if="description" class="text-sm text-muted-foreground">
                        {{ description }}
                    </p>
                </div>
            </slot>

            <div
                v-if="$slots.actions"
                class="flex flex-wrap items-center gap-2"
            >
                <slot name="actions" />
            </div>
        </div>

        <slot />
    </div>
</template>
