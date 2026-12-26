<script setup lang="ts">
import { Head, Link, useForm, usePoll } from '@inertiajs/vue3';
import {
    AlertTriangle,
    Camera,
    FileText,
    Loader2,
    Receipt as ReceiptIcon,
    Trash2,
    Upload,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ShoppingNav from '@/components/shopping/ShoppingNav.vue';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import shoppingRoutes from '@/routes/shopping';
import receiptRoutes from '@/routes/shopping/receipts';
import type { ReceiptStatusValue, ShoppingReceiptSummary } from '@/types';

type Props = {
    calendarId: number;
    receipts: ShoppingReceiptSummary[];
    limits: {
        max_mb: number;
        max_files: number;
        accept: string;
    };
    hasPendingReceipts: boolean;
};

const props = defineProps<Props>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Shopping', href: shoppingRoutes.index() },
            { title: 'Receipts', href: receiptRoutes.index() },
        ],
    },
});

const { start: startPolling, stop: stopPolling } = usePoll(
    5_000,
    { only: ['calendarId', 'receipts', 'hasPendingReceipts'] },
    { autoStart: false },
);

watch(
    () => props.hasPendingReceipts,
    (pending) => {
        if (pending) {
            startPolling();
        } else {
            stopPolling();
        }
    },
    { immediate: true },
);

const cameraInput = ref<HTMLInputElement | null>(null);
const fileInput = ref<HTMLInputElement | null>(null);
const selectedFiles = ref<File[]>([]);
const selectedCalendarId = ref<number | null>(null);
const clientError = ref<string | null>(null);

watch(
    () => props.calendarId,
    (nextId, prevId) => {
        if (nextId !== prevId && selectedFiles.value.length > 0) {
            selectedFiles.value = [];
            selectedCalendarId.value = null;
            if (cameraInput.value) {
                cameraInput.value.value = '';
            }
            if (fileInput.value) {
                fileInput.value.value = '';
            }
            clientError.value =
                'Household changed — please re-select your receipt photos.';
        }
    },
);

const form = useForm<{
    calendar_id: number;
    files: File[];
}>({
    calendar_id: props.calendarId,
    files: [],
});

const totalSelectedSize = computed(() =>
    selectedFiles.value.reduce((sum, file) => sum + file.size, 0),
);

function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    if (bytes < 1024 * 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }
    return `${(bytes / (1024 * 1024)).toFixed(2)} MB`;
}

function addFiles(fileList: FileList | null): void {
    if (!fileList || fileList.length === 0) {
        return;
    }

    clientError.value = null;
    const maxBytes = props.limits.max_mb * 1024 * 1024;
    const next = [...selectedFiles.value];

    for (const file of Array.from(fileList)) {
        if (next.length >= props.limits.max_files) {
            clientError.value = `You can attach up to ${props.limits.max_files} files per receipt.`;
            break;
        }

        if (file.size > maxBytes) {
            clientError.value = `${file.name} exceeds the ${props.limits.max_mb} MB limit.`;
            continue;
        }

        next.push(file);
    }

    if (selectedFiles.value.length === 0 && next.length > 0) {
        selectedCalendarId.value = props.calendarId;
    }
    selectedFiles.value = next;
}

function onCameraSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    addFiles(input.files);
    input.value = '';
}

function onFilesSelected(event: Event): void {
    const input = event.target as HTMLInputElement;
    addFiles(input.files);
    input.value = '';
}

function removeSelectedFile(index: number): void {
    selectedFiles.value = selectedFiles.value.filter((_, i) => i !== index);
    if (selectedFiles.value.length === 0) {
        selectedCalendarId.value = null;
    }
    clientError.value = null;
}

function submitUpload(): void {
    if (selectedFiles.value.length === 0) {
        return;
    }

    form.calendar_id = selectedCalendarId.value ?? props.calendarId;
    form.files = selectedFiles.value;

    form.post(receiptRoutes.store().url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            selectedFiles.value = [];
            selectedCalendarId.value = null;
            clientError.value = null;
            form.reset('files');
        },
    });
}

function statusLabel(status: ReceiptStatusValue): string {
    switch (status) {
        case 'pending':
            return 'Pending';
        case 'processing':
            return 'Processing';
        case 'review':
            return 'Needs review';
        case 'confirmed':
            return 'Confirmed';
        case 'failed':
            return 'Failed';
    }
}

function statusVariant(
    status: ReceiptStatusValue,
): 'default' | 'secondary' | 'destructive' | 'outline' {
    switch (status) {
        case 'confirmed':
            return 'default';
        case 'review':
            return 'secondary';
        case 'failed':
            return 'destructive';
        default:
            return 'outline';
    }
}

function formatDate(dateString: string | null): string {
    if (!dateString) {
        return 'Date unknown';
    }

    const parsed = new Date(dateString);
    if (Number.isNaN(parsed.getTime())) {
        return dateString;
    }

    return parsed.toLocaleDateString(undefined, {
        year: 'numeric',
        month: 'short',
        day: 'numeric',
    });
}
</script>

<template>
    <Head title="Shopping Receipts" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="space-y-1">
                <h1 class="text-xl font-semibold tracking-tight">Receipts</h1>
                <p class="text-sm text-muted-foreground">
                    Snap or upload supermarket receipts to match items, check
                    off your list, and track prices.
                </p>
            </div>

            <ShoppingNav active="receipts" />
        </div>

        <Card>
            <CardHeader class="pb-3">
                <CardTitle class="text-base">Scan Receipt</CardTitle>
            </CardHeader>
            <CardContent class="flex flex-col gap-4">
                <div class="flex flex-wrap gap-2">
                    <input
                        ref="cameraInput"
                        type="file"
                        accept="image/*"
                        capture="environment"
                        class="sr-only"
                        @change="onCameraSelected"
                    />
                    <input
                        ref="fileInput"
                        type="file"
                        :accept="limits.accept"
                        multiple
                        class="sr-only"
                        @change="onFilesSelected"
                    />

                    <Button
                        type="button"
                        class="flex-1 sm:flex-initial"
                        :disabled="
                            form.processing ||
                            selectedFiles.length >= limits.max_files
                        "
                        @click="cameraInput?.click()"
                    >
                        <Camera />
                        Take photo
                    </Button>

                    <Button
                        type="button"
                        variant="outline"
                        class="flex-1 sm:flex-initial"
                        :disabled="
                            form.processing ||
                            selectedFiles.length >= limits.max_files
                        "
                        @click="fileInput?.click()"
                    >
                        <Upload />
                        Choose photos / PDF
                    </Button>
                </div>

                <p class="text-xs text-muted-foreground">
                    Up to {{ limits.max_files }} files per receipt (max
                    {{ limits.max_mb }} MB each). Long receipts can be split
                    across multiple photos.
                </p>

                <Alert v-if="clientError" variant="destructive">
                    <AlertTriangle class="size-4" />
                    <AlertTitle>Upload limit</AlertTitle>
                    <AlertDescription>{{ clientError }}</AlertDescription>
                </Alert>

                <Alert v-if="form.errors.files" variant="destructive">
                    <AlertTriangle class="size-4" />
                    <AlertTitle>Upload error</AlertTitle>
                    <AlertDescription>{{ form.errors.files }}</AlertDescription>
                </Alert>

                <div
                    v-if="selectedFiles.length > 0"
                    class="flex flex-col gap-2 rounded-lg border bg-muted/30 p-3"
                >
                    <div
                        class="flex items-center justify-between text-xs text-muted-foreground"
                    >
                        <span>
                            {{ selectedFiles.length }} / {{ limits.max_files }}
                            selected
                        </span>
                        <span>Total: {{ formatBytes(totalSelectedSize) }}</span>
                    </div>

                    <ul class="divide-y rounded-md border bg-background">
                        <li
                            v-for="(file, index) in selectedFiles"
                            :key="`${file.name}-${index}`"
                            class="flex items-center justify-between gap-2 px-3 py-2 text-sm"
                        >
                            <div class="flex min-w-0 items-center gap-2">
                                <FileText
                                    class="size-4 shrink-0 text-muted-foreground"
                                />
                                <span class="truncate font-medium">
                                    {{ file.name }}
                                </span>
                                <span
                                    class="shrink-0 text-xs text-muted-foreground"
                                >
                                    {{ formatBytes(file.size) }}
                                </span>
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                class="size-7 shrink-0"
                                aria-label="Remove file"
                                @click="removeSelectedFile(index)"
                            >
                                <Trash2 class="size-3.5" />
                            </Button>
                        </li>
                    </ul>

                    <div class="flex justify-end pt-1">
                        <Button
                            type="button"
                            :disabled="form.processing"
                            @click="submitUpload"
                        >
                            <Loader2
                                v-if="form.processing"
                                class="animate-spin"
                            />
                            <Upload v-else />
                            {{
                                form.processing
                                    ? 'Uploading...'
                                    : 'Upload & read receipt'
                            }}
                        </Button>
                    </div>
                </div>
            </CardContent>
        </Card>

        <div
            v-if="receipts.length === 0"
            class="flex flex-col items-center gap-2 rounded-lg border border-dashed py-12 text-center text-sm text-muted-foreground"
        >
            <ReceiptIcon class="size-8 opacity-40" />
            <p>No receipts uploaded yet.</p>
        </div>

        <div v-else class="divide-y rounded-lg border bg-card">
            <Link
                v-for="receipt in receipts"
                :key="receipt.id"
                :href="receiptRoutes.show(receipt.id)"
                class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 transition-colors hover:bg-accent/50"
            >
                <div class="min-w-0 flex-1 space-y-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            v-if="receipt.store"
                            class="size-2.5 shrink-0 rounded-full"
                            :style="{ backgroundColor: receipt.store.color }"
                        />
                        <span class="font-medium">
                            {{
                                receipt.store?.name ??
                                receipt.store_name_raw ??
                                'Unknown store'
                            }}
                        </span>
                        <Badge :variant="statusVariant(receipt.status)">
                            <Loader2
                                v-if="
                                    receipt.status === 'pending' ||
                                    receipt.status === 'processing'
                                "
                                class="mr-1 size-3 animate-spin"
                            />
                            {{ statusLabel(receipt.status) }}
                        </Badge>
                        <Badge
                            v-if="receipt.is_duplicate"
                            variant="outline"
                            class="border-amber-500/50 text-amber-700 dark:text-amber-400"
                        >
                            Possible duplicate
                        </Badge>
                    </div>
                    <p class="text-xs text-muted-foreground">
                        {{
                            formatDate(
                                receipt.purchased_at ?? receipt.created_at,
                            )
                        }}
                        · {{ receipt.files_count }}
                        {{ receipt.files_count === 1 ? 'file' : 'files' }}
                        <span v-if="receipt.lines_count > 0">
                            · {{ receipt.lines_count }}
                            {{ receipt.lines_count === 1 ? 'line' : 'lines' }}
                        </span>
                        <span v-if="receipt.uploaded_by">
                            · by {{ receipt.uploaded_by }}
                        </span>
                    </p>
                </div>

                <div class="text-right">
                    <p class="font-semibold tabular-nums">
                        <template v-if="receipt.total_amount !== null">
                            {{ receipt.total_amount.toFixed(2) }}
                            {{ receipt.currency }}
                        </template>
                        <span v-else class="text-muted-foreground">—</span>
                    </p>
                </div>
            </Link>
        </div>
    </div>
</template>
