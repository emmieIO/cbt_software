<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, onUpdated, ref, shallowRef, useAttrs, useId, watch } from 'vue';
import { filterSelectOptions, nextSelectOption, normalizeSelectSearch, selectMenuPosition, type SelectOption } from '@/lib/select';
import { cn } from '@/lib/utils';

defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        modelValue?: string | number | null;
        value?: string | number | null;
        options?: { id: string | number; name: string; badge?: string; disabled?: boolean }[];
        placeholder?: string;
        label?: string;
        disabled?: boolean;
        required?: boolean;
        name?: string;
        error?: string;
        searchable?: boolean;
        clearable?: boolean;
        size?: 'sm' | 'md' | 'lg';
        triggerClass?: string;
    }>(),
    { placeholder: 'Select an option', searchable: undefined, clearable: false, size: 'md' },
);

const emit = defineEmits<{
    'update:modelValue': [value: string | number];
    change: [event: Event];
    blur: [event: FocusEvent];
}>();

const attrs = useAttrs();
const uid = useId();
const triggerId = () => String(attrs.id ?? `select-${uid}`);
const listId = `${uid}-options`;
const native = ref<HTMLSelectElement | null>(null);
const trigger = ref<HTMLButtonElement | null>(null);
const menu = ref<HTMLElement | null>(null);
const searchInput = ref<HTMLInputElement | null>(null);
const choices = shallowRef<SelectOption[]>([]);
const isOpen = ref(false);
const query = ref('');
const activeIndex = ref(-1);
const invalid = ref(false);
const position = ref({ top: 0, left: 0, width: 200, maxHeight: 320 });
let typeahead = '';
let lastTypedAt = 0;
let observer: ResizeObserver | undefined;

const currentValue = computed(() => (props.modelValue !== undefined ? props.modelValue : props.value));
const selected = computed(() => choices.value.find((option) => String(option.value) === String(currentValue.value ?? '')));
const placeholder = computed(() =>
    native.value?.options[0]?.disabled ? native.value.options[0].textContent?.trim() || props.placeholder : props.placeholder,
);
const menuOptions = computed(() => choices.value.filter((option) => !(option.disabled && option.value === '')));
const filtered = computed(() => filterSelectOptions(menuOptions.value, query.value));
const searchable = computed(() => props.searchable ?? menuOptions.value.length > 7);
const activeId = computed(() => (isOpen.value && activeIndex.value >= 0 ? `${listId}-${activeIndex.value}` : undefined));
const errorMessage = computed(() => props.error || (invalid.value ? 'Please select an option.' : ''));
const describedBy = () => [attrs['aria-describedby'], errorMessage.value ? `${uid}-error` : null].filter(Boolean).join(' ') || undefined;
const accessibleLabel = () => (attrs['aria-label'] as string | undefined) ?? props.label ?? (attrs.title as string | undefined) ?? placeholder.value;
const menuStyle = computed(() => Object.fromEntries(Object.entries(position.value).map(([key, value]) => [key, `${value}px`])));
const triggerAttrs = () =>
    Object.fromEntries(
        Object.entries(attrs).filter(([key]) => !['id', 'class', 'style', 'aria-label', 'aria-describedby', 'aria-invalid', 'form'].includes(key)),
    );

function syncOptions(): void {
    if (!native.value) return;

    // Keep native form values and existing <option> slots as the source of truth.
    const next = Array.from(native.value.options).map((option): SelectOption => {
        const group = option.parentElement instanceof HTMLOptGroupElement ? option.parentElement : null;
        return {
            value: (option as HTMLOptionElement & { _value?: string | number })._value ?? option.value,
            label: option.label,
            disabled: option.disabled || !!group?.disabled,
            badge: props.options?.find((item) => String(item.id) === option.value)?.badge,
            group: group?.label,
        };
    });
    if (JSON.stringify(next) !== JSON.stringify(choices.value)) choices.value = next;
    native.value.value = String(currentValue.value ?? '');
}

function updatePosition(): void {
    if (!isOpen.value || !trigger.value) return;
    if (!trigger.value.getClientRects().length) {
        close();
        return;
    }

    const viewport = window.visualViewport;
    position.value = selectMenuPosition(
        trigger.value.getBoundingClientRect(),
        {
            width: viewport?.width ?? window.innerWidth,
            height: viewport?.height ?? window.innerHeight,
            top: viewport?.offsetTop ?? 0,
            left: viewport?.offsetLeft ?? 0,
        },
        menu.value?.scrollHeight || 320,
    );
}

function scrollActiveIntoView(): void {
    void nextTick(() => {
        if (activeIndex.value >= 0) document.getElementById(`${listId}-${activeIndex.value}`)?.scrollIntoView({ block: 'nearest' });
    });
}

async function open(direction: 1 | -1 = 1): Promise<void> {
    if (props.disabled || isOpen.value) return;
    syncOptions();
    query.value = '';
    isOpen.value = true;
    const index = filtered.value.findIndex((option) => !option.disabled && String(option.value) === String(currentValue.value ?? ''));
    activeIndex.value = index >= 0 ? index : nextSelectOption(filtered.value, -1, direction);
    updatePosition();
    await nextTick();
    updatePosition();
    if (searchable.value) searchInput.value?.focus({ preventScroll: true });
    scrollActiveIntoView();
}

function close(restoreFocus = false): void {
    isOpen.value = false;
    query.value = '';
    typeahead = '';
    if (restoreFocus) trigger.value?.focus({ preventScroll: true });
}

function onNativeChange(event: Event): void {
    const option = choices.value.find((item) => String(item.value) === native.value?.value);
    emit('update:modelValue', option?.value ?? native.value?.value ?? '');
    emit('change', event);
    invalid.value = false;
}

function selectOption(option: SelectOption): void {
    if (props.disabled || option.disabled || !native.value) return;
    native.value.value = String(option.value);
    if (String(currentValue.value ?? '') !== String(option.value)) native.value.dispatchEvent(new Event('change', { bubbles: true }));
    close(true);
}

function clearSelection(): void {
    if (props.disabled || !native.value) return;
    native.value.value = '';
    native.value.dispatchEvent(new Event('change', { bubbles: true }));
    close(true);
}

function move(direction: 1 | -1): void {
    activeIndex.value = nextSelectOption(filtered.value, activeIndex.value, direction);
    scrollActiveIntoView();
}

async function onKeydown(event: KeyboardEvent): Promise<void> {
    if (props.disabled || event.isComposing) return;
    const searching = event.target === searchInput.value;

    if (event.key === 'Escape' && isOpen.value) {
        event.preventDefault();
        event.stopPropagation();
        close(true);
    } else if (event.key === 'Tab' && isOpen.value) {
        if (searching) trigger.value?.focus({ preventScroll: true });
        close();
    } else if (['ArrowDown', 'ArrowUp'].includes(event.key)) {
        event.preventDefault();
        const direction = event.key === 'ArrowDown' ? 1 : -1;
        if (!isOpen.value) await open(direction);
        else move(direction);
    } else if (['Home', 'End'].includes(event.key) && !searching) {
        event.preventDefault();
        await open();
        activeIndex.value = nextSelectOption(filtered.value, -1, event.key === 'Home' ? 1 : -1);
        scrollActiveIntoView();
    } else if (event.key === 'Enter' || (event.key === ' ' && !searching)) {
        event.preventDefault();
        if (!isOpen.value) await open();
        else if (filtered.value[activeIndex.value]) selectOption(filtered.value[activeIndex.value]);
    } else if (!searching && event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
        event.preventDefault();
        await open();
        if (searchable.value) {
            query.value += event.key;
        } else {
            typeahead = event.timeStamp - lastTypedAt > 700 ? event.key : typeahead + event.key;
            lastTypedAt = event.timeStamp;
            const repeated = [...typeahead].every((character) => character === typeahead[0]);
            const text = normalizeSelectSearch(repeated ? event.key : typeahead);
            const start = repeated ? activeIndex.value + 1 : 0;
            for (let step = 0; step < filtered.value.length; step++) {
                const index = (start + step) % filtered.value.length;
                if (!filtered.value[index].disabled && normalizeSelectSearch(filtered.value[index].label).startsWith(text)) {
                    activeIndex.value = index;
                    break;
                }
            }
            scrollActiveIntoView();
        }
    }
}

function onOutsidePointer(event: PointerEvent): void {
    const target = event.target as Node;
    if (isOpen.value && !menu.value?.contains(target) && !trigger.value?.parentElement?.contains(target)) close();
}

function onFocusChange(event: FocusEvent): void {
    const target = event.target as Node;
    if (isOpen.value && !menu.value?.contains(target) && !trigger.value?.parentElement?.contains(target)) close();
}

function onScroll(event: Event): void {
    if (menu.value?.contains(event.target as Node)) return;
    updatePosition();
}

watch(query, () => {
    activeIndex.value = nextSelectOption(filtered.value, -1, 1);
    scrollActiveIntoView();
    void nextTick(updatePosition);
});
watch(filtered, (items) => {
    if (!isOpen.value) return;
    if (!items[activeIndex.value] || items[activeIndex.value].disabled) activeIndex.value = nextSelectOption(items, -1, 1);
    void nextTick(updatePosition);
});
watch(
    () => props.disabled,
    (disabled) => {
        if (disabled) close();
    },
);
watch(currentValue, () => {
    invalid.value = false;
    void nextTick(syncOptions);
});

onMounted(() => {
    syncOptions();
    document.addEventListener('pointerdown', onOutsidePointer);
    document.addEventListener('focusin', onFocusChange);
    document.addEventListener('scroll', onScroll, true);
    window.addEventListener('resize', updatePosition);
    window.visualViewport?.addEventListener('resize', updatePosition);
    window.visualViewport?.addEventListener('scroll', updatePosition);
    observer = new ResizeObserver(updatePosition);
    if (trigger.value) observer.observe(trigger.value);
});
onUpdated(syncOptions);
onBeforeUnmount(() => {
    observer?.disconnect();
    document.removeEventListener('pointerdown', onOutsidePointer);
    document.removeEventListener('focusin', onFocusChange);
    document.removeEventListener('scroll', onScroll, true);
    window.removeEventListener('resize', updatePosition);
    window.visualViewport?.removeEventListener('resize', updatePosition);
    window.visualViewport?.removeEventListener('scroll', updatePosition);
});
</script>

<template>
    <div :class="cn('relative min-w-0', attrs.class as string)" :style="attrs.style as string" data-custom-select>
        <label v-if="label" :for="triggerId()" class="mb-2 block text-sm font-semibold text-gray-700 dark:text-gray-200">{{ label }}</label>
        <div class="relative">
            <button
                :id="triggerId()"
                ref="trigger"
                v-bind="triggerAttrs()"
                type="button"
                role="combobox"
                aria-haspopup="listbox"
                :aria-label="accessibleLabel()"
                :aria-expanded="isOpen"
                :aria-controls="isOpen ? listId : undefined"
                :aria-activedescendant="searchable ? undefined : activeId"
                :aria-required="required || undefined"
                :aria-invalid="!!errorMessage || undefined"
                :aria-describedby="describedBy()"
                :disabled="disabled"
                :title="(attrs.title as string) || selected?.label"
                :class="
                    cn(
                        'flex w-full cursor-pointer items-center gap-2 rounded-md border border-slate-300 bg-white px-3 text-left text-sm font-semibold text-slate-900 shadow-sm transition-colors hover:border-slate-400 focus-visible:border-primary focus-visible:ring-2 focus-visible:ring-primary/20 focus-visible:outline-none disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-400 disabled:opacity-70 dark:border-[color:var(--color-border-dark)] dark:bg-[color:var(--color-surface-dark-soft)] dark:text-gray-100 dark:hover:border-primary-light dark:disabled:text-slate-500',
                        size === 'sm' ? 'h-8 text-xs' : size === 'lg' ? 'h-12' : 'h-[42px]',
                        isOpen && 'border-primary ring-2 ring-primary/15',
                        !!errorMessage && 'border-red-500',
                        clearable && selected && currentValue !== '' && 'pr-16',
                        triggerClass,
                    )
                "
                data-custom-select-trigger
                @click="isOpen ? close() : open()"
                @keydown="onKeydown"
                @blur="emit('blur', $event)"
            >
                <span
                    class="min-w-0 flex-1 truncate"
                    :class="!selected || (selected.disabled && selected.value === '') ? 'text-slate-400 dark:text-slate-500' : ''"
                    >{{ selected?.label || placeholder }}</span
                >
                <span
                    v-if="selected?.badge"
                    class="shrink-0 rounded border border-slate-200 bg-slate-50 px-1.5 text-[11px] text-slate-600 dark:border-green-900 dark:bg-green-950 dark:text-slate-300"
                    >{{ selected.badge }}</span
                >
                <svg
                    class="size-4 shrink-0 text-slate-400 transition-transform"
                    :class="{ 'rotate-180': isOpen }"
                    viewBox="0 0 24 24"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="2"
                    aria-hidden="true"
                >
                    <path stroke-linecap="round" stroke-linejoin="round" d="m6 9 6 6 6-6" />
                </svg>
            </button>
            <button
                v-if="clearable && selected && currentValue !== ''"
                type="button"
                :disabled="disabled"
                :aria-label="`Clear ${accessibleLabel()}`"
                title="Clear selection"
                class="absolute top-1/2 right-8 -translate-y-1/2 rounded p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-700 dark:hover:bg-green-900 dark:hover:text-white"
                @click="clearSelection"
            >
                <svg class="size-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path stroke-linecap="round" d="M18 6 6 18M6 6l12 12" />
                </svg>
            </button>
        </div>
        <select
            ref="native"
            :value="currentValue ?? ''"
            :name="name"
            :form="attrs.form as string"
            :required="required"
            :disabled="disabled"
            hidden
            aria-hidden="true"
            tabindex="-1"
            class="pointer-events-none sr-only"
            @change="onNativeChange"
            @focus="trigger?.focus()"
            @invalid.prevent="
                invalid = true;
                trigger?.focus();
            "
        >
            <template v-if="props.options">
                <option v-if="!props.options.some((option) => option.id === '')" value="" disabled>{{ props.placeholder }}</option>
                <option v-for="option in props.options" :key="option.id" :value="option.id" :disabled="option.disabled">{{ option.name }}</option>
            </template>
            <slot v-else />
        </select>
        <p v-if="errorMessage" :id="`${uid}-error`" class="mt-1.5 text-xs text-red-600 dark:text-red-400">{{ errorMessage }}</p>

        <Teleport to="body">
            <div
                v-if="isOpen"
                ref="menu"
                data-custom-select-menu
                :style="menuStyle"
                class="fixed z-[1100] flex flex-col overflow-hidden rounded-md border border-slate-200 bg-white shadow-lg shadow-slate-900/10 dark:border-[color:var(--color-border-dark)] dark:bg-[color:var(--color-surface-dark-soft)] dark:shadow-black/30"
                @keydown="onKeydown"
            >
                <div v-if="searchable" class="shrink-0 border-b border-slate-100 p-2 dark:border-[color:var(--color-border-dark)]">
                    <input
                        ref="searchInput"
                        v-model="query"
                        type="search"
                        role="combobox"
                        aria-autocomplete="list"
                        :aria-label="`Search ${accessibleLabel()}`"
                        :aria-controls="listId"
                        :aria-activedescendant="activeId"
                        aria-expanded="true"
                        autocomplete="off"
                        spellcheck="false"
                        placeholder="Search options..."
                        class="h-9 rounded border-slate-200 px-2.5 py-1.5 text-base shadow-none focus:ring-1 sm:text-sm dark:border-[color:var(--color-border-dark)]"
                    />
                </div>
                <ul :id="listId" role="listbox" :aria-label="accessibleLabel()" class="min-h-0 overflow-y-auto overscroll-contain p-1">
                    <li
                        v-if="!filtered.length"
                        role="presentation"
                        class="px-3 py-5 text-center text-sm font-medium text-slate-500"
                        aria-live="polite"
                    >
                        {{ query ? 'No matching options' : 'No options available' }}
                    </li>
                    <template v-for="(option, index) in filtered" :key="`${typeof option.value}:${option.value}`">
                        <li
                            v-if="option.group && option.group !== filtered[index - 1]?.group"
                            role="presentation"
                            class="px-3 pt-2.5 pb-1 text-xs font-bold text-slate-500"
                        >
                            {{ option.group }}
                        </li>
                        <li
                            :id="`${listId}-${index}`"
                            role="option"
                            :aria-selected="String(option.value) === String(currentValue ?? '')"
                            :aria-disabled="option.disabled || undefined"
                            :class="
                                cn(
                                    'flex min-h-10 cursor-pointer items-center gap-2 rounded px-3 py-2 text-sm font-medium text-slate-700 dark:text-gray-200',
                                    index === activeIndex && !option.disabled && 'bg-slate-100 text-slate-950 dark:bg-green-900/45 dark:text-white',
                                    String(option.value) === String(currentValue ?? '') &&
                                        'bg-primary/5 font-semibold text-primary dark:bg-primary/15 dark:text-green-300',
                                    option.disabled && 'cursor-not-allowed opacity-40',
                                )
                            "
                            @pointermove="!option.disabled && (activeIndex = index)"
                            @mousedown.prevent
                            @click="selectOption(option)"
                        >
                            <span class="min-w-0 flex-1 [overflow-wrap:anywhere]">{{ option.label }}</span>
                            <span v-if="option.badge" class="shrink-0 rounded border border-slate-200 px-1.5 text-[11px] dark:border-green-900">{{
                                option.badge
                            }}</span>
                            <svg
                                v-if="String(option.value) === String(currentValue ?? '')"
                                class="size-4 shrink-0 text-primary dark:text-green-300"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2"
                                aria-hidden="true"
                            >
                                <path stroke-linecap="round" stroke-linejoin="round" d="m5 12 4 4L19 6" />
                            </svg>
                        </li>
                    </template>
                </ul>
            </div>
        </Teleport>
    </div>
</template>
