import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { CardArt } from '@/components/cards/card-art';
import { COPY_GRADE_COLORS } from '@/components/cards/copy-grade-badge';
import { GradeBadge } from '@/components/cards/grade-badge';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { COPY_GRADES } from '@/lib/copies';
import { cn } from '@/lib/utils';
import collection from '@/routes/collection';
import type { CollectionItem, CopyGrade } from '@/types';

/**
 * Every copy of a card side by side, each with an A–F letter, so the
 * collectors can tell each other which copies are worth sending to grade.
 */
export function CopiesDialog({
    copies,
    open,
    onOpenChange,
}: {
    copies: CollectionItem[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}) {
    const [saving, setSaving] = useState<number | null>(null);
    // Oldest copy first, so the order doesn't jump as letters are given.
    const ordered = [...copies].sort((a, b) => a.id - b.id);
    const first = ordered[0];

    function setGrade(copy: CollectionItem, grade: CopyGrade) {
        setSaving(copy.id);
        router.patch(
            collection.copyGrade(copy.id).url,
            { copy_grade: copy.copy_grade === grade ? null : grade },
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setSaving(null),
            },
        );
    }

    if (!first) {
        return null;
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-4xl">
                <DialogHeader>
                    <DialogTitle className="font-display text-2xl">
                        {ordered.length} copies of {first.title}
                    </DialogTitle>
                    <DialogDescription>
                        Give each copy a letter against the others. A is the
                        best of the bunch and the first to send for grading.
                    </DialogDescription>
                </DialogHeader>
                <div className="grid grid-cols-2 gap-4 sm:grid-cols-3 lg:grid-cols-4">
                    {ordered.map((copy) => (
                        <div key={copy.id} className="space-y-2">
                            <Link
                                href={collection.show(copy.id)}
                                className="relative block rounded-lg outline-none focus-visible:ring-2 focus-visible:ring-ring"
                            >
                                <CardArt
                                    item={{
                                        ...copy,
                                        image: copy.image_full ?? copy.image,
                                    }}
                                />
                                <GradeBadge
                                    item={copy}
                                    className="absolute top-2 left-2"
                                />
                            </Link>
                            <div className="flex items-center justify-between gap-2 text-xs text-muted-foreground">
                                <span className="truncate">
                                    {copy.sticker_code ?? `#${copy.id}`}
                                </span>
                                {copy.status !== 'owned' && (
                                    <span className="truncate">
                                        {copy.status_label}
                                    </span>
                                )}
                            </div>
                            <div
                                role="radiogroup"
                                aria-label={`Grade for copy ${copy.sticker_code ?? copy.id}`}
                                className="grid grid-cols-5 gap-1"
                            >
                                {COPY_GRADES.map((grade) => {
                                    const active = copy.copy_grade === grade;

                                    return (
                                        <button
                                            key={grade}
                                            type="button"
                                            role="radio"
                                            aria-checked={active}
                                            disabled={saving === copy.id}
                                            onClick={() =>
                                                setGrade(copy, grade)
                                            }
                                            className={cn(
                                                'h-8 rounded-md font-display text-sm font-bold transition-colors disabled:opacity-60',
                                                active
                                                    ? COPY_GRADE_COLORS[grade]
                                                    : 'bg-muted text-muted-foreground hover:bg-accent hover:text-foreground',
                                            )}
                                        >
                                            {grade}
                                        </button>
                                    );
                                })}
                            </div>
                        </div>
                    ))}
                </div>
            </DialogContent>
        </Dialog>
    );
}
