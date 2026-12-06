<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref, computed, onMounted } from 'vue';
import { pool as examPool } from '@/actions/App/Http/Controllers/ExamController';
import CustomSelect from '@/components/Form/CustomSelect.vue';
import RichContentViewer from '@/components/Questions/RichContentViewer.vue';
import AppLayout from '@/layouts/AppLayout.vue';

const props = defineProps<{
    subjects: Array<{ id: string; name: string; level?: string | null; topics: Array<{ id: string; name: string; class_level?: string | null }> }>;
    levels: Array<{ value: string; label: string }>;
    classLevels: Record<string, Array<{ value: string; label: string }>>;
    examTitles: string[];
    academicSessions: Array<{ id: string; name: string; is_active: boolean }>;
    activeAcademicSessionId: string | null;
    exam?: any;
    initialForm?: {
        title: string;
        academic_session_id: string;
        subject_id: string;
        level: string;
        class_level: string;
        instructions: string;
        duration?: string;
    };
}>();

const defaultClassLevel = (level: string) => props.classLevels[level]?.[0]?.value ?? '';
const form = ref(
    props.initialForm
        ? { ...props.initialForm, duration: props.initialForm.duration ?? '' }
        : {
              title: '',
              academic_session_id: props.activeAcademicSessionId ?? '',
              subject_id: '',
              level: 'js',
              class_level: defaultClassLevel('js'),
              instructions: 'Answer all questions carefully.',
              duration: '',
          },
);
const totalQuestionCount = ref(12);
const submitting = ref(false);
const loadingPool = ref(false);
const poolError = ref('');

interface PoolQ {
    id: string;
    content: string;
    used_count: number;
    topic_id: string;
    topic: string;
    type: string;
    last_used_at: string | null;
    retired_at?: string | null;
    options?: Array<{ id: string; content: string; is_correct: boolean }>;
    marking_scheme?: Array<{ point: string; weight: number }>;
}

const pool = ref<{ mcqs: PoolQ[]; theory: PoolQ[] }>({ mcqs: [], theory: [] });
const selectedIds = ref<Set<string>>(new Set());
const topicQuestionCounts = ref<Record<string, number>>({});
const topicAllocationOpen = ref(false);
const topicSearch = ref('');
const poolTab = ref<'all' | 'mcq' | 'theory'>('all');
const usageOrder = ref<'least' | 'most'>('least');
const isEditMode = computed(() => !!props.exam?.editable);
const isReadOnlyExam = computed(() => !!props.exam && !props.exam?.editable);
const previewUrl = ref<string | null>(null);
const previewTitle = ref('');
const previewFrame = ref<HTMLIFrameElement | null>(null);

const filteredSubjects = computed(() => props.subjects.filter((s: any) => !s.level || s.level === form.value.level));
const classLevelOptions = computed(() => props.classLevels[form.value.level] || []);
const examTitleOptions = computed(() =>
    form.value.title && !props.examTitles.includes(form.value.title) ? [form.value.title, ...props.examTitles] : props.examTitles,
);

const loadPool = async () => {
    if (!form.value.subject_id || !form.value.level || !form.value.class_level) return;
    loadingPool.value = true;
    poolError.value = '';
    try {
        const query = {
            subject_id: form.value.subject_id,
            level: form.value.level,
            class_level: form.value.class_level,
            exam_id: isEditMode.value ? props.exam.id : undefined,
        };
        const res = await fetch(examPool.url({ query }));
        if (!res.ok) throw new Error('Question pool request failed.');
        const data = await res.json();
        pool.value = data;
        initializeTopicQuestionCounts();
        topicAllocationOpen.value = poolTopics.value.length <= 4;
    } catch {
        poolError.value = 'Failed to load question pool.';
    }
    loadingPool.value = false;
};

const poolTopics = computed(() => {
    const topics = new Map<string, { id: string; name: string; mcq_count: number; theory_count: number; total_count: number }>();

    [...pool.value.mcqs, ...pool.value.theory].forEach((question) => {
        const current = topics.get(question.topic_id) ?? {
            id: question.topic_id,
            name: question.topic,
            mcq_count: 0,
            theory_count: 0,
            total_count: 0,
        };

        if (question.type === 'mcq' || question.type === 'multiple_choice') current.mcq_count += 1;
        else current.theory_count += 1;
        current.total_count += 1;
        topics.set(question.topic_id, current);
    });

    return [...topics.values()].sort((a, b) => a.name.localeCompare(b.name));
});

const filteredPoolTopics = computed(() => {
    const search = topicSearch.value.trim().toLowerCase();
    if (!search) return poolTopics.value;
    return poolTopics.value.filter((topic) => topic.name.toLowerCase().includes(search));
});

const activeTopicCount = computed(() => poolTopics.value.filter((topic) => Number(topicQuestionCounts.value[topic.id] || 0) > 0).length);
const selectedTopicQuestionTotal = computed(() => poolTopics.value.reduce((sum, topic) => sum + Number(topicQuestionCounts.value[topic.id] || 0), 0));
const allocationIssue = computed(() => {
    if (!poolTopics.value.length) return '';
    if (selectedTopicQuestionTotal.value <= 0) return 'Set at least one topic question count before auto selecting.';
    if (selectedTopicQuestionTotal.value !== totalQuestionCount.value) {
        return `Topic counts add up to ${selectedTopicQuestionTotal.value}, while the target is ${totalQuestionCount.value}.`;
    }
    return '';
});

const initializeTopicQuestionCounts = () => {
    const topics = poolTopics.value;
    if (!topics.length) {
        topicQuestionCounts.value = {};
        return;
    }

    const target = Math.min(totalQuestionCount.value, pool.value.mcqs.length + pool.value.theory.length);
    const base = Math.floor(target / topics.length);
    let remainder = target - base * topics.length;
    const next: Record<string, number> = {};

    topics.forEach((topic) => {
        next[topic.id] = Math.min(topic.total_count, base + (remainder > 0 ? 1 : 0));
        remainder -= 1;
    });

    topicQuestionCounts.value = next;
};

const fitTopicQuestionCountsToTarget = () => {
    const topics = poolTopics.value;
    if (!topics.length) return;

    const next = Object.fromEntries(topics.map((topic) => [topic.id, Math.max(0, Number(topicQuestionCounts.value[topic.id] || 0))]));
    let current = Object.values(next).reduce((sum, count) => sum + count, 0);

    while (current < totalQuestionCount.value) {
        const topic = topics.find((item) => next[item.id] < item.total_count);
        if (!topic) break;
        next[topic.id] += 1;
        current += 1;
    }

    while (current > totalQuestionCount.value) {
        const topic = [...topics].reverse().find((item) => next[item.id] > 0);
        if (!topic) break;
        next[topic.id] -= 1;
        current -= 1;
    }

    topicQuestionCounts.value = next;
};

const resetTopicQuestionCounts = () => {
    initializeTopicQuestionCounts();
};

const syncTotalQuestionCountFromTopics = () => {
    totalQuestionCount.value = selectedTopicQuestionTotal.value;
};

const setTopicQuestionCount = (topicId: string, value: number, max: number) => {
    topicQuestionCounts.value = {
        ...topicQuestionCounts.value,
        [topicId]: Math.max(0, Math.min(max, Number(value || 0))),
    };
};

const selectByTopicUsageCounts = (questions: PoolQ[]) => {
    const selected: PoolQ[] = [];
    const selectedIds = new Set<string>();

    poolTopics.value.forEach((topic) => {
        const quota = Number(topicQuestionCounts.value[topic.id] || 0);
        if (quota <= 0) return;

        leastUsed(questions.filter((question) => question.topic_id === topic.id))
            .slice(0, quota)
            .forEach((question) => {
                selected.push(question);
                selectedIds.add(question.id);
            });
    });

    if (selected.length < totalQuestionCount.value) {
        leastUsed(questions)
            .filter((question) => !selectedIds.has(question.id))
            .slice(0, totalQuestionCount.value - selected.length)
            .forEach((question) => selected.push(question));
    }

    return selected;
};

const leastUsed = (questions: PoolQ[]) =>
    [...questions].sort((a, b) => {
        if (a.used_count !== b.used_count) return a.used_count - b.used_count;
        return a.topic.localeCompare(b.topic) || a.content.localeCompare(b.content);
    });

const autoSelect = () => {
    selectedIds.value = new Set();
    selectByTopicUsageCounts([...pool.value.mcqs, ...pool.value.theory].filter((q) => !q.retired_at)).forEach((q) => selectedIds.value.add(q.id));
};

const toggleQuestion = (id: string) => {
    const set = new Set(selectedIds.value);
    if (set.has(id)) set.delete(id);
    else set.add(id);
    selectedIds.value = set;
};

const allPoolQ = computed(() => {
    const items =
        poolTab.value === 'mcq' ? pool.value.mcqs : poolTab.value === 'theory' ? pool.value.theory : [...pool.value.mcqs, ...pool.value.theory];
    return [...items].sort(
        (a, b) => (usageOrder.value === 'least' ? a.used_count - b.used_count : b.used_count - a.used_count) || a.topic.localeCompare(b.topic),
    );
});

const generateExam = () => {
    if (selectedIds.value.size === 0) return;
    submitting.value = true;
    const payload = {
        title: form.value.title,
        academic_session_id: form.value.academic_session_id,
        instructions: form.value.instructions,
        duration: form.value.duration,
        class_level: form.value.class_level,
        question_ids: [...selectedIds.value],
    };

    const endpoint = isEditMode.value && props.exam?.id ? `/exams/${props.exam.id}/questions` : '/exams/generate';

    router.post(endpoint, payload, {
        onFinish: () => {
            submitting.value = false;
        },
    });
};

const download = (examId: string, type: string) => window.open(`/exams/${examId}/download/${type}`, '_blank');
const preview = (examId: string, type: string, label: string) => {
    if (type === 'questions') {
        window.open(`/exams/${examId}/preview-html/${type}`, '_blank', 'noopener');
        return;
    }

    previewUrl.value = `/exams/${examId}/preview-html/${type}`;
    previewTitle.value = label;
    document.body.style.overflow = 'hidden';
};

const closePreview = () => {
    previewUrl.value = null;
    previewTitle.value = '';
    document.body.style.overflow = '';
};

const printPreview = () => {
    previewFrame.value?.contentWindow?.print();
};

const parseQuestionLead = (content: string) => {
    const match = content.match(/^([^:]+):\s*(Question\s+\d+\s+on\s+[^.?!]+[.?!])\s*(.*)$/i);

    if (!match) {
        return {
            subject: null,
            context: null,
            body: content,
        };
    }

    return {
        subject: match[1].trim(),
        context: match[2].trim(),
        body: match[3].trim(),
    };
};

const questionTypeClass = (type: string) =>
    ({
        mcq: 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-200',
        multiple_choice: 'bg-blue-100 text-blue-800 dark:bg-blue-500/15 dark:text-blue-200',
        short_answer: 'bg-emerald-100 text-emerald-800 dark:bg-emerald-500/15 dark:text-emerald-200',
        theory: 'bg-amber-100 text-amber-800 dark:bg-amber-500/15 dark:text-amber-200',
    })[type] ?? 'bg-gray-100 text-gray-700 dark:bg-gray-700/40 dark:text-gray-200';

onMounted(async () => {
    if (!isEditMode.value || !props.initialForm?.subject_id || !props.initialForm.level) return;

    selectedIds.value = new Set(props.exam?.selected_question_ids ?? []);
    await loadPool();
});
</script>

<template>
    <AppLayout>
        <Head :title="exam ? 'Exam: ' + exam.title : 'Create Exam'" />

        <div class="mx-auto max-w-7xl space-y-6">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <p class="text-xs font-semibold tracking-wide text-primary uppercase">Examinations</p>
                    <h1 class="mt-1 text-2xl font-bold text-gray-900 dark:text-gray-100">
                        {{ exam ? exam.title : 'Build an Examination' }}
                    </h1>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        {{
                            exam
                                ? 'Review the exam structure and prepare its documents.'
                                : 'Set the exam details, shape topic coverage, and select questions.'
                        }}
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <Link v-if="isReadOnlyExam" :href="`/exams/${exam.id}/edit-questions`" class="btn-primary">
                        <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 20h9M16.5 3.5a2.12 2.12 0 013 3L8 18l-4 1 1-4L16.5 3.5z" />
                        </svg>
                        Edit questions
                    </Link>
                    <button v-if="exam" @click="router.get('/exams/create')" class="btn-secondary">New Exam</button>
                </div>
            </div>

            <!-- Already generated exam view -->
            <template v-if="isReadOnlyExam">
                <div class="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_20rem]">
                    <!-- Config details card -->
                    <div class="card overflow-hidden lg:col-auto">
                        <div class="flex items-center justify-between border-b border-gray-200 bg-gray-50/70 px-5 py-4 dark:border-green-900/40">
                            <h2 class="flex items-center gap-2 text-base font-bold text-gray-900 dark:text-gray-100">
                                <svg class="size-5 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"
                                    />
                                </svg>
                                Examination Details
                            </h2>
                            <span
                                class="inline-flex items-center gap-1.5 rounded-md border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700"
                            >
                                <span class="size-1.5 rounded-full bg-emerald-500"></span>
                                Ready
                            </span>
                        </div>
                        <div class="grid grid-cols-1 gap-x-8 gap-y-6 p-5 sm:grid-cols-2">
                            <!-- Subject -->
                            <div class="flex items-start gap-3.5">
                                <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/8 text-primary">
                                    <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"
                                        />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-xs font-bold tracking-wider text-gray-400 uppercase">Subject</p>
                                    <p class="mt-1 text-base leading-relaxed font-bold text-gray-900 dark:text-gray-100">{{ exam.subject }}</p>
                                </div>
                            </div>

                            <!-- Academic Session -->
                            <div class="flex items-start gap-3.5">
                                <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/8 text-primary">
                                    <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"
                                        />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-xs font-bold tracking-wider text-gray-400 uppercase">Academic Session</p>
                                    <p class="mt-1 text-base font-bold text-gray-900 dark:text-gray-100">{{ exam.academic_session || 'N/A' }}</p>
                                </div>
                            </div>

                            <!-- Level -->
                            <div class="flex items-start gap-3.5">
                                <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/8 text-primary">
                                    <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"
                                        />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-xs font-bold tracking-wider text-gray-400 uppercase">Exam Level</p>
                                    <p class="mt-1 text-base font-bold text-gray-900 dark:text-gray-100">{{ exam.level }}</p>
                                </div>
                            </div>

                            <!-- Class -->
                            <div class="flex items-start gap-3.5">
                                <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/8 text-primary">
                                    <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"
                                        />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-xs font-bold tracking-wider text-gray-400 uppercase">Class Level</p>
                                    <p class="mt-1 text-base font-bold text-gray-900 dark:text-gray-100">{{ exam.class_level || 'All Classes' }}</p>
                                </div>
                            </div>

                            <!-- Duration -->
                            <div class="flex items-start gap-3.5">
                                <div class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/8 text-primary">
                                    <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"
                                        />
                                    </svg>
                                </div>
                                <div>
                                    <p class="text-xs font-bold tracking-wider text-gray-400 uppercase">Exam Duration</p>
                                    <p class="mt-1 text-base font-bold text-gray-900 dark:text-gray-100">{{ exam.duration || 'N/A' }}</p>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Summary Stats Card -->
                    <div class="card flex flex-col overflow-hidden">
                        <div class="border-b border-gray-200 bg-gray-50/70 px-5 py-4 dark:border-green-900/40">
                            <h2 class="flex items-center gap-2 text-base font-bold text-gray-900 dark:text-gray-100">
                                <svg class="size-5 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M11 3.055A9.001 9.001 0 1020.945 13H11V3.055z"
                                    />
                                    <path
                                        stroke-linecap="round"
                                        stroke-linejoin="round"
                                        stroke-width="2"
                                        d="M20.488 9H15V3.512A9.025 9.025 0 0120.488 9z"
                                    />
                                </svg>
                                Structure & Weight
                            </h2>
                        </div>
                        <div class="grid flex-1 grid-cols-2 divide-x divide-gray-200 dark:divide-green-900/40">
                            <div class="flex flex-col justify-center p-5">
                                <p class="text-[11px] font-bold tracking-wide text-gray-400 uppercase">Total questions</p>
                                <div class="mt-2 flex items-baseline gap-2">
                                    <span class="text-3xl font-extrabold text-gray-950">{{ exam.mcq_count + exam.theory_count }}</span>
                                    <span class="text-xs font-medium text-gray-400">items</span>
                                </div>
                                <p class="mt-2 text-[10px] text-gray-500">{{ exam.mcq_count }} MCQ / {{ exam.theory_count }} written</p>
                            </div>
                            <div class="flex flex-col justify-center p-5">
                                <p class="text-[11px] font-bold tracking-wide text-gray-400 uppercase">Total marks</p>
                                <div class="mt-2 flex items-baseline gap-2">
                                    <span class="text-3xl font-extrabold text-primary">{{ exam.totalMarks }}</span>
                                    <span class="text-xs font-medium text-gray-400">points</span>
                                </div>
                                <p class="mt-2 text-[10px] text-gray-500">Maximum available score</p>
                            </div>
                        </div>
                    </div>
                </div>

                <section class="overflow-hidden rounded-lg border border-gray-200 bg-white shadow-sm dark:border-green-900/60 dark:bg-green-950/60">
                    <header class="border-b border-gray-200 bg-gray-50/70 px-5 py-4">
                        <h2 class="text-sm font-bold text-gray-950">Examination documents</h2>
                        <p class="mt-1 text-xs text-gray-500">Preview or download the documents prepared for this examination.</p>
                    </header>
                    <div class="grid grid-cols-1 divide-y divide-gray-200 sm:grid-cols-2 sm:divide-x sm:divide-y-0">
                        <div
                            v-for="item in [
                                { id: 'questions', label: 'Question Paper', desc: 'For students' },
                                { id: 'answer-sheet', label: 'Answer Sheet', desc: 'MCQ response sheet' },
                                { id: 'answer-key', label: 'Answer Key', desc: 'MCQ answers' },
                                { id: 'marking-guide', label: 'Marking Guide', desc: 'Theory marking scheme' },
                            ]"
                            :key="item.id"
                            class="flex items-center gap-3 px-4 py-4 sm:[&:nth-child(n+3)]:border-t sm:[&:nth-child(n+3)]:border-gray-200"
                        >
                            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-gray-500">
                                <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7 3h7l5 5v13H7a2 2 0 01-2-2V5a2 2 0 012-2Z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14 3v6h5M9 13h6M9 17h4" />
                                </svg>
                            </span>
                            <div class="min-w-0 flex-1">
                                <h3 class="truncate text-sm font-bold text-gray-900">{{ item.label }}</h3>
                                <p class="mt-0.5 truncate text-xs text-gray-500">{{ item.desc }}</p>
                            </div>
                            <div class="flex shrink-0 items-center gap-1.5">
                                <button
                                    @click="preview(exam.id, item.id, item.label)"
                                    class="flex size-8 items-center justify-center rounded-lg border border-gray-200 text-gray-500 hover:border-gray-300 hover:bg-gray-50 hover:text-gray-800"
                                    :title="`Preview ${item.label}`"
                                >
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z" />
                                        <circle cx="12" cy="12" r="2.5" />
                                    </svg>
                                </button>
                                <button
                                    @click="download(exam.id, item.id)"
                                    class="flex size-8 items-center justify-center rounded-lg bg-primary text-white shadow-sm hover:bg-primary/90"
                                    :title="`Download ${item.label}`"
                                >
                                    <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v12m0 0 4-4m-4 4-4-4M5 21h14" />
                                    </svg>
                                </button>
                            </div>
                        </div>
                    </div>
                </section>

                <div class="card">
                    <div class="card-header flex items-center justify-between gap-3">
                        <div>
                            <h2 class="text-sm font-bold text-gray-950">Selected questions</h2>
                            <p class="mt-1 text-xs text-gray-500">Review the content and answer configuration included in this exam.</p>
                        </div>
                        <span class="rounded-md border border-gray-200 bg-gray-50 px-3 py-1 text-xs font-semibold text-gray-600">
                            {{ exam.mcq_count + exam.theory_count }} total
                        </span>
                    </div>
                    <div class="space-y-6 p-5">
                        <div v-if="exam.mcqs.length" class="space-y-3">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Multiple Choice</h3>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Objective questions and answer options.</p>
                                </div>
                                <span class="rounded-md bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-600">
                                    {{ exam.mcqs.length }} questions
                                </span>
                            </div>

                            <div
                                v-for="(q, i) in exam.mcqs"
                                :key="q.id"
                                class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-green-900/60 dark:bg-green-950/45"
                            >
                                <div class="flex items-start gap-4 p-4">
                                    <div
                                        class="flex size-8 shrink-0 items-center justify-center rounded-md border border-gray-200 bg-gray-50 text-xs font-bold text-gray-600"
                                    >
                                        {{ i + 1 }}
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <div
                                            v-if="parseQuestionLead(q.content).subject || parseQuestionLead(q.content).context"
                                            class="mb-2 flex flex-wrap gap-2"
                                        >
                                            <span
                                                v-if="parseQuestionLead(q.content).subject"
                                                class="inline-flex items-center rounded-md bg-primary/8 px-2 py-1 text-[11px] font-semibold text-primary"
                                            >
                                                {{ parseQuestionLead(q.content).subject }}
                                            </span>
                                            <span
                                                v-if="parseQuestionLead(q.content).context"
                                                class="inline-flex items-center rounded-md bg-gray-100 px-2 py-1 text-[11px] font-medium text-gray-600"
                                            >
                                                {{ parseQuestionLead(q.content).context }}
                                            </span>
                                        </div>
                                        <RichContentViewer :content="parseQuestionLead(q.content).body" />
                                    </div>
                                </div>
                                <div
                                    v-if="q.options"
                                    class="grid grid-cols-1 gap-2 border-t border-gray-200 bg-white/70 px-4 py-4 sm:grid-cols-2 dark:border-green-900/60 dark:bg-green-950/60"
                                >
                                    <div
                                        v-for="(opt, oi) in q.options"
                                        :key="opt.id"
                                        class="flex items-start gap-3 rounded-lg border px-3 py-2.5 text-xs transition-colors"
                                        :class="
                                            opt.is_correct
                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-500/30 dark:bg-emerald-500/10 dark:text-emerald-200'
                                                : 'border-gray-200 bg-white text-gray-600 dark:border-green-900/60 dark:bg-green-950/55 dark:text-gray-300'
                                        "
                                    >
                                        <span
                                            class="mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full text-[10px] font-bold"
                                            :class="
                                                opt.is_correct
                                                    ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-200'
                                                    : 'bg-gray-100 text-gray-600 dark:bg-green-900/70 dark:text-gray-200'
                                            "
                                        >
                                            {{ ['A', 'B', 'C', 'D'][oi] }}
                                        </span>
                                        <div class="min-w-0 flex-1">
                                            <RichContentViewer :content="opt.content" />
                                            <p v-if="opt.is_correct" class="mt-1 text-[10px] font-semibold tracking-wide uppercase">Correct answer</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div v-if="exam.theory.length" class="space-y-3">
                            <div class="flex items-center justify-between gap-3">
                                <div>
                                    <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Theory</h3>
                                    <p class="text-xs text-gray-500 dark:text-gray-400">Long-form questions for written responses.</p>
                                </div>
                                <span class="rounded-md bg-gray-100 px-2.5 py-1 text-xs font-semibold text-gray-600">
                                    {{ exam.theory.length }} questions
                                </span>
                            </div>

                            <div
                                v-for="(q, i) in exam.theory"
                                :key="q.id"
                                class="rounded-lg border border-gray-200 bg-white p-4 dark:border-green-900/60 dark:bg-green-950/45"
                            >
                                <div class="flex items-start gap-4">
                                    <div
                                        class="flex size-8 shrink-0 items-center justify-center rounded-md border border-gray-200 bg-gray-50 text-xs font-bold text-gray-600"
                                    >
                                        {{ exam.mcqs.length + i + 1 }}
                                    </div>
                                    <div class="min-w-0 flex-1">
                                        <div
                                            v-if="parseQuestionLead(q.content).subject || parseQuestionLead(q.content).context"
                                            class="mb-2 flex flex-wrap gap-2"
                                        >
                                            <span
                                                v-if="parseQuestionLead(q.content).subject"
                                                class="inline-flex items-center rounded-md bg-primary/8 px-2 py-1 text-[11px] font-semibold text-primary"
                                            >
                                                {{ parseQuestionLead(q.content).subject }}
                                            </span>
                                            <span
                                                v-if="parseQuestionLead(q.content).context"
                                                class="inline-flex items-center rounded-md bg-gray-100 px-2 py-1 text-[11px] font-medium text-gray-600"
                                            >
                                                {{ parseQuestionLead(q.content).context }}
                                            </span>
                                        </div>
                                        <RichContentViewer :content="parseQuestionLead(q.content).body" />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </template>

            <!-- Configuration (when no exam yet) -->
            <template v-else>
                <div
                    class="grid grid-cols-3 overflow-hidden rounded-lg border border-gray-200 bg-white text-sm dark:border-green-900/60 dark:bg-green-950/60"
                >
                    <div class="flex items-center gap-3 border-r border-gray-200 px-4 py-3 dark:border-green-900/60">
                        <span class="flex size-7 items-center justify-center rounded-full bg-primary text-xs font-bold text-white">1</span>
                        <span class="hidden font-semibold text-gray-900 sm:block dark:text-gray-100">Exam details</span>
                    </div>
                    <div class="flex items-center justify-center gap-3 border-r border-gray-200 px-4 py-3 dark:border-green-900/60">
                        <span
                            class="flex size-7 items-center justify-center rounded-full bg-gray-100 text-xs font-bold text-gray-500 dark:bg-green-900/60 dark:text-gray-300"
                            >2</span
                        >
                        <span class="hidden font-medium text-gray-500 sm:block dark:text-gray-300">Question pool</span>
                    </div>
                    <div class="flex items-center justify-end gap-3 px-4 py-3">
                        <span
                            class="flex size-7 items-center justify-center rounded-full bg-gray-100 text-xs font-bold text-gray-500 dark:bg-green-900/60 dark:text-gray-300"
                            >3</span
                        >
                        <span class="hidden font-medium text-gray-500 sm:block dark:text-gray-300">Generate</span>
                    </div>
                </div>
                <div class="card p-6">
                    <div class="flex items-start gap-3">
                        <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-bold text-white">1</div>
                        <div>
                            <h2 class="text-base font-bold text-gray-900 dark:text-gray-100">Exam Details</h2>
                            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Choose the exam context before loading eligible questions.</p>
                        </div>
                    </div>
                    <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">Exam Title</label>
                            <CustomSelect aria-label="Exam title" v-model="form.title" required class="mt-1">
                                <option value="" disabled>Select exam title</option>
                                <option v-for="title in examTitleOptions" :key="title" :value="title">{{ title }}</option>
                            </CustomSelect>
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">Academic Session</label>
                            <CustomSelect aria-label="Academic session" v-model="form.academic_session_id" required class="mt-1">
                                <option value="" disabled>Select academic session</option>
                                <option v-for="session in academicSessions" :key="session.id" :value="session.id">
                                    {{ session.name }}{{ session.is_active ? ' (Active)' : '' }}
                                </option>
                            </CustomSelect>
                            <p v-if="!academicSessions.length" class="mt-1 text-xs text-amber-600">
                                No active academic session is configured. Ask an administrator to create one.
                            </p>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">Level</label>
                            <CustomSelect
                                aria-label="School level"
                                v-model="form.level"
                                class="mt-1"
                                @change="
                                    form.class_level = defaultClassLevel(form.level);
                                    form.subject_id = '';
                                    pool = { mcqs: [], theory: [] };
                                    topicQuestionCounts = {};
                                "
                            >
                                <option v-for="l in levels" :key="l.value" :value="l.value">{{ l.label }}</option>
                            </CustomSelect>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">Class Level</label>
                            <CustomSelect
                                aria-label="Class"
                                v-model="form.class_level"
                                class="mt-1"
                                @change="
                                    pool = { mcqs: [], theory: [] };
                                    topicQuestionCounts = {};
                                "
                            >
                                <option v-for="classLevel in classLevelOptions" :key="classLevel.value" :value="classLevel.value">
                                    {{ classLevel.label }}
                                </option>
                            </CustomSelect>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">Subject</label>
                            <CustomSelect
                                aria-label="Subject"
                                v-model="form.subject_id"
                                class="mt-1"
                                @change="
                                    pool = { mcqs: [], theory: [] };
                                    topicQuestionCounts = {};
                                "
                            >
                                <option value="" disabled>Select subject</option>
                                <option v-for="s in filteredSubjects" :key="s.id" :value="s.id">{{ s.name }}</option>
                            </CustomSelect>
                            <p v-if="!filteredSubjects.length" class="mt-1 text-xs text-amber-600">No subjects for this level.</p>
                        </div>
                        <div>
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">Duration (e.g., 45 Minutes)</label>
                            <input v-model="form.duration" type="text" class="mt-1" placeholder="e.g. 45 Minutes" />
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200">Instructions</label>
                            <textarea v-model="form.instructions" rows="2" class="mt-1"></textarea>
                        </div>
                    </div>
                </div>

                <!-- Pool browser -->
                <div v-if="form.subject_id && form.level && form.class_level" class="card p-6">
                    <div class="mb-4 flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                        <div class="flex items-start gap-3">
                            <div class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-bold text-white">2</div>
                            <div>
                                <h2 class="text-base font-bold text-gray-900 dark:text-gray-100">Question Pool</h2>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    Load questions, set topic coverage, then auto-select or pick manually.
                                </p>
                            </div>
                        </div>
                        <button @click="loadPool" :disabled="loadingPool" class="btn-primary justify-center px-4 py-2 text-xs">
                            {{ loadingPool ? 'Loading...' : 'Browse Question Pool' }}
                        </button>
                    </div>
                    <p v-if="poolError" class="mb-3 text-xs text-red-600">{{ poolError }}</p>

                    <template v-if="pool.mcqs.length || pool.theory.length">
                        <div class="mb-4 space-y-4">
                            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                                <div
                                    class="rounded-lg bg-primary/8 px-3 py-2 text-xs font-medium text-primary dark:bg-primary/10 dark:text-primary-light"
                                >
                                    {{ pool.mcqs.length + pool.theory.length }} available questions
                                    <span class="text-primary/70">({{ pool.mcqs.length }} MCQ, {{ pool.theory.length }} Written)</span>
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    <label class="text-xs text-gray-500">Questions:</label>
                                    <input
                                        v-model.number="totalQuestionCount"
                                        type="number"
                                        min="1"
                                        :max="pool.mcqs.length + pool.theory.length"
                                        class="w-20 py-1 text-xs"
                                        @change="fitTopicQuestionCountsToTarget"
                                    />
                                    <button
                                        @click="autoSelect"
                                        :disabled="selectedTopicQuestionTotal <= 0"
                                        class="inline-flex items-center rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-white shadow-sm transition hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-50"
                                    >
                                        Auto Select
                                    </button>
                                </div>
                            </div>

                            <div
                                class="overflow-hidden rounded-xl border border-gray-200 bg-gray-50/70 dark:border-green-900/60 dark:bg-green-950/45"
                            >
                                <button
                                    type="button"
                                    class="group flex w-full cursor-pointer flex-col gap-3 px-4 py-3 text-left transition hover:bg-white sm:flex-row sm:items-center sm:justify-between dark:hover:bg-green-950/70"
                                    @click="topicAllocationOpen = !topicAllocationOpen"
                                >
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <h3 class="text-sm font-bold text-gray-900 dark:text-gray-100">Topic Allocation</h3>
                                            <span
                                                class="rounded-full bg-white px-2 py-0.5 text-[11px] font-semibold text-gray-500 ring-1 ring-gray-200 dark:bg-green-950/60 dark:ring-green-900/60"
                                            >
                                                Click to {{ topicAllocationOpen ? 'close' : 'edit' }}
                                            </span>
                                        </div>
                                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                            {{ activeTopicCount }} active topic{{ activeTopicCount === 1 ? '' : 's' }} of {{ poolTopics.length }}.
                                            Least-used questions are picked inside each topic.
                                        </p>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-2">
                                        <span
                                            class="inline-flex rounded-full px-3 py-1 text-xs font-semibold"
                                            :class="
                                                selectedTopicQuestionTotal === totalQuestionCount
                                                    ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-500/15 dark:text-emerald-200'
                                                    : 'bg-amber-100 text-amber-700 dark:bg-amber-500/15 dark:text-amber-200'
                                            "
                                        >
                                            {{ selectedTopicQuestionTotal }}/{{ totalQuestionCount }} questions
                                        </span>
                                        <svg
                                            class="size-5 text-gray-500 transition-transform group-hover:text-primary"
                                            :class="topicAllocationOpen ? 'rotate-180' : ''"
                                            fill="none"
                                            viewBox="0 0 24 24"
                                            stroke="currentColor"
                                            stroke-width="2"
                                        >
                                            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7" />
                                        </svg>
                                    </div>
                                </button>

                                <div v-if="topicAllocationOpen" class="border-t border-gray-200 p-4 dark:border-green-900/60">
                                    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                                        <div class="relative lg:max-w-xs lg:flex-1">
                                            <input
                                                v-model="topicSearch"
                                                type="search"
                                                placeholder="Search topics..."
                                                class="w-full py-1.5 pl-8 text-xs"
                                            />
                                            <svg
                                                class="absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-gray-400"
                                                fill="none"
                                                viewBox="0 0 24 24"
                                                stroke="currentColor"
                                                stroke-width="2"
                                            >
                                                <path
                                                    stroke-linecap="round"
                                                    stroke-linejoin="round"
                                                    d="m21 21-4.35-4.35M10.5 18a7.5 7.5 0 1 1 0-15 7.5 7.5 0 0 1 0 15z"
                                                />
                                            </svg>
                                        </div>
                                        <div class="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                class="btn-secondary rounded-lg px-3 py-1.5 text-xs"
                                                @click.stop="resetTopicQuestionCounts"
                                            >
                                                Equal Split
                                            </button>
                                            <button
                                                type="button"
                                                class="rounded-lg border border-primary bg-white px-3 py-1.5 text-xs font-semibold text-primary shadow-sm transition hover:bg-primary/5 disabled:cursor-not-allowed disabled:opacity-50 dark:border-primary/60 dark:bg-green-950/60 dark:text-primary-light"
                                                :disabled="selectedTopicQuestionTotal <= 0"
                                                @click.stop="fitTopicQuestionCountsToTarget"
                                            >
                                                Fit to Target
                                            </button>
                                            <button
                                                type="button"
                                                class="rounded-lg border border-gray-200 bg-white px-3 py-1.5 text-xs font-medium text-gray-700 shadow-sm transition hover:bg-gray-50 dark:border-green-900/60 dark:bg-green-950/60 dark:text-gray-200"
                                                @click.stop="syncTotalQuestionCountFromTopics"
                                            >
                                                Use Topic Total
                                            </button>
                                        </div>
                                    </div>

                                    <div class="mt-3 max-h-64 space-y-2 overflow-y-auto pr-1">
                                        <div
                                            v-for="topic in filteredPoolTopics"
                                            :key="topic.id"
                                            class="grid grid-cols-[minmax(0,1fr)_5rem] items-center gap-3 rounded-lg border border-gray-200 bg-white px-3 py-2 dark:border-green-900/60 dark:bg-green-950/60"
                                        >
                                            <div class="min-w-0">
                                                <p class="truncate text-sm font-medium text-gray-800 dark:text-gray-100">{{ topic.name }}</p>
                                                <p class="text-[11px] text-gray-500 dark:text-gray-400">
                                                    {{ topic.mcq_count }} MCQ | {{ topic.theory_count }} written
                                                </p>
                                            </div>
                                            <div class="relative">
                                                <input
                                                    :value="topicQuestionCounts[topic.id] || 0"
                                                    type="number"
                                                    min="0"
                                                    :max="topic.total_count"
                                                    class="w-full py-1 pr-6 text-right text-xs"
                                                    @input="
                                                        setTopicQuestionCount(
                                                            topic.id,
                                                            Number(($event.target as HTMLInputElement).value),
                                                            topic.total_count,
                                                        )
                                                    "
                                                />
                                                <span class="pointer-events-none absolute top-1/2 right-2 -translate-y-1/2 text-[10px] text-gray-400"
                                                    >qs</span
                                                >
                                            </div>
                                        </div>
                                        <p v-if="filteredPoolTopics.length === 0" class="py-4 text-center text-xs text-gray-500 dark:text-gray-400">
                                            No topics match your search.
                                        </p>
                                    </div>

                                    <p v-if="allocationIssue" class="mt-2 text-xs text-amber-600 dark:text-amber-300">{{ allocationIssue }}</p>
                                </div>
                            </div>
                        </div>

                        <div class="mb-3 flex flex-wrap items-center gap-2">
                            <button
                                @click="poolTab = 'all'"
                                class="rounded-lg border px-3 py-2 text-xs font-semibold transition-colors"
                                :class="
                                    poolTab === 'all'
                                        ? 'border-primary bg-primary text-white shadow-sm'
                                        : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 hover:bg-gray-50 dark:border-green-900/60 dark:bg-green-950/60 dark:text-gray-200 dark:hover:bg-green-900/70'
                                "
                            >
                                All
                            </button>
                            <button
                                @click="poolTab = 'mcq'"
                                class="rounded-lg border px-3 py-2 text-xs font-semibold transition-colors"
                                :class="
                                    poolTab === 'mcq'
                                        ? 'border-primary bg-primary text-white shadow-sm'
                                        : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 hover:bg-gray-50 dark:border-green-900/60 dark:bg-green-950/60 dark:text-gray-200 dark:hover:bg-green-900/70'
                                "
                            >
                                MCQ ({{ pool.mcqs.length }})
                            </button>
                            <button
                                @click="poolTab = 'theory'"
                                class="rounded-lg border px-3 py-2 text-xs font-semibold transition-colors"
                                :class="
                                    poolTab === 'theory'
                                        ? 'border-primary bg-primary text-white shadow-sm'
                                        : 'border-gray-200 bg-white text-gray-700 hover:border-gray-300 hover:bg-gray-50 dark:border-green-900/60 dark:bg-green-950/60 dark:text-gray-200 dark:hover:bg-green-900/70'
                                "
                            >
                                Theory ({{ pool.theory.length }})
                            </button>
                            <CustomSelect v-model="usageOrder" aria-label="Sort questions by usage" class="ml-auto w-44 max-w-full" size="sm">
                                <option value="least">Least used first</option>
                                <option value="most">Most used first</option>
                            </CustomSelect>
                            <span class="text-xs font-semibold text-gray-600 dark:text-gray-300">{{ selectedIds.size }} selected</span>
                        </div>

                        <div class="grid max-h-96 grid-cols-1 gap-2 overflow-y-auto">
                            <div
                                v-for="q in allPoolQ"
                                :key="q.id"
                                @click="toggleQuestion(q.id)"
                                class="group flex cursor-pointer items-start gap-3 rounded-xl border p-3 transition-all hover:-translate-y-0.5 hover:shadow-sm"
                                :class="
                                    selectedIds.has(q.id)
                                        ? 'border-primary bg-primary/8 ring-1 ring-primary/20'
                                        : 'border-gray-200 bg-white hover:border-primary/40 dark:border-green-900/60 dark:bg-green-950/45'
                                "
                            >
                                <div
                                    class="mt-0.5 flex size-6 shrink-0 items-center justify-center rounded-md border transition"
                                    :class="
                                        selectedIds.has(q.id)
                                            ? 'border-primary bg-primary text-white'
                                            : 'border-gray-300 bg-white group-hover:border-primary dark:bg-green-950/60'
                                    "
                                >
                                    <svg
                                        v-if="selectedIds.has(q.id)"
                                        class="size-3"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke="currentColor"
                                        stroke-width="3"
                                    >
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7" />
                                    </svg>
                                </div>
                                <div class="min-w-0 flex-1">
                                    <RichContentViewer :content="q.content" truncate />
                                    <div class="mt-1 flex flex-wrap gap-2 text-[10px] text-gray-500">
                                        <span class="rounded bg-gray-100 px-1.5 py-0.5 text-gray-700 dark:bg-green-900/70 dark:text-gray-200">{{
                                            q.topic
                                        }}</span>
                                        <span class="rounded px-1.5 py-0.5 font-semibold capitalize" :class="questionTypeClass(q.type)">{{
                                            q.type.replace('_', ' ')
                                        }}</span>
                                        <span
                                            class="rounded bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-700 tabular-nums dark:bg-green-900/70 dark:text-gray-200"
                                        >
                                            {{ q.used_count }} exam uses
                                        </span>
                                        <span v-if="q.last_used_at" class="py-0.5 text-xs">Last used {{ q.last_used_at }}</span>
                                        <span
                                            v-if="q.retired_at"
                                            class="rounded bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-800 dark:bg-amber-950/40 dark:text-amber-200"
                                            >Retired · existing exam only</span
                                        >
                                    </div>
                                </div>
                            </div>
                        </div>
                    </template>

                    <div v-else-if="!loadingPool" class="py-8 text-center text-sm text-gray-500">
                        Click "Browse Question Pool" to see available questions for this subject, level, and class.
                    </div>
                </div>

                <!-- Generate -->
                <div v-if="selectedIds.size > 0" class="flex items-center justify-between">
                    <span class="text-sm text-gray-500">{{ selectedIds.size }} question{{ selectedIds.size !== 1 ? 's' : '' }} selected</span>
                    <button
                        @click="generateExam"
                        :disabled="submitting || !form.title || selectedIds.size === 0"
                        class="btn-primary inline-flex items-center gap-2 rounded-xl disabled:opacity-50"
                    >
                        <span v-if="submitting" class="inline-block size-4 animate-spin rounded-full border-2 border-white border-t-transparent" />
                        {{ isEditMode ? 'Save Exam Questions' : 'Generate Exam' }}
                    </button>
                </div>
            </template>
        </div>

        <Teleport to="body">
            <Transition
                enter-active-class="transition duration-200 ease-out"
                enter-from-class="opacity-0"
                enter-to-class="opacity-100"
                leave-active-class="transition duration-150 ease-in"
                leave-from-class="opacity-100"
                leave-to-class="opacity-0"
            >
                <div v-if="previewUrl" class="fixed inset-0 z-[120] flex flex-col bg-slate-950/90 backdrop-blur-sm">
                    <div class="flex items-center justify-between gap-4 border-b border-white/10 px-4 py-3 text-white sm:px-6">
                        <div>
                            <p class="text-xs font-semibold tracking-[0.24em] text-white/60 uppercase">Document Preview</p>
                            <h2 class="text-lg font-semibold">{{ previewTitle }}</h2>
                        </div>
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                @click="printPreview"
                                class="rounded-lg bg-white px-4 py-2 text-sm font-medium text-slate-900 transition hover:bg-white/90"
                            >
                                Print
                            </button>
                            <button
                                type="button"
                                @click="closePreview"
                                class="rounded-lg border border-white/15 px-4 py-2 text-sm font-medium text-white transition hover:bg-white/10"
                            >
                                Close
                            </button>
                        </div>
                    </div>

                    <div class="flex-1 p-3 sm:p-4">
                        <iframe
                            ref="previewFrame"
                            :src="previewUrl"
                            class="h-full w-full rounded-xl border border-white/10 bg-white shadow-2xl"
                            title="Document preview"
                        />
                    </div>
                </div>
            </Transition>
        </Teleport>
    </AppLayout>
</template>
