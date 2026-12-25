import MoneyInput from '@/Components/form-fields/MoneyInput';
import PrimaryButton from '@/Components/PrimaryButton';
import SectionCard from '@/Components/SectionCard';
import StatCard from '@/Components/StatCard';
import { useAntdApp } from '@/hooks/useAntdApp';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatCurrency, formatDate } from '@/lib/format';
import FinancialEntryModal from '@/Pages/Financial/components/FinancialEntryModal';
import type {
    MonthCard,
    MonthEntry,
    MonthPageProps,
} from '@/Pages/Month/types';
import { PageProps } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    Alert,
    Button,
    Empty,
    Input,
    Modal,
    Progress,
    Select,
    Tag,
} from 'antd';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { FormEvent, useState } from 'react';

const monthFormatter = new Intl.DateTimeFormat('pt-BR', {
    month: 'long',
    year: 'numeric',
});
const shortMonthFormatter = new Intl.DateTimeFormat('pt-BR', {
    month: 'short',
});

function shortMonth(date: string) {
    const [year, month, day] = date.split('-').map(Number);
    return shortMonthFormatter
        .format(new Date(year, month - 1, day))
        .replace('.', '');
}

function shiftMonth(month: string, delta: number) {
    const [year, monthNumber] = month.split('-').map(Number);
    const date = new Date(year, monthNumber - 1 + delta, 1);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}`;
}

function monthLabel(month: string) {
    const [year, monthNumber] = month.split('-').map(Number);
    const label = monthFormatter.format(new Date(year, monthNumber - 1, 1));
    return label.charAt(0).toUpperCase() + label.slice(1);
}

function addDays(date: string, days: number) {
    const [year, month, day] = date.split('-').map(Number);
    const result = new Date(year, month - 1, day + days);
    return `${result.getFullYear()}-${String(result.getMonth() + 1).padStart(2, '0')}-${String(result.getDate()).padStart(2, '0')}`;
}

function dueLabel(date: string, today: string) {
    const [y1, m1, d1] = date.split('-').map(Number);
    const [y2, m2, d2] = today.split('-').map(Number);
    const diff = Math.round(
        (new Date(y1, m1 - 1, d1).getTime() -
            new Date(y2, m2 - 1, d2).getTime()) /
            86_400_000,
    );

    if (diff < 0)
        return diff === -1 ? 'Venceu ontem' : `Venceu há ${-diff} dias`;
    if (diff === 0) return 'Vence hoje';
    if (diff === 1) return 'Vence amanhã';
    return `Vence em ${diff} dias`;
}

function signed(entry: Pick<MonthEntry, 'direction' | 'amount'>) {
    return `${entry.direction === 'outflow' ? '-' : '+'} ${formatCurrency(entry.amount)}`;
}

export default function MonthIndex({
    summary,
    accounts,
    categories,
    maxMonth,
}: MonthPageProps) {
    const { message } = useAntdApp();
    const [paying, setPaying] = useState<MonthEntry | null>(null);
    const [payForm, setPayForm] = useState({
        moved_at: summary.today,
        amount: '',
        account_id: '',
    });
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [busy, setBusy] = useState(false);

    const createForm = useForm({
        account_id: '',
        category_id: '',
        direction: 'outflow' as 'inflow' | 'outflow',
        amount: '',
        moved_at: summary.today,
        description: '',
        status: 'planned' as 'paid' | 'planned',
    });

    const goTo = (month: string) =>
        router.get(route('month'), { month }, { preserveScroll: true });

    const openPay = (entry: MonthEntry) => {
        setPaying(entry);
        setPayForm({
            moved_at: summary.today,
            amount: String(entry.amount),
            account_id: entry.account ? String(entry.account.id) : '',
        });
    };

    const submitPay = () => {
        if (!paying) return;

        router.patch(
            route('financial.pay', paying.id),
            {
                moved_at: payForm.moved_at,
                amount: payForm.amount,
                account_id: payForm.account_id || null,
            },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: (page) => {
                    message.success(
                        (page.props as unknown as PageProps).flash?.success ??
                            'Pronto!',
                    );
                    setPaying(null);
                },
                onError: (errors) =>
                    message.error(
                        Object.values(errors)[0] ?? 'Não foi possível salvar.',
                    ),
            },
        );
    };

    const submitCreate = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        createForm.post(route('financial.store'), {
            preserveScroll: true,
            onSuccess: () => {
                message.success('Lançamento criado.');
                createForm.reset();
                setIsCreateOpen(false);
            },
            onError: () => message.error('Confira os campos do lançamento.'),
        });
    };

    const projected = summary.projected_end_balance;

    // O que precisa de atenção agora: atrasados e o que vence nos próximos 7 dias.
    const dueLimit = addDays(summary.today, 7);
    const dueSoon = summary.is_past
        ? []
        : [...summary.overdue, ...summary.upcoming]
              .filter(
                  (entry) =>
                      entry.status === 'planned' &&
                      entry.moved_at !== null &&
                      entry.moved_at <= dueLimit,
              )
              .sort((a, b) =>
                  (a.moved_at ?? '').localeCompare(b.moved_at ?? ''),
              );
    const toPay =
        summary.overdue.filter((e) => e.direction === 'outflow').length +
        summary.upcoming.filter(
            (e) => e.direction === 'outflow' && e.status === 'planned',
        ).length;

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
                    <div>
                        <p className="text-sm uppercase tracking-[0.28em] text-slate-400">
                            Meu mês
                        </p>
                        <div className="mt-2 flex items-center gap-2">
                            <Button
                                aria-label="Mês anterior"
                                icon={<ChevronLeft className="h-4 w-4" />}
                                onClick={() =>
                                    goTo(shiftMonth(summary.month, -1))
                                }
                            />
                            <h1 className="min-w-0 flex-1 text-center text-2xl font-semibold leading-tight text-slate-900 sm:min-w-[220px] sm:flex-none sm:text-4xl">
                                {monthLabel(summary.month)}
                            </h1>
                            <Button
                                aria-label="Próximo mês"
                                icon={<ChevronRight className="h-4 w-4" />}
                                disabled={summary.month >= maxMonth}
                                onClick={() =>
                                    goTo(shiftMonth(summary.month, 1))
                                }
                            />
                        </div>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button onClick={() => goTo(summary.today.slice(0, 7))}>
                            Hoje
                        </Button>
                        <PrimaryButton
                            type="button"
                            onClick={() => setIsCreateOpen(true)}
                        >
                            Nova conta / lançamento
                        </PrimaryButton>
                    </div>
                </div>
            }
        >
            <Head title="Meu mês" />

            <div className="space-y-6">
                {projected !== null && projected < 0 && (
                    <Alert
                        type="error"
                        showIcon
                        title={`Com o que ainda falta pagar, o saldo fica em ${formatCurrency(projected)} no fim do mês.`}
                        description="Veja abaixo o que dá para adiar ou renegociar."
                    />
                )}

                {summary.overdue.length > 0 && (
                    <Alert
                        type="warning"
                        showIcon
                        title={`${summary.overdue.length} conta(s) atrasada(s) de antes deste mês.`}
                    />
                )}

                {summary.pending_bank_transactions > 0 && (
                    <Alert
                        type="info"
                        showIcon
                        title={
                            <span>
                                {summary.pending_bank_transactions}{' '}
                                transação(ões) do banco esperando conciliação.{' '}
                                <Link
                                    href={route('bank.index')}
                                    className="font-semibold underline"
                                >
                                    Conciliar agora
                                </Link>
                            </span>
                        }
                    />
                )}

                {dueSoon.length > 0 && (
                    <section className="rounded-[24px] border border-amber-200 bg-amber-50/80 p-4 sm:p-5">
                        <div className="flex items-baseline justify-between gap-3">
                            <h2 className="text-lg font-semibold text-slate-900">
                                Vence em breve
                            </h2>
                            <span className="text-xs font-semibold text-amber-700">
                                próximos 7 dias
                            </span>
                        </div>
                        <ul className="mt-3 space-y-2">
                            {dueSoon.slice(0, 5).map((entry) => (
                                <li
                                    key={entry.id}
                                    className="flex items-center gap-3 rounded-2xl bg-white px-3 py-2.5"
                                >
                                    <div className="min-w-0 flex-1">
                                        <p className="truncate text-sm font-semibold text-slate-900">
                                            {entry.description ||
                                                'Sem descrição'}
                                        </p>
                                        <p
                                            className={`text-xs ${entry.is_overdue ? 'font-semibold text-rose-600' : 'text-slate-500'}`}
                                        >
                                            {dueLabel(
                                                entry.moved_at!,
                                                summary.today,
                                            )}
                                        </p>
                                    </div>
                                    <span
                                        className={`shrink-0 text-sm font-semibold ${entry.direction === 'outflow' ? 'text-rose-600' : 'text-emerald-600'}`}
                                    >
                                        {signed(entry)}
                                    </span>
                                    <Button
                                        type="primary"
                                        onClick={() => openPay(entry)}
                                        className="shrink-0"
                                    >
                                        {entry.direction === 'inflow'
                                            ? 'Recebi'
                                            : 'Paguei'}
                                    </Button>
                                </li>
                            ))}
                        </ul>
                        {dueSoon.length > 5 && (
                            <p className="mt-2 text-xs text-slate-500">
                                + {dueSoon.length - 5} na lista "A pagar e a
                                receber".
                            </p>
                        )}
                    </section>
                )}

                <div className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
                    <StatCard
                        label="Saldo hoje"
                        value={formatCurrency(summary.balance_today)}
                        hint="Soma das contas, só com o que já aconteceu."
                    />
                    <StatCard
                        label="Entradas do mês"
                        value={formatCurrency(
                            summary.inflow.realized + summary.inflow.pending,
                        )}
                        hint={`${formatCurrency(summary.inflow.realized)} recebido · ${formatCurrency(summary.inflow.pending)} a receber`}
                        tone="bg-emerald-50"
                    />
                    <StatCard
                        label="Saídas do mês"
                        value={formatCurrency(
                            summary.outflow.realized + summary.outflow.pending,
                        )}
                        hint={`${formatCurrency(summary.outflow.realized)} pago · ${formatCurrency(summary.outflow.pending)} a pagar`}
                        tone="bg-rose-50"
                    />
                    <StatCard
                        label={
                            summary.is_past
                                ? 'Resultado do mês'
                                : 'Vai sobrar (fim do mês)'
                        }
                        value={
                            summary.is_past
                                ? formatCurrency(
                                      summary.inflow.realized -
                                          summary.outflow.realized,
                                  )
                                : formatCurrency(projected ?? 0)
                        }
                        hint={
                            summary.is_past
                                ? 'Entradas menos saídas realizadas.'
                                : 'Saldo de hoje mais o que falta entrar, menos o que falta pagar.'
                        }
                        tone={
                            !summary.is_past && (projected ?? 0) < 0
                                ? 'bg-rose-100'
                                : 'bg-sky-50'
                        }
                    />
                </div>

                <div className="grid gap-6 xl:grid-cols-[minmax(0,1.6fr),minmax(0,1fr)]">
                    <SectionCard
                        title="A pagar e a receber"
                        description={
                            toPay > 0
                                ? `${toPay} conta(s) a pagar. Marque como paga quando pagar, ou deixe o Open Finance fazer isso na conciliação.`
                                : 'Nada pendente neste mês.'
                        }
                    >
                        {summary.overdue.length + summary.upcoming.length ===
                        0 ? (
                            <Empty description="Sem contas previstas. Cadastre suas contas fixas para ver a previsão." />
                        ) : (
                            <ul className="divide-y divide-slate-100">
                                {[...summary.overdue, ...summary.upcoming].map(
                                    (entry) => (
                                        <EntryRow
                                            key={entry.id}
                                            entry={entry}
                                            onPay={() => openPay(entry)}
                                        />
                                    ),
                                )}
                            </ul>
                        )}
                        <div className="mt-4 text-sm">
                            <Link
                                href={route('recurring.index')}
                                className="font-semibold text-slate-700 underline"
                            >
                                Gerenciar contas fixas e assinaturas
                            </Link>
                        </div>
                    </SectionCard>

                    <div className="space-y-6">
                        <SectionCard
                            title="Orçamentos"
                            description={
                                summary.budgets.length === 0
                                    ? 'Defina um orçamento mensal nas categorias para acompanhar aqui.'
                                    : 'Gasto realizado no mês contra o orçamento de cada categoria.'
                            }
                        >
                            {summary.budgets.length === 0 ? (
                                <Link
                                    href={route('categories.index')}
                                    className="text-sm font-semibold underline"
                                >
                                    Definir orçamentos
                                </Link>
                            ) : (
                                <div className="space-y-4">
                                    {summary.budgets.map((budget) => (
                                        <div key={budget.category.id}>
                                            <div className="flex items-center justify-between text-sm">
                                                <span className="flex items-center gap-2 font-medium text-slate-800">
                                                    <span
                                                        className="h-2.5 w-2.5 rounded-full"
                                                        style={{
                                                            backgroundColor:
                                                                budget.category
                                                                    .color,
                                                        }}
                                                    />
                                                    {budget.category.name}
                                                </span>
                                                <span className="text-slate-600">
                                                    {formatCurrency(
                                                        budget.spent,
                                                    )}{' '}
                                                    de{' '}
                                                    {formatCurrency(
                                                        budget.budget,
                                                    )}
                                                </span>
                                            </div>
                                            <Progress
                                                percent={Math.min(
                                                    budget.percent,
                                                    100,
                                                )}
                                                status={
                                                    budget.percent >= 100
                                                        ? 'exception'
                                                        : 'normal'
                                                }
                                                strokeColor={
                                                    budget.percent >= 100
                                                        ? undefined
                                                        : budget.percent >= 80
                                                          ? '#f59e0b'
                                                          : '#10b981'
                                                }
                                                format={() =>
                                                    `${budget.percent}%`
                                                }
                                            />
                                            {budget.planned > 0 && (
                                                <p className="text-xs text-slate-500">
                                                    +{' '}
                                                    {formatCurrency(
                                                        budget.planned,
                                                    )}{' '}
                                                    previsto até o fim do mês
                                                </p>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </SectionCard>

                        {summary.cards.length > 0 && (
                            <SectionCard
                                title="Cartões"
                                description="Fatura atual, vinda do Open Finance."
                            >
                                <div className="space-y-3">
                                    {summary.cards.map((card) => (
                                        <CardBill
                                            key={card.id}
                                            card={card}
                                            today={summary.today}
                                        />
                                    ))}
                                </div>
                            </SectionCard>
                        )}

                        <SectionCard title="Saldo por conta">
                            <ul className="space-y-2 text-sm">
                                {summary.accounts.map((account) => (
                                    <li
                                        key={account.id}
                                        className="flex justify-between"
                                    >
                                        <span className="text-slate-600">
                                            {account.name}
                                        </span>
                                        <span
                                            className={`font-semibold ${account.balance < 0 ? 'text-rose-600' : 'text-slate-900'}`}
                                        >
                                            {formatCurrency(account.balance)}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        </SectionCard>
                    </div>
                </div>
            </div>

            <Modal
                open={Boolean(paying)}
                title={
                    paying?.direction === 'inflow'
                        ? 'Marcar como recebido'
                        : 'Marcar como pago'
                }
                onCancel={() => setPaying(null)}
                onOk={submitPay}
                okText="Confirmar"
                cancelText="Cancelar"
                confirmLoading={busy}
                destroyOnHidden
            >
                {paying && (
                    <div className="space-y-4">
                        <p className="text-sm text-slate-600">
                            {paying.description || 'Sem descrição'} · vencimento{' '}
                            {formatDate(paying.moved_at)}
                        </p>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <label className="text-sm">
                                <span className="mb-1 block font-medium text-slate-700">
                                    Data do pagamento
                                </span>
                                <Input
                                    type="date"
                                    value={payForm.moved_at}
                                    onChange={(event) =>
                                        setPayForm({
                                            ...payForm,
                                            moved_at: event.target.value,
                                        })
                                    }
                                />
                            </label>
                            <label className="text-sm">
                                <span className="mb-1 block font-medium text-slate-700">
                                    Valor pago
                                </span>
                                <MoneyInput
                                    value={payForm.amount}
                                    onChange={(amount) =>
                                        setPayForm({ ...payForm, amount })
                                    }
                                    className="ant-input block w-full rounded-2xl px-3 py-2"
                                />
                            </label>
                        </div>
                        <label className="block text-sm">
                            <span className="mb-1 block font-medium text-slate-700">
                                Conta
                            </span>
                            <Select
                                className="w-full"
                                placeholder="Escolha a conta"
                                status={
                                    payForm.account_id ? undefined : 'warning'
                                }
                                value={payForm.account_id || undefined}
                                onChange={(value) =>
                                    setPayForm({
                                        ...payForm,
                                        account_id: value ?? '',
                                    })
                                }
                                options={accounts.map((account) => ({
                                    value: String(account.id),
                                    label: `${account.code} · ${account.name}`,
                                }))}
                            />
                        </label>
                    </div>
                )}
            </Modal>

            <FinancialEntryModal
                isOpen={isCreateOpen}
                onClose={() => setIsCreateOpen(false)}
                onSubmit={submitCreate}
                processing={createForm.processing}
                data={createForm.data}
                errors={createForm.errors}
                setData={(field, value) =>
                    createForm.setData(field, value as never)
                }
                title="Nova conta ou lançamento"
                sectionLabel="Meu mês"
                description="Use 'Previsto' para contas que ainda vão vencer. Para contas que se repetem todo mês, cadastre uma conta fixa."
                saveLabel="Salvar"
                accountOptions={accounts.map((account) => ({
                    value: String(account.id),
                    label: `${account.code} · ${account.name}`,
                }))}
                categoryOptions={categories.map((category) => ({
                    value: String(category.id),
                    label: category.name,
                }))}
                directionOptions={[
                    { value: 'outflow', label: 'Saída (pagar)' },
                    { value: 'inflow', label: 'Entrada (receber)' },
                ]}
            />
        </AuthenticatedLayout>
    );
}

function EntryRow({ entry, onPay }: { entry: MonthEntry; onPay: () => void }) {
    const isPlanned = entry.status === 'planned';

    return (
        <li className="flex flex-wrap items-center justify-between gap-3 py-3">
            <div className="flex min-w-0 items-start gap-3">
                <div className="w-14 shrink-0 text-center">
                    <p
                        className={`text-lg font-semibold ${entry.is_overdue ? 'text-rose-600' : 'text-slate-900'}`}
                    >
                        {entry.moved_at?.slice(8, 10)}
                    </p>
                    <p className="text-[11px] uppercase text-slate-400">
                        {entry.moved_at ? shortMonth(entry.moved_at) : ''}
                    </p>
                </div>
                <div className="min-w-0">
                    <p className="truncate font-medium text-slate-900">
                        {entry.description || 'Sem descrição'}
                    </p>
                    <div className="mt-1 flex flex-wrap items-center gap-1 text-xs text-slate-500">
                        {entry.is_overdue && <Tag color="red">Atrasada</Tag>}
                        {!isPlanned && <Tag color="blue">Parcela/agendado</Tag>}
                        {entry.recurring_entry_id && <Tag>Fixa</Tag>}
                        {entry.category && (
                            <span className="inline-flex items-center gap-1">
                                <span
                                    className="h-2 w-2 rounded-full"
                                    style={{
                                        backgroundColor: entry.category.color,
                                    }}
                                />
                                {entry.category.name}
                            </span>
                        )}
                        {entry.account && <span>· {entry.account.name}</span>}
                    </div>
                </div>
            </div>
            <div className="flex items-center gap-3">
                <span
                    className={`font-semibold ${entry.direction === 'outflow' ? 'text-rose-600' : 'text-emerald-600'}`}
                >
                    {signed(entry)}
                </span>
                {isPlanned && (
                    <Button size="small" type="primary" onClick={onPay}>
                        {entry.direction === 'inflow' ? 'Recebi' : 'Paguei'}
                    </Button>
                )}
            </div>
        </li>
    );
}

function CardBill({ card, today }: { card: MonthCard; today: string }) {
    const usedPercent =
        card.credit_limit && card.available_credit_limit !== null
            ? Math.round(
                  ((card.credit_limit - card.available_credit_limit) /
                      card.credit_limit) *
                      100,
              )
            : null;
    const dueSoon = card.bill_due_date !== null && card.bill_due_date >= today;

    return (
        <div className="rounded-2xl bg-slate-50 p-4">
            <div className="flex items-start justify-between gap-2">
                <div>
                    <p className="font-semibold text-slate-900">{card.name}</p>
                    <p className="text-xs text-slate-500">
                        {card.bill_close_date
                            ? `Fecha ${formatDate(card.bill_close_date)}`
                            : 'Fechamento não informado'}
                        {card.bill_due_date
                            ? ` · vence ${formatDate(card.bill_due_date)}`
                            : ''}
                    </p>
                </div>
                <p className="text-lg font-semibold text-slate-900">
                    {card.bill_amount !== null
                        ? formatCurrency(card.bill_amount)
                        : '--'}
                </p>
            </div>
            {card.minimum_payment !== null && dueSoon && (
                <p className="mt-1 text-xs text-slate-500">
                    Pagamento mínimo {formatCurrency(card.minimum_payment)}
                </p>
            )}
            {usedPercent !== null && (
                <div className="mt-2">
                    <Progress
                        percent={usedPercent}
                        size="small"
                        status={usedPercent >= 90 ? 'exception' : 'normal'}
                        format={() => `${usedPercent}% do limite`}
                    />
                    <p className="text-xs text-slate-500">
                        Limite livre{' '}
                        {formatCurrency(card.available_credit_limit ?? 0)} de{' '}
                        {formatCurrency(card.credit_limit ?? 0)}
                    </p>
                </div>
            )}
        </div>
    );
}
