import LabeledInputField from '@/Components/form-fields/LabeledInputField';
import LabeledSelectField from '@/Components/form-fields/LabeledSelectField';
import FormEntityModal from '@/Components/FormEntityModal';
import PrimaryButton from '@/Components/PrimaryButton';
import SectionCard from '@/Components/SectionCard';
import StatCard from '@/Components/StatCard';
import { useAntdApp } from '@/hooks/useAntdApp';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { todayDateInputValue } from '@/lib/date';
import { formatCurrency, formatDate } from '@/lib/format';
import { PageProps } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import { Button, Empty, Switch, Tag } from 'antd';
import { FormEvent, useState } from 'react';

interface RuleRow {
    id: number;
    description: string;
    direction: 'inflow' | 'outflow';
    amount: number;
    account_id: number | null;
    category_id: number | null;
    account: { id: number; name: string } | null;
    category: { id: number; name: string; color: string } | null;
    frequency: 'monthly' | 'yearly';
    day_of_month: number;
    month_of_year: number | null;
    starts_on: string | null;
    ends_on: string | null;
    is_active: boolean;
}

interface Subscription {
    key: string;
    description: string;
    amount: number;
    last_amount: number;
    yearly_amount: number;
    months: number;
    last_date: string;
    day_of_month: number;
    account: { id: number; name: string } | null;
    category: { id: number; name: string; color: string } | null;
    is_registered: boolean;
}

interface RecurringPageProps {
    rules: RuleRow[];
    subscriptions: Subscription[];
    accounts: Array<{ id: number; code: string; name: string }>;
    categories: Array<{
        id: number;
        code: string;
        name: string;
        color: string;
    }>;
}

type RuleForm = {
    description: string;
    direction: 'inflow' | 'outflow';
    amount: string;
    account_id: string;
    category_id: string;
    frequency: 'monthly' | 'yearly';
    day_of_month: string;
    month_of_year: string;
    starts_on: string;
    ends_on: string;
    is_active: boolean;
};

const MONTHS = [
    'Janeiro',
    'Fevereiro',
    'Março',
    'Abril',
    'Maio',
    'Junho',
    'Julho',
    'Agosto',
    'Setembro',
    'Outubro',
    'Novembro',
    'Dezembro',
];

const emptyForm = (): RuleForm => ({
    description: '',
    direction: 'outflow',
    amount: '',
    account_id: '',
    category_id: '',
    frequency: 'monthly',
    day_of_month: String(new Date().getDate()),
    month_of_year: String(new Date().getMonth() + 1),
    starts_on: todayDateInputValue(),
    ends_on: '',
    is_active: true,
});

function scheduleLabel(
    rule: Pick<RuleRow, 'frequency' | 'day_of_month' | 'month_of_year'>,
) {
    if (rule.frequency === 'yearly') {
        return `Todo ano, ${rule.day_of_month} de ${MONTHS[(rule.month_of_year ?? 1) - 1].toLowerCase()}`;
    }
    return `Todo dia ${rule.day_of_month}`;
}

export default function RecurringIndex({
    rules,
    subscriptions,
    accounts,
    categories,
}: RecurringPageProps) {
    const { message, modal } = useAntdApp();
    const [editing, setEditing] = useState<RuleRow | null>(null);
    const [isOpen, setIsOpen] = useState(false);
    const form = useForm<RuleForm>(emptyForm());

    const active = rules.filter((rule) => rule.is_active);
    const monthlyOut = active
        .filter((rule) => rule.direction === 'outflow')
        .reduce(
            (sum, rule) =>
                sum +
                (rule.frequency === 'monthly' ? rule.amount : rule.amount / 12),
            0,
        );
    const monthlyIn = active
        .filter((rule) => rule.direction === 'inflow')
        .reduce(
            (sum, rule) =>
                sum +
                (rule.frequency === 'monthly' ? rule.amount : rule.amount / 12),
            0,
        );
    const newSubscriptions = subscriptions.filter(
        (subscription) => !subscription.is_registered,
    );
    const subscriptionsYearly = subscriptions.reduce(
        (sum, subscription) => sum + subscription.yearly_amount,
        0,
    );

    const openCreate = (prefill?: Partial<RuleForm>) => {
        setEditing(null);
        form.setData({ ...emptyForm(), ...prefill });
        form.clearErrors();
        setIsOpen(true);
    };

    const openEdit = (rule: RuleRow) => {
        setEditing(rule);
        form.setData({
            description: rule.description,
            direction: rule.direction,
            amount: String(rule.amount),
            account_id: rule.account_id ? String(rule.account_id) : '',
            category_id: rule.category_id ? String(rule.category_id) : '',
            frequency: rule.frequency,
            day_of_month: String(rule.day_of_month),
            month_of_year: String(
                rule.month_of_year ?? new Date().getMonth() + 1,
            ),
            starts_on: rule.starts_on ?? todayDateInputValue(),
            ends_on: rule.ends_on ?? '',
            is_active: rule.is_active,
        });
        form.clearErrors();
        setIsOpen(true);
    };

    const close = () => {
        setIsOpen(false);
        setEditing(null);
    };

    const options = {
        preserveScroll: true,
        onSuccess: (page: { props: unknown }) => {
            message.success(
                (page.props as PageProps).flash?.success ?? 'Salvo.',
            );
            close();
        },
        onError: () => message.error('Confira os campos.'),
    };

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            month_of_year:
                data.frequency === 'yearly' ? data.month_of_year : null,
            ends_on: data.ends_on || null,
        }));

        if (editing) {
            form.patch(route('recurring.update', editing.id), options);
        } else {
            form.post(route('recurring.store'), options);
        }
    };

    const toggleActive = (rule: RuleRow, checked: boolean) =>
        router.patch(
            route('recurring.update', rule.id),
            {
                ...rule,
                is_active: checked,
                month_of_year:
                    rule.frequency === 'yearly' ? rule.month_of_year : null,
            },
            {
                preserveScroll: true,
                onSuccess: () =>
                    message.success(
                        checked ? 'Conta fixa ativada.' : 'Conta fixa pausada.',
                    ),
            },
        );

    const remove = () => {
        if (!editing) return;
        modal.confirm({
            title: 'Remover conta fixa',
            content:
                'Os previstos futuros saem. Os lançamentos já pagos continuam no financeiro.',
            okText: 'Remover',
            cancelText: 'Cancelar',
            okButtonProps: { danger: true },
            onOk: () =>
                router.delete(route('recurring.destroy', editing.id), options),
        });
    };

    const fromSubscription = (subscription: Subscription) =>
        openCreate({
            description: subscription.description,
            direction: 'outflow',
            amount: String(subscription.last_amount),
            account_id: subscription.account
                ? String(subscription.account.id)
                : '',
            category_id: subscription.category
                ? String(subscription.category.id)
                : '',
            day_of_month: String(subscription.day_of_month),
        });

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
                    <div>
                        <p className="text-sm uppercase tracking-[0.28em] text-slate-400">
                            Contas fixas
                        </p>
                        <h1 className="mt-2 text-[1.75rem] font-semibold leading-tight text-slate-900 sm:text-4xl">
                            O que entra e sai todo mês, previsto com
                            antecedência.
                        </h1>
                    </div>
                    <PrimaryButton
                        type="button"
                        onClick={() => openCreate()}
                        className="w-full justify-center sm:w-auto"
                    >
                        Nova conta fixa
                    </PrimaryButton>
                </div>
            }
        >
            <Head title="Contas fixas" />

            <div className="space-y-6">
                <div className="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4">
                    <StatCard
                        label="Saídas fixas por mês"
                        value={formatCurrency(monthlyOut)}
                        hint="Anuais entram divididas por 12."
                        tone="bg-rose-50"
                    />
                    <StatCard
                        label="Entradas fixas por mês"
                        value={formatCurrency(monthlyIn)}
                        hint="Salário, aluguel recebido..."
                        tone="bg-emerald-50"
                    />
                    <StatCard
                        label="Assinaturas detectadas"
                        value={`${formatCurrency(subscriptionsYearly)}/ano`}
                        hint={`${subscriptions.length} cobrança(s) que se repetem todo mês no seu extrato.`}
                        className="col-span-2 sm:col-span-1"
                    />
                </div>

                {subscriptions.length > 0 && (
                    <SectionCard
                        title="Assinaturas e cobranças que se repetem"
                        description="Encontramos nos últimos 6 meses cobranças com a mesma descrição e valor parecido todo mês. Vale conferir se você ainda usa todas."
                    >
                        <ul className="divide-y divide-slate-100">
                            {subscriptions.map((subscription) => (
                                <li
                                    key={subscription.key}
                                    className="flex flex-wrap items-center justify-between gap-3 py-3"
                                >
                                    <div className="min-w-0">
                                        <p className="truncate font-medium text-slate-900">
                                            {subscription.description}
                                        </p>
                                        <p className="text-xs text-slate-500">
                                            {subscription.months} meses seguidos
                                            · última em{' '}
                                            {formatDate(subscription.last_date)}
                                            {subscription.account
                                                ? ` · ${subscription.account.name}`
                                                : ''}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-3">
                                        <div className="text-right">
                                            <p className="font-semibold text-slate-900">
                                                {formatCurrency(
                                                    subscription.amount,
                                                )}
                                                /mês
                                            </p>
                                            <p className="text-xs text-slate-500">
                                                {formatCurrency(
                                                    subscription.yearly_amount,
                                                )}{' '}
                                                por ano
                                            </p>
                                        </div>
                                        {subscription.is_registered ? (
                                            <Tag color="green">
                                                Já é conta fixa
                                            </Tag>
                                        ) : (
                                            <Button
                                                size="small"
                                                onClick={() =>
                                                    fromSubscription(
                                                        subscription,
                                                    )
                                                }
                                            >
                                                Virar conta fixa
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ul>
                        {newSubscriptions.length > 0 && (
                            <p className="mt-3 text-xs text-slate-500">
                                Transformar em conta fixa faz a cobrança
                                aparecer como prevista em "Meu mês".
                            </p>
                        )}
                    </SectionCard>
                )}

                <SectionCard
                    title="Suas contas fixas"
                    description="Cada conta fixa gera um lançamento previsto por ocorrência. Quando você paga, ou quando o débito chega pelo Open Finance, ele vira realizado."
                >
                    {rules.length === 0 ? (
                        <Empty description="Cadastre salário, aluguel, luz, internet, escola, assinaturas..." />
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {rules.map((rule) => (
                                <li
                                    key={rule.id}
                                    className={`flex flex-wrap items-center justify-between gap-3 py-3 ${rule.is_active ? '' : 'opacity-50'}`}
                                >
                                    <button
                                        type="button"
                                        className="min-w-0 flex-1 text-left"
                                        onClick={() => openEdit(rule)}
                                    >
                                        <p className="truncate font-medium text-slate-900">
                                            {rule.description}
                                        </p>
                                        <div className="mt-1 flex flex-wrap items-center gap-1 text-xs text-slate-500">
                                            <span>{scheduleLabel(rule)}</span>
                                            {rule.category && (
                                                <span className="inline-flex items-center gap-1">
                                                    ·
                                                    <span
                                                        className="h-2 w-2 rounded-full"
                                                        style={{
                                                            backgroundColor:
                                                                rule.category
                                                                    .color,
                                                        }}
                                                    />
                                                    {rule.category.name}
                                                </span>
                                            )}
                                            {rule.account && (
                                                <span>
                                                    · {rule.account.name}
                                                </span>
                                            )}
                                            {rule.ends_on && (
                                                <span>
                                                    · até{' '}
                                                    {formatDate(rule.ends_on)}
                                                </span>
                                            )}
                                        </div>
                                    </button>
                                    <div className="flex items-center gap-3">
                                        <span
                                            className={`font-semibold ${rule.direction === 'outflow' ? 'text-rose-600' : 'text-emerald-600'}`}
                                        >
                                            {rule.direction === 'outflow'
                                                ? '-'
                                                : '+'}{' '}
                                            {formatCurrency(rule.amount)}
                                        </span>
                                        <Switch
                                            size="small"
                                            checked={rule.is_active}
                                            onChange={(checked) =>
                                                toggleActive(rule, checked)
                                            }
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </SectionCard>
            </div>

            <FormEntityModal
                isOpen={isOpen}
                onClose={close}
                onSubmit={submit}
                processing={form.processing}
                sectionLabel="Contas fixas"
                title={editing ? 'Editar conta fixa' : 'Nova conta fixa'}
                description="Ao salvar, a mudança vale para os próximos previstos; os já pagos e os que você apagou não mudam."
                saveLabel={editing ? 'Salvar' : 'Criar'}
                onDelete={editing ? remove : undefined}
            >
                <LabeledInputField
                    id="description"
                    label="Descrição"
                    placeholder="Ex.: Aluguel, Salário, Netflix"
                    value={form.data.description}
                    onChange={(value) => form.setData('description', value)}
                    error={form.errors.description}
                />
                <div className="grid gap-4 sm:grid-cols-2">
                    <LabeledSelectField
                        id="direction"
                        label="Tipo"
                        value={form.data.direction}
                        onChange={(value) =>
                            form.setData(
                                'direction',
                                value as RuleForm['direction'],
                            )
                        }
                        options={[
                            {
                                value: 'outflow',
                                label: 'Saída (conta a pagar)',
                            },
                            { value: 'inflow', label: 'Entrada (a receber)' },
                        ]}
                        error={form.errors.direction}
                    />
                    <LabeledInputField
                        id="amount"
                        label="Valor"
                        type="money"
                        min="0.01"
                        step="0.01"
                        value={form.data.amount}
                        onChange={(value) => form.setData('amount', value)}
                        error={form.errors.amount}
                    />
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    <LabeledSelectField
                        id="account_id"
                        label="Conta"
                        value={form.data.account_id || undefined}
                        onChange={(value) => form.setData('account_id', value)}
                        options={accounts.map((account) => ({
                            value: String(account.id),
                            label: `${account.code} · ${account.name}`,
                        }))}
                        error={form.errors.account_id}
                        placeholder="Opcional"
                        allowClear
                    />
                    <LabeledSelectField
                        id="category_id"
                        label="Categoria"
                        value={form.data.category_id || undefined}
                        onChange={(value) => form.setData('category_id', value)}
                        options={categories.map((category) => ({
                            value: String(category.id),
                            label: category.name,
                        }))}
                        error={form.errors.category_id}
                        placeholder="Opcional"
                        allowClear
                    />
                </div>
                <div className="grid gap-4 sm:grid-cols-3">
                    <LabeledSelectField
                        id="frequency"
                        label="Repete"
                        value={form.data.frequency}
                        onChange={(value) =>
                            form.setData(
                                'frequency',
                                value as RuleForm['frequency'],
                            )
                        }
                        options={[
                            { value: 'monthly', label: 'Todo mês' },
                            { value: 'yearly', label: 'Todo ano' },
                        ]}
                        error={form.errors.frequency}
                    />
                    <LabeledInputField
                        id="day_of_month"
                        label="Dia do vencimento"
                        type="number"
                        min="1"
                        step="1"
                        value={form.data.day_of_month}
                        onChange={(value) =>
                            form.setData('day_of_month', value)
                        }
                        error={form.errors.day_of_month}
                    />
                    {form.data.frequency === 'yearly' && (
                        <LabeledSelectField
                            id="month_of_year"
                            label="Mês"
                            value={form.data.month_of_year}
                            onChange={(value) =>
                                form.setData('month_of_year', value)
                            }
                            options={MONTHS.map((label, index) => ({
                                value: String(index + 1),
                                label,
                            }))}
                            error={form.errors.month_of_year}
                        />
                    )}
                </div>
                <div className="grid gap-4 sm:grid-cols-2">
                    <LabeledInputField
                        id="starts_on"
                        label="Começa em"
                        type="date"
                        value={form.data.starts_on}
                        onChange={(value) => form.setData('starts_on', value)}
                        error={form.errors.starts_on}
                    />
                    <LabeledInputField
                        id="ends_on"
                        label="Termina em (opcional)"
                        type="date"
                        value={form.data.ends_on}
                        onChange={(value) => form.setData('ends_on', value)}
                        error={form.errors.ends_on}
                    />
                </div>
                <p className="text-xs text-slate-500">
                    Dia 31 em meses mais curtos vira o último dia do mês. Os
                    previstos são gerados a partir de hoje.
                </p>
            </FormEntityModal>
        </AuthenticatedLayout>
    );
}
