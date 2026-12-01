import { Plus } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { Input } from '@/components/ui/input';
import { useLookup } from '@/hooks/use-lookup';
import { cn } from '@/lib/utils';
import { suggestions as suggestionsRoute } from '@/routes';

/**
 * Free-text fields that work like categories. Keep in step with ExistingNames::FIELDS
 * (plus "parallel", which needs a set).
 */
export type SuggestionField =
    | 'parallel'
    | 'tag'
    | 'purchase_source'
    | 'manufacturer'
    | 'player'
    | 'team'
    | 'subset'
    | 'service_level'
    | 'buyer'
    | 'comp_source';

type Props = Omit<
    React.ComponentProps<'input'>,
    'value' | 'defaultValue' | 'onChange'
> & {
    field: SuggestionField;
    /** For "parallel": the set whose parallels to suggest. */
    setId?: number | null;
    /** Prefer this sport's spelling in "Did you mean…?" (players, teams). */
    sport?: string | null;
    /** Controlled value; leave out (with `defaultValue`) inside an uncontrolled <Form>. */
    value?: string;
    defaultValue?: string | null;
    onChange?: (value: string) => void;
    /** Called when a suggestion is chosen; by default it replaces the text. */
    onPick?: (value: string) => void;
    /** Values to leave out of the list, e.g. tags already on the card. */
    exclude?: string[];
    /**
     * For a field holding several values (tags "PC, Flip", players "Jordan / Pippen"):
     * suggest and complete only the part after the last separator.
     */
    separator?: ',' | '/';
    /** Render a bare input (for embedding inside another control). */
    bare?: boolean;
};

/**
 * A text input that suggests values already used in this field as you type: ones that start
 * with what you typed first, then the most used. Anything new can still be typed in. When the
 * typed text matches an existing value apart from capitalization, it takes that spelling.
 */
export function SuggestInput({
    field,
    setId = null,
    sport = null,
    value: controlledValue,
    defaultValue,
    onChange,
    onPick,
    exclude = [],
    separator,
    bare = false,
    className,
    onKeyDown,
    onFocus,
    onBlur,
    ...inputProps
}: Props) {
    const listId = useId();
    const input = useRef<HTMLInputElement>(null);
    const [ownValue, setOwnValue] = useState(defaultValue ?? '');
    const [open, setOpen] = useState(false);
    const [highlighted, setHighlighted] = useState(-1);
    const value = controlledValue ?? ownValue;

    // Inside an uncontrolled <Form> that resets after saving, clear along with it.
    useEffect(() => {
        const form = input.current?.form;

        if (!form || controlledValue !== undefined) {
            return;
        }

        const reset = () => setOwnValue(defaultValue ?? '');
        form.addEventListener('reset', reset);

        return () => form.removeEventListener('reset', reset);
    }, [controlledValue, defaultValue]);

    const parts = separator ? value.split(separator) : [value];
    const earlier = parts
        .slice(0, -1)
        .map((part) => part.trim())
        .filter(Boolean);
    const typed = (parts[parts.length - 1] ?? '').trim();
    const glue = separator === ',' ? ', ' : ` ${separator} `;

    const { data } = useLookup<{ suggestions: string[]; close: string[] }>(
        open && (field !== 'parallel' || setId !== null)
            ? suggestionsRoute.url(field, {
                  query: {
                      q: typed,
                      ...(setId !== null ? { set: setId } : {}),
                      ...(sport ? { sport } : {}),
                  },
              })
            : null,
        120,
    );

    const excluded = new Set(
        [...exclude, ...earlier].map((entry) => entry.toLowerCase()),
    );
    const matches = (data?.suggestions ?? []).filter(
        (option) => !excluded.has(option.toLowerCase()),
    );
    const nearMisses = (data?.close ?? []).filter(
        (option) => !excluded.has(option.toLowerCase()),
    );
    const options = [...matches, ...nearMisses];
    const exactMatch = matches.find(
        (option) => option.toLowerCase() === typed.toLowerCase(),
    );
    const isNew = typed !== '' && exactMatch === undefined;
    const showList = open && (options.length > 0 || isNew);

    function setValue(next: string) {
        if (controlledValue === undefined) {
            setOwnValue(next);
        }

        onChange?.(next);
    }

    function pick(option: string) {
        setHighlighted(-1);

        if (onPick) {
            onPick(option);

            return;
        }

        if (separator) {
            // Comma lists usually go on (more tags); a "/" list is usually done.
            setValue(
                [...earlier, option].join(glue) +
                    (separator === ',' ? glue : ''),
            );

            if (separator === ',') {
                return;
            }
        } else {
            setValue(option);
        }

        setOpen(false);
    }

    function handleKeyDown(event: React.KeyboardEvent<HTMLInputElement>) {
        if (showList && event.key === 'ArrowDown') {
            event.preventDefault();
            event.stopPropagation();
            setHighlighted((current) =>
                Math.min(current + 1, options.length - 1),
            );

            return;
        }

        if (showList && event.key === 'ArrowUp') {
            event.preventDefault();
            event.stopPropagation();
            setHighlighted((current) => Math.max(current - 1, -1));

            return;
        }

        if (event.key === 'Escape' && showList) {
            event.preventDefault();
            event.stopPropagation();
            setOpen(false);

            return;
        }

        // Picking with Enter mustn't also submit a form or add a Quick add row.
        if (event.key === 'Enter' && showList && options[highlighted]) {
            event.preventDefault();
            event.stopPropagation();
            pick(options[highlighted]);

            return;
        }

        onKeyDown?.(event);
    }

    /** The bare input sits borderless inside a composite control, like the tag box. */
    const Control = bare ? 'input' : Input;

    return (
        <div className={cn('relative', bare ? 'min-w-32 flex-1' : 'w-full')}>
            <Control
                {...inputProps}
                ref={input}
                value={value}
                autoComplete="off"
                role="combobox"
                aria-autocomplete="list"
                aria-expanded={showList}
                aria-controls={listId}
                aria-activedescendant={
                    highlighted >= 0 ? `${listId}-${highlighted}` : undefined
                }
                onChange={(event) => {
                    setValue(event.target.value);
                    setOpen(true);
                    setHighlighted(-1);
                }}
                onFocus={(event) => {
                    setOpen(true);
                    onFocus?.(event);
                }}
                onBlur={(event) => {
                    setOpen(false);

                    if (exactMatch && exactMatch !== typed) {
                        setValue(
                            separator
                                ? [...earlier, exactMatch].join(glue)
                                : exactMatch,
                        );
                    }

                    onBlur?.(event);
                }}
                onKeyDown={handleKeyDown}
                className={cn(
                    bare && 'w-full bg-transparent outline-none',
                    className,
                )}
            />
            {showList && (
                <ul
                    id={listId}
                    role="listbox"
                    className="absolute top-full left-0 z-50 mt-1 max-h-64 w-full min-w-48 overflow-auto rounded-md border bg-popover p-1 text-sm text-popover-foreground shadow-md"
                >
                    {options.map((option, index) => (
                        <li
                            key={option}
                            id={`${listId}-${index}`}
                            role="option"
                            aria-selected={index === highlighted}
                            onMouseDown={(event) => {
                                event.preventDefault();
                                pick(option);
                            }}
                            onMouseEnter={() => setHighlighted(index)}
                            className={cn(
                                'cursor-pointer rounded-sm px-2 py-2',
                                index === highlighted && 'bg-accent',
                                index === matches.length &&
                                    index > 0 &&
                                    'mt-1 border-t',
                            )}
                        >
                            {index < matches.length ? (
                                <Highlight text={option} typed={typed} />
                            ) : (
                                <span>
                                    Did you mean{' '}
                                    <strong className="font-semibold">
                                        {option}
                                    </strong>
                                    ?
                                </span>
                            )}
                        </li>
                    ))}
                    {isNew && (
                        <li
                            role="presentation"
                            className={cn(
                                'flex items-center gap-1.5 px-2 py-2 text-muted-foreground',
                                options.length > 0 && 'border-t',
                            )}
                        >
                            <Plus className="size-3.5" />
                            New: “{typed}”
                        </li>
                    )}
                </ul>
            )}
        </div>
    );
}

/**
 * The suggestion with the typed part in bold.
 */
function Highlight({ text, typed }: { text: string; typed: string }) {
    const start =
        typed === '' ? -1 : text.toLowerCase().indexOf(typed.toLowerCase());

    if (start === -1) {
        return <>{text}</>;
    }

    return (
        <>
            {text.slice(0, start)}
            <strong className="font-semibold">
                {text.slice(start, start + typed.length)}
            </strong>
            {text.slice(start + typed.length)}
        </>
    );
}
