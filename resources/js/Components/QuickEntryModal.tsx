import FormEntityModal from '@/Components/FormEntityModal';
import InputError from '@/Components/InputError';
import LabeledInputField from '@/Components/form-fields/LabeledInputField';
import LabeledSelectField from '@/Components/form-fields/LabeledSelectField';
import { todayDateInputValue } from '@/lib/date';
import { useForm } from '@inertiajs/react';
import { Segmented, Switch } from 'antd';
import { FormEvent, useEffect, useState } from 'react';

type Option = { value: string; label: string };
type Direction = 'inflow' | 'outflow';

const STORAGE_KEY = 'financy:quick-entry';

// Lembra a última conta e categoria usadas em cada tipo, para o próximo
// lançamento já vir preenchido.
type Remembered = Partial<
    Record<Direction, { account_id: string; category_id: string }>
>;

function readRemembered(): Remembered {
    try {
        return JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? '{}');
    } catch {
        return {};
    }
}

function remember(direction: Direction, accountId: string, categoryId: string) {
    try {
        const current = readRemembered();
        current[direction] = { account_id: accountId, category_id: categoryId };
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(current));
    } catch {
        // Sem localStorage (aba anônima): só não lembra.
    }
}

/**
 * Lançamento rápido: abre de qualquer tela, com valor e descrição primeiro,
 * data de hoje, "já foi pago" ligado e a última conta/categoria lembrada.
 */
export default function QuickEntryModal({
    isOpen,
    onClose,
}: {
    isOpen: boolean;
    onClose: () => void;
}) {
    const [options, setOptions] = useState<{
        accounts: Option[];
        categories: Option[];
    } | null>(null);

    const form = useForm({
        direction: 'outflow' as Direction,
        amount: '',
        description: '',
        account_id: '',
        category_id: '',
        moved_at: todayDateInputValue(),
        status: 'paid' as 'paid' | 'planned',
    });

    const applyRemembered = (direction: Direction, valid?: typeof options) => {
        const saved = readRemembered()[direction];
        const list = valid ?? options;
        const exists = (items: Option[] | undefined, value?: string) =>
            Boolean(value && items?.some((item) => item.value === value));

        form.setData((current) => ({
            ...current,
            direction,
            account_id: exists(list?.accounts, saved?.account_id)
                ? saved!.account_id
                : '',
            category_id: exists(list?.categories, saved?.category_id)
                ? saved!.category_id
                : '',
        }));
    };

    useEffect(() => {
        if (!isOpen) return;

        form.clearErrors();
        form.setData((current) => ({
            ...current,
            moved_at: todayDateInputValue(),
        }));

        window.axios
            .get(route('financial.quick-options'))
            .then(({ data }) => {
                setOptions(data);
                applyRemembered(form.data.direction, data);
            })
            .catch(() => setOptions({ accounts: [], categories: [] }));
        // Recarrega as opções a cada abertura: contas novas aparecem na hora.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isOpen]);

    const close = () => {
        form.reset();
        form.clearErrors();
        onClose();
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        form.post(route('financial.store'), {
            preserveScroll: true,
            onSuccess: () => {
                remember(
                    form.data.direction,
                    form.data.account_id,
                    form.data.category_id,
                );
                close();
            },
        });
    };

    const isOutflow = form.data.direction === 'outflow';

    return (
        <FormEntityModal
            isOpen={isOpen}
            onClose={close}
            onSubmit={submit}
            processing={form.processing}
            sectionLabel="Lançamento rápido"
            title={isOutflow ? 'Novo gasto' : 'Nova entrada'}
            saveLabel="Lançar"
            maxWidth="lg"
        >
            <Segmented
                block
                size="large"
                value={form.data.direction}
                onChange={(value) => applyRemembered(value as Direction)}
                options={[
                    { value: 'outflow', label: 'Saída' },
                    { value: 'inflow', label: 'Entrada' },
                ]}
            />
            <InputError message={form.errors.direction} />

            <LabeledInputField
                id="quick_amount"
                label="Valor"
                type="money"
                value={form.data.amount}
                onChange={(value) => form.setData('amount', value)}
                error={form.errors.amount}
                autoFocus
            />

            <LabeledInputField
                id="quick_description"
                label="Descrição"
                placeholder={
                    isOutflow ? 'Ex.: Mercado, farmácia' : 'Ex.: Salário'
                }
                value={form.data.description}
                onChange={(value) => form.setData('description', value)}
                error={form.errors.description}
            />

            <div className="grid grid-cols-2 gap-3">
                <LabeledSelectField
                    id="quick_account"
                    label="Conta"
                    value={form.data.account_id || undefined}
                    onChange={(value) => form.setData('account_id', value)}
                    options={options?.accounts ?? []}
                    placeholder="Sem conta"
                    error={form.errors.account_id}
                    allowClear
                    showSearch
                />
                <LabeledSelectField
                    id="quick_category"
                    label="Categoria"
                    value={form.data.category_id || undefined}
                    onChange={(value) => form.setData('category_id', value)}
                    options={options?.categories ?? []}
                    placeholder="Sem categoria"
                    error={form.errors.category_id}
                    allowClear
                    showSearch
                />
            </div>

            <div className="grid grid-cols-2 items-end gap-3">
                <LabeledInputField
                    id="quick_moved_at"
                    label={
                        form.data.status === 'planned' ? 'Vencimento' : 'Data'
                    }
                    type="date"
                    value={form.data.moved_at}
                    onChange={(value) => form.setData('moved_at', value)}
                    error={form.errors.moved_at}
                />
                <label className="flex h-[48px] items-center justify-between gap-2 rounded-2xl border border-slate-200 bg-white px-3 text-sm font-medium text-slate-700">
                    {isOutflow ? 'Já paguei' : 'Já recebi'}
                    <Switch
                        checked={form.data.status === 'paid'}
                        onChange={(checked) =>
                            form.setData('status', checked ? 'paid' : 'planned')
                        }
                    />
                </label>
            </div>
            <InputError message={form.errors.status} />
        </FormEntityModal>
    );
}
