import { formatCurrency } from '@/lib/format';

interface MoneyInputProps {
    id?: string;
    /** Valor em reais como string decimal ("12.34"), ou '' quando vazio. */
    value: string;
    onChange: (value: string) => void;
    disabled?: boolean;
    autoFocus?: boolean;
    placeholder?: string;
    className?: string;
}

const MAX_DIGITS = 11; // até R$ 999.999.999,99

/**
 * Campo de dinheiro: mostra "R$ 1.234,56", abre o teclado numérico no
 * celular e trata o que é digitado como centavos (1, 12, 123 → R$ 1,23).
 */
export default function MoneyInput({
    id,
    value,
    onChange,
    disabled = false,
    autoFocus = false,
    placeholder = 'R$ 0,00',
    className = 'mt-2 block w-full rounded-2xl border border-slate-200 bg-white px-4 py-3 disabled:cursor-not-allowed disabled:bg-slate-50 disabled:text-slate-500',
}: MoneyInputProps) {
    const numeric = value === '' ? NaN : Number(value);
    const display = Number.isFinite(numeric) ? formatCurrency(numeric) : '';

    return (
        <input
            id={id}
            type="text"
            inputMode="numeric"
            autoComplete="off"
            autoFocus={autoFocus}
            disabled={disabled}
            placeholder={placeholder}
            value={display}
            onChange={(event) => {
                const digits = event.target.value
                    .replace(/\D/g, '')
                    .replace(/^0+/, '')
                    .slice(0, MAX_DIGITS);

                onChange(
                    digits === '' ? '' : (Number(digits) / 100).toFixed(2),
                );
            }}
            className={className}
        />
    );
}
