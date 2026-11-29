import { cn } from '@/lib/utils';
import type { CopyGrade } from '@/types';

export const COPY_GRADE_COLORS: Record<CopyGrade, string> = {
    A: 'bg-emerald-600 text-white',
    B: 'bg-lime-600 text-white',
    C: 'bg-amber-500 text-white',
    D: 'bg-orange-600 text-white',
    F: 'bg-red-600 text-white',
};

/**
 * The letter a copy was given against the other copies of its card.
 */
export function CopyGradeBadge({
    grade,
    className,
}: {
    grade: CopyGrade | null;
    className?: string;
}) {
    if (grade === null) {
        return null;
    }

    return (
        <span
            className={cn(
                'inline-flex size-6 items-center justify-center rounded-full font-display text-sm leading-none font-bold shadow ring-2 ring-white',
                COPY_GRADE_COLORS[grade],
                className,
            )}
            title={`Copy grade ${grade}`}
        >
            {grade}
        </span>
    );
}
