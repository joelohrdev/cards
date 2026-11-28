import { router } from '@inertiajs/react';
import { Merge } from 'lucide-react';
import { useState } from 'react';
import { Field } from '@/components/kit/field';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useLookup } from '@/hooks/use-lookup';
import catalog from '@/routes/catalog';
import sets from '@/routes/sets';
import type { CardSetSummary } from '@/types';

/**
 * Move every card in a set into another set, for a set that was created by mistake: a subset
 * ("1968 Topps All-Star") or a second spelling ("1960 Topps Baseball") of a set that exists.
 */
export function MergeSetDialog({ set }: { set: CardSetSummary }) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState(String(set.year));
    const [into, setInto] = useState<CardSetSummary | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    const results = useLookup<{ sets: CardSetSummary[] }>(
        open && !into && query.trim().length >= 2
            ? catalog.lookup.sets.url({ query: { q: query.trim() } })
            : null,
    );
    const choices = (results.data?.sets ?? []).filter(
        (candidate) => candidate.id !== set.id,
    );

    function close(next: boolean) {
        setOpen(next);

        if (!next) {
            setInto(null);
            setError(null);
        }
    }

    function merge() {
        if (!into) {
            return;
        }

        router.post(
            sets.merge.store.url(set.id),
            { into: into.id },
            {
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onError: (errors) => setError(errors.into ?? null),
            },
        );
    }

    return (
        <>
            <Button variant="outline" onClick={() => setOpen(true)}>
                <Merge /> Move into another set
            </Button>
            <Dialog open={open} onOpenChange={close}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Move into another set</DialogTitle>
                        <DialogDescription>
                            For a set made by mistake, like a subset
                            (“All-Star”) or a second name for a set you already
                            have. Every card and copy here moves to the set you
                            choose, and {set.full_name} is deleted.
                        </DialogDescription>
                    </DialogHeader>

                    {into ? (
                        <div className="space-y-2 text-sm">
                            <p>
                                Move everything from{' '}
                                <strong>{set.full_name}</strong> into{' '}
                                <strong>{into.full_name}</strong>?
                            </p>
                            <p className="text-muted-foreground">
                                A card whose number is already in{' '}
                                {into.full_name} joins that card. The others are
                                added to it
                                {set.name
                                    ? `, marked with the subset “${set.name}”`
                                    : ''}
                                .
                            </p>
                            {error && (
                                <p className="text-destructive">{error}</p>
                            )}
                        </div>
                    ) : (
                        <div>
                            <Field label="Set to move into">
                                <Input
                                    value={query}
                                    onChange={(event) =>
                                        setQuery(event.target.value)
                                    }
                                    placeholder="Search sets, e.g. 1968 topps"
                                    autoFocus
                                />
                            </Field>
                            <ul className="mt-2 max-h-64 divide-y overflow-y-auto rounded-lg border bg-card empty:hidden">
                                {choices.map((candidate) => (
                                    <li key={candidate.id}>
                                        <button
                                            type="button"
                                            onClick={() => setInto(candidate)}
                                            className="flex w-full items-center justify-between px-3 py-2 text-left hover:bg-accent"
                                        >
                                            <span>{candidate.full_name}</span>
                                            <span className="text-xs text-muted-foreground">
                                                {candidate.sport_label}
                                            </span>
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}

                    <DialogFooter>
                        {into ? (
                            <>
                                <Button
                                    variant="ghost"
                                    onClick={() => setInto(null)}
                                >
                                    Choose another
                                </Button>
                                <Button onClick={merge} disabled={processing}>
                                    Move the cards
                                </Button>
                            </>
                        ) : (
                            <Button
                                variant="ghost"
                                onClick={() => close(false)}
                            >
                                Cancel
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
