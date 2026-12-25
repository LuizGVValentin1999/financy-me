import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import MoneyInput from '@/Components/form-fields/MoneyInput';
import { DatePicker } from 'antd';
import dayjs from 'dayjs';

interface LabeledInputFieldProps {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    type?: string;
    min?: string;
    step?: string;
    placeholder?: string;
    className?: string;
    disabled?: boolean;
    autoFocus?: boolean;
}

export default function LabeledInputField({
    id,
    label,
    value,
    onChange,
    error,
    type = 'text',
    min,
    step,
    placeholder,
    className,
    disabled = false,
    autoFocus = false,
}: LabeledInputFieldProps) {
    if (type === 'date') {
        const parsedDate = value ? dayjs(value) : null;
        const dateValue =
            parsedDate && parsedDate.isValid() ? parsedDate : null;

        return (
            <div>
                <InputLabel htmlFor={id} value={label} />
                <DatePicker
                    id={id}
                    value={dateValue}
                    onChange={(date) =>
                        onChange(date ? date.format('YYYY-MM-DD') : '')
                    }
                    format="DD/MM/YYYY"
                    size="large"
                    className="mt-2 w-full"
                    style={{ width: '100%' }}
                    disabled={disabled}
                />
                <InputError message={error} className="mt-2" />
            </div>
        );
    }

    if (type === 'money') {
        return (
            <div>
                <InputLabel htmlFor={id} value={label} />
                <MoneyInput
                    id={id}
                    value={value}
                    onChange={onChange}
                    disabled={disabled}
                    autoFocus={autoFocus}
                    placeholder={placeholder}
                />
                <InputError message={error} className="mt-2" />
            </div>
        );
    }

    return (
        <div>
            <InputLabel htmlFor={id} value={label} />
            <input
                id={id}
                type={type}
                inputMode={type === 'number' ? 'decimal' : undefined}
                autoFocus={autoFocus}
                min={min}
                step={step}
                value={value}
                placeholder={placeholder}
                onChange={(event) => onChange(event.target.value)}
                disabled={disabled}
                className={
                    className ??
                    'mt-2 block w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-500'
                }
            />
            <InputError message={error} className="mt-2" />
        </div>
    );
}
