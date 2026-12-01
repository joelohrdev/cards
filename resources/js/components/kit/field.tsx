import { CheckIcon, ChevronDownIcon } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import {
    Command,
    CommandEmpty,
    CommandInput,
    CommandItem,
    CommandList,
} from '@/components/ui/command';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Popover,
    PopoverContent,
    PopoverTrigger,
} from '@/components/ui/popover';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import { cn } from '@/lib/utils';

export function Field({
    label,
    htmlFor,
    error,
    hint,
    children,
    className,
}: {
    label: React.ReactNode;
    htmlFor?: string;
    error?: string;
    hint?: React.ReactNode;
    children: React.ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('grid content-start gap-1.5', className)}>
            <Label htmlFor={htmlFor}>{label}</Label>
            {children}
            {hint && !error && (
                <p className="text-xs text-muted-foreground">{hint}</p>
            )}
            {error && <p className="text-sm text-destructive">{error}</p>}
        </div>
    );
}

/**
 * Input styling for composite controls (chips plus a text box) that can't be a single Input.
 */
export const controlClass =
    'flex h-9 w-full min-w-0 rounded-md border border-input bg-card px-3 py-1 text-base shadow-xs outline-none transition-[color,box-shadow] placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:opacity-50 md:text-sm aria-invalid:border-destructive';

/**
 * Radix Select can't hold an empty string, so this stands in for an option whose value is ''.
 */
const EMPTY_VALUE = '__empty';

export type SelectFieldOption = {
    value: string;
    label: React.ReactNode;
    depth?: number;
    disabled?: boolean;
};

export type SelectFieldGroup = {
    label: string;
    options: SelectFieldOption[];
};

function isGroup(
    entry: SelectFieldOption | SelectFieldGroup,
): entry is SelectFieldGroup {
    return 'options' in entry;
}

/**
 * A shadcn Select fed by a list of options. Accepts '' as an option value, and
 * submits through a hidden input when given a name, so it works in plain forms.
 */
export function SelectField({
    options,
    value,
    defaultValue,
    onValueChange,
    name,
    placeholder,
    id,
    className,
    disabled,
    'aria-label': ariaLabel,
    'aria-invalid': ariaInvalid,
}: {
    options: Array<SelectFieldOption | SelectFieldGroup>;
    value?: string;
    defaultValue?: string;
    onValueChange?: (value: string) => void;
    name?: string;
    placeholder?: string;
    id?: string;
    className?: string;
    disabled?: boolean;
    'aria-label'?: string;
    'aria-invalid'?: boolean;
}) {
    const [uncontrolledValue, setUncontrolledValue] = useState(
        defaultValue ?? '',
    );
    const current = value ?? uncontrolledValue;
    const hiddenInput = useRef<HTMLInputElement>(null);

    // Native selects snap back to their default when their form resets; match that.
    useEffect(() => {
        const form = hiddenInput.current?.form;

        if (!form) {
            return;
        }

        const reset = () => setUncontrolledValue(defaultValue ?? '');
        form.addEventListener('reset', reset);

        return () => form.removeEventListener('reset', reset);
    }, [defaultValue]);
    const flat = options.flatMap((entry) =>
        isGroup(entry) ? entry.options : [entry],
    );
    const hasEmptyOption = flat.some((option) => option.value === '');
    const toRadix = (raw: string) => (raw === '' ? EMPTY_VALUE : raw);

    const renderOption = (option: SelectFieldOption) => (
        <SelectItem
            key={option.value}
            value={toRadix(option.value)}
            disabled={option.disabled}
            style={
                option.depth
                    ? { paddingLeft: `${0.5 + option.depth * 0.75}rem` }
                    : undefined
            }
        >
            {option.label}
        </SelectItem>
    );

    return (
        <>
            <Select
                value={
                    current === '' && !hasEmptyOption ? '' : toRadix(current)
                }
                onValueChange={(next) => {
                    const raw = next === EMPTY_VALUE ? '' : next;
                    setUncontrolledValue(raw);
                    onValueChange?.(raw);
                }}
                disabled={disabled}
            >
                <SelectTrigger
                    id={id}
                    aria-label={ariaLabel}
                    aria-invalid={ariaInvalid}
                    className={cn('w-full bg-card dark:bg-card', className)}
                >
                    <SelectValue placeholder={placeholder} />
                </SelectTrigger>
                <SelectContent>
                    {options.map((entry) =>
                        isGroup(entry) ? (
                            <SelectGroup key={entry.label}>
                                <SelectLabel>{entry.label}</SelectLabel>
                                {entry.options.map(renderOption)}
                            </SelectGroup>
                        ) : (
                            renderOption(entry)
                        ),
                    )}
                </SelectContent>
            </Select>
            {name && (
                <input
                    ref={hiddenInput}
                    type="hidden"
                    name={name}
                    value={current}
                />
            )}
        </>
    );
}

/**
 * A searchable select (shadcn Combobox) for lists too long to scroll. Every word typed must
 * appear in an option's label, so "87 topps" finds "1987 Topps".
 */
export function ComboboxField({
    options,
    value,
    onValueChange,
    placeholder = 'Choose…',
    searchPlaceholder = 'Search…',
    emptyText = 'No matches.',
    id,
    className,
    'aria-label': ariaLabel,
}: {
    options: Array<{ value: string; label: string }>;
    value: string;
    onValueChange: (value: string) => void;
    placeholder?: string;
    searchPlaceholder?: string;
    emptyText?: string;
    id?: string;
    className?: string;
    'aria-label'?: string;
}) {
    const [open, setOpen] = useState(false);
    const selected = options.find((option) => option.value === value);

    return (
        <Popover open={open} onOpenChange={setOpen}>
            <PopoverTrigger asChild>
                <button
                    type="button"
                    id={id}
                    role="combobox"
                    aria-expanded={open}
                    aria-label={ariaLabel}
                    className={cn(
                        'flex h-9 w-full items-center justify-between gap-2 rounded-md border border-input bg-card px-3 py-2 text-left text-sm shadow-xs transition-[color,box-shadow] outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50',
                        !selected && 'text-muted-foreground',
                        className,
                    )}
                >
                    <span className="truncate">
                        {selected?.label ?? placeholder}
                    </span>
                    <ChevronDownIcon className="size-4 shrink-0 opacity-50" />
                </button>
            </PopoverTrigger>
            <PopoverContent
                align="start"
                className="w-80 max-w-[calc(100vw-2rem)] min-w-(--radix-popover-trigger-width) p-0"
            >
                <Command
                    filter={(_value, search, keywords) => {
                        const label = (keywords ?? []).join(' ').toLowerCase();

                        return search
                            .toLowerCase()
                            .split(/\s+/)
                            .every((word) => label.includes(word))
                            ? 1
                            : 0;
                    }}
                >
                    <CommandInput placeholder={searchPlaceholder} />
                    <CommandList>
                        <CommandEmpty>{emptyText}</CommandEmpty>
                        {options.map((option) => (
                            <CommandItem
                                key={option.value}
                                value={option.value || EMPTY_VALUE}
                                keywords={[option.label]}
                                onSelect={() => {
                                    onValueChange(option.value);
                                    setOpen(false);
                                }}
                            >
                                <span className="flex-1">{option.label}</span>
                                <CheckIcon
                                    className={cn(
                                        'size-4',
                                        option.value === value
                                            ? 'opacity-100'
                                            : 'opacity-0',
                                    )}
                                />
                            </CommandItem>
                        ))}
                    </CommandList>
                </Command>
            </PopoverContent>
        </Popover>
    );
}

export { Textarea };

export function MoneyInput({
    className,
    ...props
}: React.ComponentProps<'input'>) {
    return (
        <div className="relative">
            <span className="pointer-events-none absolute inset-y-0 left-3 flex items-center text-sm text-muted-foreground">
                $
            </span>
            <Input
                type="text"
                inputMode="decimal"
                className={cn('pl-6 tabular', className)}
                {...props}
            />
        </div>
    );
}
