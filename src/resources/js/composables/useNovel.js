export const statuses = {
    Draft: 'Draft',
    Ongoing: 'Ongoing',
    Pending: 'Pending',
    Failed: 'Failed',
    Stopped: 'Stopped',
    Complete: 'Complete',
}

export const generationStages = [
    { key: "foundation", label: "Foundation", description: "Create the story foundation, characters, and world." },
    { key: "plan", label: "Story Planning", description: "Develop the story structure and chapter plans." },
    { key: "chapters", label: "Chapter Writing", description: "Write the novel chapter by chapter." },
    { key: "complete", label: "Complete", description: "Verify the chapter output and finish the novel." },
];

export const currentGenerationStage = (state) =>
    generationStages.find(({ key }) => key === state?.stage) ?? generationStages[0];

export const generationStageLabel = (stage) =>
    generationStages.find(({ key }) => key === stage)?.label;

export const isGenerationFailed = (state) =>
    state?.status === statuses.Failed || state?.isFailed === true;

export const isGenerationStopped = (state) =>
    state?.status === statuses.Stopped || state?.isStopped === true;

export const isGenerationComplete = (state) =>
    state?.stage === "complete" &&
    (state.status === statuses.Complete || state.isComplete === true) &&
    !isGenerationFailed(state) &&
    !isGenerationStopped(state);

export const generationStageStatus = (state, stage, isRunning = false) => {
    const current = currentGenerationStage(state).key;
    const stageIndex = generationStages.findIndex(({ key }) => key === stage);
    const currentIndex = generationStages.findIndex(({ key }) => key === current);

    if (isGenerationComplete(state)) return "completed";
    if (isGenerationFailed(state) && stage === (state.errorStage ?? current)) return "failed";
    if (stageIndex < currentIndex) return "completed";
    if (stage !== current) return "pending";
    if (isGenerationStopped(state)) return "stopped";
    if (isRunning || state?.status === statuses.Ongoing) return "inProgress";

    return "pending";
};

const chapterCount = (value) => Number.isFinite(value) ? Math.max(0, Math.floor(value)) : 0;

export const chapterProgress = (state) => {
    const total = chapterCount(state?.chapters?.total);
    const completed = Math.min(total, chapterCount(state?.chapters?.completed));

    return {
        total,
        completed,
        percent: total === 0 ? 0 : Math.round(100 * completed / total),
    };
};

export const generationProgress = (state) => {
    if (isGenerationComplete(state)) return 100;

    switch (currentGenerationStage(state).key) {
        case "plan":
            return 25;
        case "chapters": {
            const { total, completed } = chapterProgress(state);

            return total === 0 ? 75 : 50 + Math.round(50 * completed / total);
        }
        case "complete":
            return 100;
        default:
            return 0;
    }
};

export const canAutoGenerate = (state, isRequestRunning = false) =>
    !isRequestRunning &&
    generationStages.some(({ key }) => key === state?.stage) &&
    [statuses.Pending, statuses.Ongoing].includes(state.status) &&
    !isGenerationComplete(state) &&
    !isGenerationFailed(state) &&
    !isGenerationStopped(state);

export const novelChapters = (novel) => novel?.novel_chapters ?? novel?.novelChapters ?? [];

export const novelStageSections = {
    foundation: [
        { key: "foundation", label: "Foundation" },
        { key: "characters", label: "Characters" },
        { key: "world_bible", label: "World Bible" },
        { key: "locations", label: "Locations" },
        { key: "factions", label: "Factions" },
        { key: "creatures", label: "Creatures" },
        { key: "systems", label: "Systems" },
        { key: "timeline", label: "Timeline" },
    ],
    plan: [
        { key: "story_structure", label: "Story Structure" },
        { key: "twists_and_foreshadowing", label: "Twists and Foreshadowing" },
        { key: "scene_plans", label: "Scene Plans" },
        { key: "dialogue_plans", label: "Dialogue Plans" },
        { key: "chapter_plan", label: "Chapter Plan" },
        { key: "page_plan", label: "Page Plan" },
    ],
    chapters: [],
}

export const hasData = (value) => {
    if (value === null || value === undefined) {
        return false;
    }

    if (Array.isArray(value)) {
        return value.some(hasData);
    }

    if (typeof value === "object") {
        return Object.values(value).some(hasData);
    }

    if (typeof value === "string") {
        return value.trim() !== "";
    }

    return true;
};

export const hasChapterContent = (novel) =>
    novelChapters(novel).some((chapter) => hasData(chapter?.content));

const hasStageSections = (stageName, novel) =>
    (novelStageSections[stageName] ?? []).some((section) => hasData(novel?.[section.key]));

export const hasStageData = (stageName, novel) => {
    switch (stageName) {
        case "foundation":
            return hasStageSections(stageName, novel);
        case "plan":
            return hasStageSections(stageName, novel);
        case "chapters":
            return hasChapterContent(novel);
        default:
            return false;
    }
};

export const novelStageSectionData = (stageName, novel) =>
    (novelStageSections[stageName] ?? [])
        .map((section) => ({ ...section, data: novel?.[section.key] }))
        .filter((section) => hasData(section.data));

export const novelTabs = (novel, state) =>
    generationStages.slice(0, -1).map(({ key, label }) => ({
        key,
        label,
        enabled: hasStageData(key, novel) || (
            key === "chapters" &&
            ["chapters", "complete"].includes(state?.stage) &&
            novelChapters(novel).length > 0
        ),
    }));
