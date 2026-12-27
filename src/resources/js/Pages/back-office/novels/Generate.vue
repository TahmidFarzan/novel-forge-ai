<script setup>
import Layout from "@/pages/layouts/AuthLayout.vue";

import NovelGenerationForm from "@/components/back-office/novel/NovelGenerationForm.vue";
import NovelDataPanel from "@/components/back-office/novel/NovelDataPanel.vue";
import NovelChapterContentPanel from "@/components/back-office/novel/NovelChapterContentPanel.vue";

import {
    ref,
    computed,
    watch,
    onMounted,
    onBeforeUnmount,
    nextTick,
} from "vue";
import { Head, router } from "@inertiajs/vue3";

import { FontAwesomeIcon } from "@fortawesome/vue-fontawesome";
import { library as FontAwesomeLibrary } from "@fortawesome/fontawesome-svg-core";
import {
    faSpinner,
    faCircleCheck,
    faCircleXmark,
    faCircleExclamation,
    faHourglassHalf,
    faListCheck,
    faPlay,
    faStop,
    faWandMagicSparkles,
} from "@fortawesome/free-solid-svg-icons";

import {
    canAutoGenerate,
    chapterProgress,
    currentGenerationStage,
    generationProgress,
    generationStageLabel,
    generationStages,
    generationStageStatus,
    isGenerationComplete,
    isGenerationFailed,
    isGenerationStopped,
    novelChapters,
    novelStageSectionData,
    novelTabs,
    statuses,
} from "@/composables/useNovel";

FontAwesomeLibrary.add(
    faSpinner,
    faCircleCheck,
    faCircleXmark,
    faCircleExclamation,
    faHourglassHalf,
    faListCheck,
    faPlay,
    faStop,
    faWandMagicSparkles,
);

defineOptions({ layout: Layout });

const createPageTitle = "Novel Generation";
const autoContinueDelaySeconds = 3;
const maxAutoContinueErrors = 3;

const props = defineProps({
    novel: {
        type: Object,
        default: null,
    },
    generationState: {
        type: Object,
        default: null,
    },
    auto: {
        type: Boolean,
        default: false,
    },
});

const isEdit = computed(() => !!props.novel?.slug);

const pageTitle = computed(() => {
    return isEdit.value
        ? `Edit ${props.novel?.title ?? ""}`.trim()
        : "New Novel";
});

const state = computed(() => props.generationState);
const currentStage = computed(() => currentGenerationStage(state.value));
const progressPercent = computed(() => generationProgress(state.value));
const chapters = computed(() => chapterProgress(state.value));
const generationStatus = computed(() => state.value?.status ?? statuses.Pending);
const isComplete = computed(() => isGenerationComplete(state.value));
const isFailed = computed(() => isGenerationFailed(state.value));
const isStopped = computed(() => isGenerationStopped(state.value));
const failedStageLabel = computed(() =>
    generationStageLabel(state.value?.errorStage) ?? currentStage.value.label,
);

const creating = ref(false);
const activeAction = ref(null);
const isGenerating = computed(() => activeAction.value === "generate");
const isStopping = computed(() => activeAction.value === "stop");
const autoContinueRemaining = ref(null);
const consecutiveAutoErrors = ref(0);
const autoPaused = ref(false);
const requestError = ref(null);
const activeTabKey = ref(null);

let autoContinueTimer = null;
let cancelVisit = null;

const shouldAutoContinue = computed(() =>
    isEdit.value &&
    props.auto === true &&
    !autoPaused.value &&
    consecutiveAutoErrors.value < maxAutoContinueErrors &&
    canAutoGenerate(state.value, Boolean(activeAction.value)),
);

const clearAutoContinue = () => {
    clearInterval(autoContinueTimer);
    autoContinueTimer = null;
    autoContinueRemaining.value = null;
};

const syncAutoContinue = () => {
    if (!shouldAutoContinue.value) {
        clearAutoContinue();
        return;
    }

    if (autoContinueTimer !== null) return;

    autoContinueRemaining.value = autoContinueDelaySeconds;
    autoContinueTimer = setInterval(() => {
        autoContinueRemaining.value -= 1;

        if (autoContinueRemaining.value === 0) {
            clearAutoContinue();

            if (shouldAutoContinue.value) runGeneration(true);
        }
    }, 1000);
};

const sendGenerationRequest = (action) => {
    clearAutoContinue();
    requestError.value = null;
    activeAction.value = action;

    const handleRequestError = () => {
        if (action === "generate") consecutiveAutoErrors.value += 1;

        requestError.value = action === "stop"
            ? "The stop request could not be confirmed. Check the current state and try again."
            : "The generation request could not be completed. Please try again.";
    };

    router.patch(route(`back-office.novels.${action}`, { slug: props.novel.slug }), {}, {
        preserveScroll: true,
        preserveState: true,
        onCancelToken: (token) => {
            cancelVisit = () => token.cancel();
        },
        onSuccess: () => {
            if (action === "generate") consecutiveAutoErrors.value = 0;
        },
        onError: handleRequestError,
        onHttpException: () => {
            handleRequestError();
            return false;
        },
        onNetworkError: () => {
            handleRequestError();
            return false;
        },
        onFinish: () => {
            cancelVisit = null;
            activeAction.value = null;
        },
    });
};

const runGeneration = (automatic = false) => {
    if (!isEdit.value || activeAction.value || isComplete.value) return;

    if (!automatic) {
        autoPaused.value = false;
        consecutiveAutoErrors.value = 0;
    }

    sendGenerationRequest("generate");
};

const stopGeneration = () => {
    if (!isEdit.value || activeAction.value || isComplete.value || isStopped.value || isFailed.value) return;

    autoPaused.value = true;
    sendGenerationRequest("stop");
};

const handleCreated = () => {
    creating.value = false;
    consecutiveAutoErrors.value = 0;
};

const handleFinished = () => {
    creating.value = false;
};

const statusBadgeClass = computed(() => ({
    [statuses.Ongoing]: "bg-blue-100 text-blue-700",
    [statuses.Pending]: "bg-amber-100 text-amber-700",
    [statuses.Failed]: "bg-red-100 text-red-700",
    [statuses.Stopped]: "bg-slate-200 text-slate-700",
    [statuses.Complete]: "bg-green-100 text-green-700",
}[generationStatus.value] ?? "bg-gray-100 text-gray-700"));

const stageAppearance = {
    pending: { statusLabel: "Pending", icon: "hourglass-half", className: "border-gray-200 bg-white text-gray-600" },
    inProgress: { statusLabel: "In progress", icon: "hourglass-half", className: "border-blue-300 bg-blue-50 text-blue-800" },
    completed: { statusLabel: "Completed", icon: "circle-check", className: "border-green-300 bg-green-50 text-green-800" },
    failed: { statusLabel: "Failed", icon: "circle-xmark", className: "border-red-300 bg-red-50 text-red-800" },
    stopped: { statusLabel: "Stopped", icon: "stop", className: "border-slate-300 bg-slate-50 text-slate-700" },
};

const stageCards = computed(() => generationStages.map((stage) => {
    const status = generationStageStatus(state.value, stage.key, isGenerating.value);

    return { ...stage, ...stageAppearance[status] };
}));

const tabs = computed(() => novelTabs(props.novel, state.value));
const enabledTabs = computed(() => tabs.value.filter((tab) => tab.enabled));
const activeTab = computed(() => enabledTabs.value.find((tab) => tab.key === activeTabKey.value));
const activeStageSections = computed(() => novelStageSectionData(activeTabKey.value, props.novel));
const chapterRecords = computed(() => novelChapters(props.novel));

const selectTab = (tab) => {
    if (!tab?.enabled) {
        return;
    }

    activeTabKey.value = tab.key;
};

const focusTab = (key) => {
    nextTick(() => {
        document.getElementById(`novel-tab-${key}`)?.focus();
    });
};

const onTabKeydown = (event) => {
    const available = enabledTabs.value;

    if (
        available.length === 0 ||
        !["ArrowLeft", "ArrowRight", "Home", "End"].includes(event.key)
    ) {
        return;
    }

    event.preventDefault();

    const currentIndex = available.findIndex(
        (tab) => tab.key === activeTabKey.value,
    );

    if (event.key === "Home") {
        activeTabKey.value = available[0].key;
    } else if (event.key === "End") {
        activeTabKey.value = available[available.length - 1].key;
    } else {
        const offset = event.key === "ArrowRight" ? 1 : -1;
        const nextIndex =
            currentIndex < 0
                ? 0
                : (currentIndex + offset + available.length) %
                  available.length;

        activeTabKey.value = available[nextIndex].key;
    }

    focusTab(activeTabKey.value);
};

watch(
    enabledTabs,
    (available) => {
        if (!available.some((tab) => tab.key === activeTabKey.value)) {
            activeTabKey.value = available.at(-1)?.key ?? null;
        }
    },
    { immediate: true },
);

watch(shouldAutoContinue, syncAutoContinue);

onMounted(async () => {
    await nextTick();

    window.dispatchEvent(
        new CustomEvent("set-breadcrumb", {
            detail: [
                {
                    text: "Novels",
                    href: route("back-office.novels.index"),
                },
                {
                    text: createPageTitle,
                    active: true,
                },
            ],
        }),
    );

    syncAutoContinue();
});

onBeforeUnmount(() => {
    clearAutoContinue();
    cancelVisit?.();
});
</script>

<template>
    <Head :title="createPageTitle" />

    <div class="w-full">
        <div
            class="bg-white border border-gray-200 rounded-2xl shadow-sm p-4 md:p-6"
        >
            <div
                class="flex items-center justify-between gap-4 px-0 py-4 border-b border-gray-200"
            >
                <h2 class="text-lg font-semibold flex items-center gap-2">
                    <FontAwesomeIcon
                        icon="wand-magic-sparkles"
                        class="text-purple-600"
                    />
                    {{ pageTitle }}
                </h2>

                <span
                    v-if="isEdit"
                    class="inline-flex items-center gap-2 px-3 py-1 text-xs font-semibold rounded-full"
                    :class="statusBadgeClass"
                >
                    <FontAwesomeIcon
                        v-if="isGenerating"
                        icon="spinner"
                        spin
                    />
                    {{ generationStatus }}
                </span>
            </div>

            <div v-if="!isEdit" class="px-0 py-6 space-y-4">
                <p class="text-sm text-gray-600">
                    Describe your story in your own words. The AI will infer the
                    genre, setting, tone, characters, audience, and language
                    from your idea.
                </p>

                <NovelGenerationForm
                    :novel="novel"
                    @submitting="creating = true"
                    @completed="handleCreated"
                    @finished="handleFinished"
                />

                <div
                    class="px-0 pt-4 border-t border-gray-200 flex justify-end items-center gap-2"
                >
                    <button
                        type="submit"
                        form="novel-generation-form"
                        :disabled="creating"
                        class="px-5 py-2 text-sm bg-blue-600 hover:bg-blue-700 text-white rounded-md flex items-center gap-2 transition disabled:opacity-60 disabled:cursor-not-allowed"
                    >
                        <FontAwesomeIcon
                            v-if="creating"
                            icon="spinner"
                            spin
                        />
                        <FontAwesomeIcon
                            v-else
                            icon="wand-magic-sparkles"
                        />

                        {{ creating ? "Generating Novel..." : "Generate Novel" }}
                    </button>
                </div>
            </div>

            <div v-else class="px-0 pt-6 space-y-6">
                <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h3 class="text-base font-semibold">
                            {{ currentStage.label }} — {{ progressPercent }}%
                        </h3>

                        <div v-if="!isComplete && !isFailed && !isStopped" class="flex flex-wrap gap-2">
                            <button
                                type="button"
                                :disabled="!!activeAction"
                                @click="runGeneration()"
                                class="rounded-md bg-blue-600 px-4 py-2 text-sm text-white hover:bg-blue-700 disabled:opacity-60"
                            >
                                <FontAwesomeIcon :icon="isGenerating ? 'spinner' : 'play'" :spin="isGenerating" />
                                {{ isGenerating ? "Generating…" : "Continue" }}
                            </button>
                            <button
                                type="button"
                                :disabled="!!activeAction"
                                @click="stopGeneration"
                                class="rounded-md border border-red-200 bg-white px-4 py-2 text-sm text-red-700 hover:bg-red-50 disabled:opacity-60"
                            >
                                <FontAwesomeIcon :icon="isStopping ? 'spinner' : 'stop'" :spin="isStopping" />
                                {{ isStopping ? "Stopping…" : "Stop generation" }}
                            </button>
                        </div>
                    </div>

                    <div
                        role="progressbar"
                        aria-label="Overall generation progress"
                        :aria-valuenow="progressPercent"
                        class="h-2 w-full overflow-hidden rounded-full bg-gray-200"
                    >
                        <div class="h-full rounded-full bg-blue-600" :style="{ width: `${progressPercent}%` }"></div>
                    </div>

                    <div v-if="currentStage.key === 'chapters'" class="space-y-2 text-sm text-gray-700">
                        <p>{{ chapters.completed }} of {{ chapters.total }} chapters completed</p>
                        <div
                            role="progressbar"
                            aria-label="Chapter writing progress"
                            :aria-valuenow="chapters.percent"
                            class="h-1.5 w-full overflow-hidden rounded-full bg-gray-200"
                        >
                            <div class="h-full rounded-full bg-purple-600" :style="{ width: `${chapters.percent}%` }"></div>
                        </div>
                    </div>

                    <p v-if="isComplete" role="status" class="text-sm font-medium text-green-700">
                        Novel generation is complete.
                    </p>
                    <p v-else-if="autoContinueRemaining !== null" class="text-sm text-gray-600">
                        Continuing automatically in {{ autoContinueRemaining }}s.
                    </p>
                    <p v-else-if="consecutiveAutoErrors >= maxAutoContinueErrors" role="status" class="text-sm text-red-700">
                        Automatic generation paused after {{ maxAutoContinueErrors }} request errors. Select Continue to try again.
                    </p>
                </div>

                <ol class="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Generation stages">
                    <li
                        v-for="stage in stageCards"
                        :key="stage.key"
                        :aria-current="stage.key === currentStage.key ? 'step' : undefined"
                        :class="stage.className"
                        class="rounded-xl border p-3"
                    >
                        <div class="flex items-center gap-2 text-sm font-semibold">
                            <FontAwesomeIcon :icon="stage.icon" aria-hidden="true" />
                            <span>{{ stage.label }}</span>
                        </div>
                        <p class="mt-1 text-xs font-medium">{{ stage.statusLabel }}</p>
                        <p class="mt-1 text-xs text-gray-700">{{ stage.description }}</p>
                    </li>
                </ol>

                <div
                    v-if="isFailed || isStopped"
                    class="flex flex-wrap items-start justify-between gap-3 rounded-lg border px-4 py-3"
                    :class="isFailed ? 'border-red-200 bg-red-50 text-red-800' : 'border-slate-200 bg-slate-50 text-slate-800'"
                >
                    <div :role="isFailed ? 'alert' : 'status'" class="min-w-0 flex-1 text-sm">
                        <p class="font-semibold">
                            {{ isFailed ? `Generation failed at ${failedStageLabel}` : `Generation stopped at ${currentStage.label}` }}
                        </p>
                        <p v-if="isFailed" class="mt-1 break-words">
                            {{ state?.error || "Generation could not finish this stage. Retry to continue." }}
                        </p>
                    </div>
                    <button
                        type="button"
                        :disabled="!!activeAction"
                        @click="runGeneration()"
                        class="rounded-md bg-blue-600 px-4 py-2 text-sm text-white hover:bg-blue-700 disabled:opacity-60"
                    >
                        <FontAwesomeIcon :icon="isGenerating ? 'spinner' : 'play'" :spin="isGenerating" />
                        {{ isGenerating ? "Generating…" : isFailed ? "Retry generation" : "Resume generation" }}
                    </button>
                </div>

                <p v-if="requestError" role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {{ requestError }}
                </p>

                <details v-if="novel?.idea || novel?.ai_brain?.name" class="rounded-xl border border-gray-200 p-4 text-sm">
                    <summary class="cursor-pointer font-medium">Novel brief</summary>
                    <p v-if="novel?.idea" class="mt-2 whitespace-pre-wrap break-words text-gray-700">{{ novel.idea }}</p>
                    <p v-if="novel?.ai_brain?.name" class="mt-2 text-gray-600">AI Brain: {{ novel.ai_brain.name }}</p>
                </details>

                <div
                    role="tablist"
                    aria-label="Novel generation data"
                    class="bg-gray-50 border border-gray-200 rounded-xl p-1 flex gap-1 overflow-x-auto"
                    @keydown="onTabKeydown"
                >
                    <button
                        v-for="tab in tabs"
                        :id="`novel-tab-${tab.key}`"
                        :key="tab.key"
                        type="button"
                        role="tab"
                        :aria-selected="activeTabKey === tab.key"
                        :aria-controls="`novel-panel-${tab.key}`"
                        :tabindex="activeTabKey === tab.key ? 0 : -1"
                        :disabled="!tab.enabled"
                        :class="[
                            !tab.enabled ? 'cursor-not-allowed text-gray-400' : 'text-gray-700 hover:bg-gray-100',
                            activeTabKey === tab.key ? 'bg-white text-blue-800 shadow-sm ring-1 ring-blue-200' : '',
                        ]"
                        class="shrink-0 px-3 py-2 text-sm font-medium rounded-lg whitespace-nowrap focus:outline-none focus:ring-2 focus:ring-blue-500"
                        @click="selectTab(tab)"
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <div
                    :id="activeTab ? `novel-panel-${activeTab.key}` : undefined"
                    :key="activeTab?.key ?? 'empty'"
                    :role="activeTab ? 'tabpanel' : 'status'"
                    :aria-labelledby="activeTab ? `novel-tab-${activeTab.key}` : undefined"
                    :tabindex="activeTab ? 0 : undefined"
                    class="focus:outline-none"
                >
                    <NovelChapterContentPanel
                        v-if="activeTab?.key === 'chapters'"
                        :chapters="chapterRecords"
                    />

                    <div v-else-if="activeTab" class="space-y-4">
                        <section
                            v-for="section in activeStageSections"
                            :key="section.key"
                            class="border border-gray-200 rounded-xl bg-white p-4 shadow-sm"
                        >
                            <h3 class="text-sm font-semibold text-gray-900 mb-3">
                                {{ section.label }}
                            </h3>
                            <NovelDataPanel :sections="section.data" />
                        </section>
                    </div>

                    <div
                        v-else
                        class="border border-dashed border-gray-300 rounded-xl bg-white p-8 text-center"
                    >
                        <FontAwesomeIcon
                            icon="list-check"
                            class="text-gray-300 text-2xl mb-3"
                        />

                        <p class="text-sm font-medium text-gray-700">
                            No generated data yet
                        </p>

                        <p class="text-xs text-gray-500 mt-1">
                            Each tab becomes available once its generated
                            data is stored on this novel.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
