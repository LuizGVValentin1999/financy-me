import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { PageProps } from '@/types';
import { Head } from '@inertiajs/react';
import DeleteUserForm from './Partials/DeleteUserForm';
import InstallAppShortcut from './Partials/InstallAppShortcut';
import ManageHousesForm from './Partials/ManageHousesForm';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';
import WeeklySummaryForm from './Partials/WeeklySummaryForm';

interface House {
    id: number;
    code: string;
    name: string;
    description?: string;
    role: 'admin' | 'member';
    is_active: boolean;
}

export default function Edit({
    mustVerifyEmail,
    status,
    houses,
    active_house_id,
    weekly_summary,
}: PageProps<{
    mustVerifyEmail: boolean;
    status?: string;
    houses: House[];
    active_house_id: number | null;
    weekly_summary: boolean;
}>) {
    const card =
        'rounded-[28px] border border-white/80 bg-white/90 p-4 shadow-[0_24px_70px_-38px_rgba(15,23,42,0.35)] sm:p-6';

    return (
        <AuthenticatedLayout
            header={
                <div>
                    <p className="text-sm uppercase tracking-[0.28em] text-slate-400">
                        Perfil
                    </p>
                    <h1 className="mt-2 text-[1.75rem] font-semibold leading-tight text-slate-900 sm:text-4xl">
                        Sua conta e suas casas.
                    </h1>
                </div>
            }
        >
            <Head title="Perfil" />

            <div className="grid gap-4 sm:gap-6 xl:grid-cols-2">
                <section className={`${card} xl:col-span-2`}>
                    <ManageHousesForm
                        houses={houses}
                        active_house_id={active_house_id}
                        className="max-w-4xl"
                    />
                </section>

                <section className={card}>
                    <UpdateProfileInformationForm
                        mustVerifyEmail={mustVerifyEmail}
                        status={status}
                        className="max-w-xl"
                    />
                </section>

                <section className={card}>
                    <WeeklySummaryForm
                        enabled={weekly_summary}
                        className="max-w-xl"
                    />
                </section>

                <section className={card}>
                    <UpdatePasswordForm className="max-w-xl" />
                </section>

                <section className={card}>
                    <InstallAppShortcut className="max-w-xl" />
                </section>

                <section className={`${card} xl:col-span-2`}>
                    <DeleteUserForm className="max-w-xl" />
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
