import { useEffect, useRef, useState } from 'react';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
