<script setup>
import InfiniteScrollApiSelect from "@/components/common/multi-select/InfiniteScrollApiSelect.vue";
import { AiBrainOutputTypes } from "@/composables/useAiBrain";
import { useForm } from "@inertiajs/vue3";

import { FontAwesomeIcon } from "@fortawesome/vue-fontawesome";
import { library as FontAwesomeLibrary } from "@fortawesome/fontawesome-svg-core";
import { faBrain } from "@fortawesome/free-solid-svg-icons";

FontAwesomeLibrary.add(faBrain);

const emit = defineEmits(["completed", "submitting", "finished"]);

const { novel } = defineProps({
    novel: {
        type: Object,
        default: null,
    },
});

const generationForm = useForm({
    idea: novel?.idea ?? "",
    ai_brain_id: novel?.ai_brain_id ?? null,
});

const aiBrainSearchUrl = route("search.ai-brains", {
    ai_brain_output_type_code: AiBrainOutputTypes.Text,
});

function validateGenerationForm() {
    generationForm.clearErrors();

    const ideaLength = Array.from(generationForm.idea.trim()).length;

    if (ideaLength === 0) {
        generationForm.setError("idea", "Describe your novel idea.");
    } else if (ideaLength < 10) {
        generationForm.setError("idea", "Use at least 10 characters.");
    } else if (ideaLength > 20000) {
        generationForm.setError("idea", "Use at most 20,000 characters.");
    }

    if (!generationForm.ai_brain_id) {
        generationForm.setError("ai_brain_id", "Select an AI Brain.");
    }

    return !generationForm.hasErrors;
}

function submit() {
    if (generationForm.processing || !validateGenerationForm()) {
        return;
    }

    emit("submitting");

    generationForm.post(route("back-office.novels.create.generate"), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            generationForm.clearErrors();
            emit("completed");
        },
        onFinish: () => {
            emit("finished");
        },
    });
}

defineExpose({ submit });
</script>

<template>
    <form
        id="novel-generation-form"
        class="space-y-4"
        novalidate
        @submit.prevent="submit"
    >
        <div class="bg-white border rounded-xl p-5 shadow-sm">
            <label for="novel-idea" class="block text-sm font-medium mb-2">
                Your Novel Idea
                <span class="text-red-500" aria-hidden="true">*</span>
            </label>

            <textarea
                id="novel-idea"
                v-model="generationForm.idea"
                name="idea"
                rows="6"
                required
                placeholder="Describe your story, its world, or its central conflict..."
                :aria-invalid="!!generationForm.errors.idea"
                :aria-describedby="generationForm.errors.idea ? 'novel-idea-error' : undefined"
                class="w-full border rounded-md px-3 py-2 text-sm focus:ring-2 focus:ring-blue-500 focus:outline-none"
                :class="generationForm.errors.idea ? 'border-red-500' : 'border-gray-300'"
            ></textarea>

            <p
                v-if="generationForm.errors.idea"
                id="novel-idea-error"
                role="alert"
                class="text-red-500 text-sm mt-1"
            >
                {{ generationForm.errors.idea }}
            </p>
        </div>

        <div class="bg-white border rounded-xl p-5 shadow-sm space-y-3">
            <h3 id="novel-ai-brain-label" class="text-sm font-medium flex items-center gap-2">
                <FontAwesomeIcon icon="brain" class="text-purple-600" />
                AI Brain
                <span class="text-red-500" aria-hidden="true">*</span>
            </h3>

            <InfiniteScrollApiSelect
                :form="generationForm"
                fieldName="ai_brain_id"
                :selectedItem="novel?.ai_brain ?? novel?.ai_brain_id"
                :apiUrl="aiBrainSearchUrl"
                :multiple="false"
                placeholder="Select AI Brain"
                :error="generationForm.errors.ai_brain_id"
                role="group"
                aria-labelledby="novel-ai-brain-label"
                :aria-describedby="generationForm.errors.ai_brain_id ? 'novel-ai-brain-error' : undefined"
                class="ai-brain-select"
            />

            <p
                v-if="generationForm.errors.ai_brain_id"
                id="novel-ai-brain-error"
                role="alert"
                class="text-red-500 text-sm"
            >
                {{ generationForm.errors.ai_brain_id }}
            </p>
        </div>
    </form>
</template>

<style scoped>
.ai-brain-select :deep(.multiselect) {
    min-height: 44px;
}

.ai-brain-select :deep(.multiselect__tags) {
    min-height: 44px;
    padding: 8px 40px 0 12px;
    border-color: #a78bfa;
    border-width: 1px;
    border-radius: 0.5rem;
    background: white;
}

.ai-brain-select :deep(.multiselect__single) {
    padding: 4px 0 0 0;
    margin-bottom: 0;
    color: #1f2937;
}

.ai-brain-select :deep(.multiselect__placeholder) {
    padding: 4px 0 0 0;
    color: #9ca3af;
}

.ai-brain-select :deep(.multiselect__select) {
    height: 44px;
}

.ai-brain-select :deep(.multiselect__content-wrapper) {
    border-color: #a78bfa;
}
</style>
