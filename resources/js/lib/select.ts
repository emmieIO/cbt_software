export type SelectOption = {
    value: string | number;
    label: string;
    disabled: boolean;
    badge?: string;
    group?: string;
};

export function normalizeSelectSearch(value: string): string {
    return value
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLocaleLowerCase()
        .trim();
}

export function filterSelectOptions(options: SelectOption[], query: string): SelectOption[] {
    const terms = normalizeSelectSearch(query).split(/\s+/).filter(Boolean);
    return options.filter((option) => {
        const text = normalizeSelectSearch(`${option.label} ${option.group ?? ''}`);
        return terms.every((term) => text.includes(term));
    });
}

export function nextSelectOption(options: SelectOption[], current: number, direction: 1 | -1): number {
    if (!options.length) return -1;
    let index = current < 0 ? (direction === 1 ? -1 : options.length) : current;
    for (let step = 0; step < options.length; step++) {
        index = (index + direction + options.length) % options.length;
        if (!options[index].disabled) return index;
    }
    return -1;
}

export function selectMenuPosition(
    trigger: { top: number; bottom: number; left: number; width: number },
    viewport: { width: number; height: number; top?: number; left?: number },
    menuHeight = 320,
): { top: number; left: number; width: number; maxHeight: number } {
    const edge = 8;
    const gap = 6;
    const start = viewport.top ?? 0;
    const leftEdge = (viewport.left ?? 0) + edge;
    const bottom = start + viewport.height - edge;
    const below = Math.max(0, bottom - trigger.bottom - gap);
    const above = Math.max(0, trigger.top - start - edge - gap);
    const openAbove = below < 180 && above > below;
    const maxHeight = Math.min(320, Math.max(48, openAbove ? above : below));
    const height = Math.min(menuHeight, maxHeight);
    const width = Math.min(Math.max(200, trigger.width), viewport.width - edge * 2);
    return {
        top: Math.max(start + edge, Math.min(openAbove ? trigger.top - gap - height : trigger.bottom + gap, bottom - height)),
        left: Math.max(leftEdge, Math.min(trigger.left, leftEdge + viewport.width - edge * 2 - width)),
        width,
        maxHeight,
    };
}
