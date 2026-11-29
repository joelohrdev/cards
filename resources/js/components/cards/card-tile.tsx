import { Link } from '@inertiajs/react';
import { Check, Layers } from 'lucide-react';
import { useState } from 'react';
import { CardArt } from '@/components/cards/card-art';
import { CardFlags } from '@/components/cards/card-flags';
import { CopiesDialog } from '@/components/cards/copies-dialog';
import { CopyGradeBadge } from '@/components/cards/copy-grade-badge';
import { GradeBadge } from '@/components/cards/grade-badge';
import { money } from '@/lib/format';
import { cn } from '@/lib/utils';
import collection from '@/routes/collection';
import type { CollectionItem } from '@/types';

/**
 * Tilts for the copies fanned out behind a stacked tile, nearest first. The
 * cards in a stack are drawn smaller and pivot on their bottom-left corner,
 * so even the widest tilt stays inside the tile.
 */
const FAN = [
    'rotate-[2.5deg] group-hover:rotate-[4deg]',
    'rotate-[5deg] group-hover:rotate-[7deg]',
];

/**
 * A card in the collection grid. Selection mode turns the tile into a toggle.
 *
 * Given more than one copy of the card, the tile fans the others out behind
 * the best-graded one and opens all of them side by side for grading.
 */
export function CardTile({
    item,
    copies,
    selected = false,
    selecting = false,
    onToggle,
}: {
    item: CollectionItem;
    copies?: CollectionItem[];
    selected?: boolean;
    selecting?: boolean;
    onToggle?: (item: CollectionItem, event: React.MouseEvent) => void;
}) {
    const [comparing, setComparing] = useState(false);
    const stacked = !selecting && copies !== undefined && copies.length > 1;
    const behind = stacked
        ? copies.filter((copy) => copy.id !== item.id).slice(0, FAN.length)
        : [];

    const body = (
        <>
            <div className={cn('relative', stacked && 'aspect-[5/7]')}>
                {behind
                    .map((copy, index) => (
                        <div
                            key={copy.id}
                            aria-hidden
                            className={cn(
                                'absolute bottom-0 left-0 w-[88%] origin-bottom-left shadow-md brightness-90 transition-transform duration-300 ease-out',
                                FAN[index],
                            )}
                        >
                            <CardArt item={copy} />
                        </div>
                    ))
                    .reverse()}
                <div
                    className={cn(
                        'relative',
                        stacked && 'absolute bottom-0 left-0 w-[88%]',
                    )}
                >
                    <CardArt
                        item={item}
                        className={cn(stacked && 'shadow-lg')}
                    />
                    <GradeBadge item={item} className="absolute top-2 left-2" />
                    {!selecting && !selected && (
                        <CopyGradeBadge
                            grade={item.copy_grade}
                            className="absolute top-2 right-2"
                        />
                    )}
                    {stacked && (
                        <span className="absolute bottom-2 left-2 inline-flex items-center gap-1 rounded-sm bg-foreground/85 px-1.5 py-0.5 text-[0.7rem] font-semibold text-background">
                            <Layers className="size-3" />
                            {copies.length} copies
                        </span>
                    )}
                    {item.status !== 'owned' && (
                        <span className="absolute right-2 bottom-2 rounded-sm bg-foreground/85 px-1.5 py-0.5 text-[0.7rem] font-semibold text-background">
                            {item.status_label}
                        </span>
                    )}
                    {(selecting || selected) && (
                        <span
                            className={cn(
                                'absolute top-2 right-2 flex size-6 items-center justify-center rounded-full border-2 border-white shadow',
                                selected
                                    ? 'bg-primary text-primary-foreground'
                                    : 'bg-black/30',
                            )}
                        >
                            {selected && (
                                <Check className="size-3.5" strokeWidth={3} />
                            )}
                        </span>
                    )}
                </div>
            </div>
            <div className="mt-2 space-y-0.5 px-0.5">
                <div className="flex items-start justify-between gap-2">
                    <p className="line-clamp-1 font-display text-[1.05rem] leading-tight font-semibold">
                        {item.card.name}
                    </p>
                    <p className="text-sm font-semibold tabular">
                        {money(item.estimated_value, '')}
                    </p>
                </div>
                <p className="line-clamp-1 text-xs text-muted-foreground">
                    {item.card.set.full_name}{' '}
                    <span className="text-foreground/80">
                        #{item.card.number}
                    </span>
                </p>
                <div className="flex min-h-5 flex-wrap items-center gap-1 pt-0.5">
                    {item.parallel && (
                        <span className="text-xs font-medium text-foreground/80">
                            {item.parallel.name}
                        </span>
                    )}
                    <CardFlags
                        card={item.card}
                        printRun={item.print_run}
                        serialNumber={item.serial_number}
                    />
                </div>
            </div>
        </>
    );

    const tileClass = cn(
        'group block rounded-lg p-2 text-left transition-colors outline-none hover:bg-card focus-visible:ring-2 focus-visible:ring-ring',
        selected && 'bg-primary/10 ring-2 ring-primary hover:bg-primary/10',
    );

    if (stacked) {
        return (
            <>
                <button
                    type="button"
                    className={cn(tileClass, 'w-full')}
                    onClick={() => setComparing(true)}
                    aria-label={`${copies.length} copies of ${item.title}`}
                >
                    {body}
                </button>
                <CopiesDialog
                    copies={copies}
                    open={comparing}
                    onOpenChange={setComparing}
                />
            </>
        );
    }

    if (selecting) {
        return (
            <button
                type="button"
                className={cn(tileClass, 'w-full')}
                onClick={(event) => onToggle?.(item, event)}
                aria-pressed={selected}
            >
                {body}
            </button>
        );
    }

    return (
        <Link
            href={collection.show(item.id)}
            className={tileClass}
            prefetch="hover"
        >
            {body}
        </Link>
    );
}
