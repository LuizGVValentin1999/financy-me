import { useAntdApp } from '@/hooks/useAntdApp';
import { PageProps } from '@/types';
import { router } from '@inertiajs/react';
import { Switch } from 'antd';
import { useState } from 'react';

export default function WeeklySummaryForm({
    enabled,
    className = '',
}: {
    enabled: boolean;
    className?: string;
}) {
    const { message } = useAntdApp();
    const [saving, setSaving] = useState(false);

    const toggle = (checked: boolean) =>
        router.patch(
            route('profile.notifications'),
            { weekly_summary: checked },
            {
                preserveScroll: true,
                onStart: () => setSaving(true),
                onFinish: () => setSaving(false),
                onSuccess: (page) => {
                    const flash = (page.props as unknown as PageProps).flash;
                    message.success(flash?.success ?? 'Preferência salva.');
                },
                onError: () =>
                    message.error('Não foi possível salvar a preferência.'),
            },
        );

    return (
        <section className={className}>
            <header>
                <h2 className="text-xl font-semibold text-slate-900">
                    Resumo semanal por e-mail
                </h2>
                <p className="mt-1 text-sm text-gray-600">
                    Toda segunda de manhã: quanto você gastou na semana, as
                    contas dos próximos 7 dias, o que está atrasado, os
                    orçamentos perto do limite e a previsão de saldo do fim do
                    mês.
                </p>
            </header>

            <label className="mt-4 flex items-center gap-3">
                <Switch checked={enabled} loading={saving} onChange={toggle} />
                <span className="text-sm text-gray-700">
                    {enabled ? 'Ligado' : 'Desligado'}
                </span>
            </label>
        </section>
    );
}
