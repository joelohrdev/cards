import type { CollectionItem, CopyGrade } from '@/types';

export const COPY_GRADES: CopyGrade[] = ['A', 'B', 'C', 'D', 'F'];

/**
 * Gather copies of the same card (and parallel) into one group, in the order
 * each card first appears. Within a group the best-graded copy comes first,
 * then the rest, ungraded copies last.
 */
export function groupCopies(items: CollectionItem[]): CollectionItem[][] {
    const groups = new Map<string, CollectionItem[]>();

    for (const item of items) {
        const key = copyGroupKey(item);
        groups.set(key, [...(groups.get(key) ?? []), item]);
    }

    return [...groups.values()].map((copies) =>
        [...copies].sort((a, b) => gradeRank(a) - gradeRank(b)),
    );
}

function gradeRank(item: CollectionItem): number {
    return item.copy_grade === null
        ? COPY_GRADES.length
        : COPY_GRADES.indexOf(item.copy_grade);
}

/**
 * What makes two items copies of each other: the same card in the same parallel.
 */
export function copyGroupKey(item: CollectionItem): string {
    return `${item.card.id}:${item.parallel?.id ?? ''}`;
}
