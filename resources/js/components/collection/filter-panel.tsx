import { tagDot } from '@/components/cards/tag-chip';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { cn } from '@/lib/utils';
import type { FormOptions, Option } from '@/types';

export type SportOption = Option & { count: number };

export type CollectionFilters = Partial<{
    sport: string;
    year_from: string;
    year_to: string;
    set: string;
    player: string;
    team: string;
    tag: string[];
    location: string;
    status: string[];
    grader: string;
    graded: string;
    rookie: string;
    autograph: string;
    memorabilia: string;
    numbered: string;
    min_value: string;
    max_value: string;
    has_image: string;
    has_value: string;
    sort: string;
}>;

function Section({
    title,
    children,
}: {
    title: string;
    children: React.ReactNode;
}) {
    return (
        <fieldset className="space-y-2 border-b pb-4 last:border-0">
            <legend className="mb-2 text-sm font-semibold">{title}</legend>
            {children}
        </fieldset>
    );
}

/**
 * Radix Select can't hold an empty value, so "any" stands in for a cleared filter.
 */
const ANY = '__any';

type FilterSelectItem = { value: string; label: string; depth?: number };

function FilterSelect({
    value,
    onChange,
    label,
    anyLabel,
    items,
}: {
    value: string | undefined;
    onChange: (value: string) => void;
    label: string;
    anyLabel: string;
    items: FilterSelectItem[];
}) {
    return (
        <Select
            value={value || ANY}
            onValueChange={(next) => onChange(next === ANY ? '' : next)}
        >
            <SelectTrigger aria-label={label} className="w-full bg-card">
                <SelectValue />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value={ANY}>{anyLabel}</SelectItem>
                {items.map((item) => (
                    <SelectItem
                        key={item.value}
                        value={item.value}
                        style={
                            item.depth
                                ? {
                                      paddingLeft: `${0.5 + item.depth * 0.75}rem`,
                                  }
                                : undefined
                        }
                    >
                        {item.label}
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

function ToggleChip({
    active,
    onClick,
    children,
}: {
    active: boolean;
    onClick: () => void;
    children: React.ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            className={cn(
                'rounded-full border px-2.5 py-1 text-sm transition-colors',
                active
                    ? 'border-primary bg-primary text-primary-foreground'
                    : 'bg-card hover:bg-accent',
            )}
        >
            {children}
        </button>
    );
}

export function FilterPanel({
    filters,
    options,
    sets,
    sports,
    onChange,
}: {
    filters: CollectionFilters;
    options: FormOptions;
    sets: Option[];
    sports: SportOption[];
    onChange: (next: CollectionFilters) => void;
}) {
    const set = (
        key: keyof CollectionFilters,
        value: string | string[] | undefined,
    ) => onChange({ ...filters, [key]: value === '' ? undefined : value });

    const toggleArray = (key: 'tag' | 'status', value: string) => {
        const current = filters[key] ?? [];
        const next = current.includes(value)
            ? current.filter((entry) => entry !== value)
            : [...current.filter((entry) => entry !== 'all'), value];
        set(key, next.length ? next : undefined);
    };

    const flag = (
        key: 'rookie' | 'autograph' | 'memorabilia' | 'numbered',
        label: string,
    ) => (
        <ToggleChip
            active={filters[key] === '1'}
            onClick={() => set(key, filters[key] === '1' ? undefined : '1')}
        >
            {label}
        </ToggleChip>
    );

    return (
        <div className="space-y-4">
            <Section title="Status">
                <div className="flex flex-wrap gap-1.5">
                    <ToggleChip
                        active={!filters.status?.length}
                        onClick={() => set('status', undefined)}
                    >
                        In hand
                    </ToggleChip>
                    {options.statuses.map((status) => (
                        <ToggleChip
                            key={status.value}
                            active={
                                filters.status?.includes(status.value) ?? false
                            }
                            onClick={() => toggleArray('status', status.value)}
                        >
                            {status.label}
                        </ToggleChip>
                    ))}
                    <ToggleChip
                        active={filters.status?.includes('all') ?? false}
                        onClick={() => set('status', ['all'])}
                    >
                        Everything
                    </ToggleChip>
                </div>
            </Section>

            <Section title="Card">
                <div className="flex flex-wrap gap-1.5">
                    {flag('rookie', 'Rookies')}
                    {flag('autograph', 'Autos')}
                    {flag('memorabilia', 'Relics')}
                    {flag('numbered', 'Numbered')}
                </div>
            </Section>

            <Section title="Sport">
                <FilterSelect
                    value={filters.sport}
                    onChange={(value) => set('sport', value)}
                    label="Sport"
                    anyLabel="Any sport"
                    items={sports.map((sport) => ({
                        value: sport.value,
                        label: `${sport.label} (${sport.count.toLocaleString()})`,
                    }))}
                />
            </Section>

            <Section title="Year">
                <div className="flex items-center gap-2">
                    <Input
                        inputMode="numeric"
                        placeholder="From"
                        defaultValue={filters.year_from ?? ''}
                        onBlur={(event) => set('year_from', event.target.value)}
                        aria-label="Year from"
                    />
                    <span className="text-muted-foreground">–</span>
                    <Input
                        inputMode="numeric"
                        placeholder="To"
                        defaultValue={filters.year_to ?? ''}
                        onBlur={(event) => set('year_to', event.target.value)}
                        aria-label="Year to"
                    />
                </div>
            </Section>

            {sets.length > 0 && (
                <Section title="Set">
                    <FilterSelect
                        value={filters.set}
                        onChange={(value) => set('set', value)}
                        label="Set"
                        anyLabel="Any set"
                        items={sets}
                    />
                </Section>
            )}

            <Section title="Condition">
                <div className="flex flex-wrap gap-1.5">
                    <ToggleChip
                        active={filters.graded === 'graded'}
                        onClick={() =>
                            set(
                                'graded',
                                filters.graded === 'graded'
                                    ? undefined
                                    : 'graded',
                            )
                        }
                    >
                        Graded
                    </ToggleChip>
                    <ToggleChip
                        active={filters.graded === 'raw'}
                        onClick={() =>
                            set(
                                'graded',
                                filters.graded === 'raw' ? undefined : 'raw',
                            )
                        }
                    >
                        Raw
                    </ToggleChip>
                </div>
                <FilterSelect
                    value={filters.grader}
                    onChange={(value) => set('grader', value)}
                    label="Grader"
                    anyLabel="Any grader"
                    items={options.graders}
                />
            </Section>

            {options.tags.length > 0 && (
                <Section title="Tags">
                    <div className="flex flex-wrap gap-1.5">
                        {options.tags.map((tag) => (
                            <ToggleChip
                                key={tag.id}
                                active={
                                    filters.tag?.includes(String(tag.id)) ??
                                    false
                                }
                                onClick={() =>
                                    toggleArray('tag', String(tag.id))
                                }
                            >
                                <span
                                    className={cn(
                                        'mr-1.5 inline-block size-2 rounded-full',
                                        tagDot[tag.color] ?? tagDot.slate,
                                    )}
                                />
                                {tag.name}
                            </ToggleChip>
                        ))}
                    </div>
                </Section>
            )}

            <Section title="Storage">
                <FilterSelect
                    value={filters.location}
                    onChange={(value) => set('location', value)}
                    label="Storage location"
                    anyLabel="Anywhere"
                    items={[
                        { value: 'none', label: 'Not placed yet' },
                        ...options.locations.map((location) => ({
                            value: String(location.id),
                            label: location.name,
                            depth: location.depth,
                        })),
                    ]}
                />
            </Section>

            <Section title="Value">
                <div className="flex items-center gap-2">
                    <Input
                        inputMode="decimal"
                        placeholder="$ min"
                        defaultValue={filters.min_value ?? ''}
                        onBlur={(event) => set('min_value', event.target.value)}
                        aria-label="Minimum value"
                    />
                    <span className="text-muted-foreground">–</span>
                    <Input
                        inputMode="decimal"
                        placeholder="$ max"
                        defaultValue={filters.max_value ?? ''}
                        onBlur={(event) => set('max_value', event.target.value)}
                        aria-label="Maximum value"
                    />
                </div>
            </Section>
        </div>
    );
}
