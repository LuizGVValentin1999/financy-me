import ApplicationLogo from '@/Components/ApplicationLogo';
import QuickEntryModal from '@/Components/QuickEntryModal';
import { useAutoSyncOnFocus } from '@/hooks/useAutoSyncOnFocus';
import { PageProps } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { Drawer, Menu, type MenuProps } from 'antd';
import {
    BadgePercent,
    Boxes,
    CalendarDays,
    CircleDollarSign,
    Landmark,
    LayoutDashboard,
    LogOut,
    Menu as MenuIcon,
    PackageOpen,
    Plus,
    ReceiptText,
    Repeat,
    ScrollText,
    Tags,
    TrendingUp,
    UserCircle2,
    Wallet,
    type LucideIcon,
} from 'lucide-react';
import { PropsWithChildren, ReactNode, useMemo, useState } from 'react';

type NavigationItem = {
    key: string;
    label: string;
    href: string;
    active: boolean;
    icon: LucideIcon;
    group: NavigationGroup;
};

type NavigationGroup = 'Finanças' | 'Casa e estoque' | 'Conta';
const NAVIGATION_GROUPS: NavigationGroup[] = [
    'Finanças',
    'Casa e estoque',
    'Conta',
];

function SidebarContent({
    navigation,
    selectedKey,
    user,
    onNavigate,
    onQuickEntry,
}: {
    navigation: NavigationItem[];
    selectedKey?: string;
    user: NonNullable<PageProps['auth']['user']>;
    onNavigate: (key: string) => void;
    onQuickEntry: () => void;
}) {
    const menuItems: MenuProps['items'] = useMemo(
        () =>
            NAVIGATION_GROUPS.map((group) => ({
                type: 'group' as const,
                key: group,
                label: group,
                children: navigation
                    .filter((item) => item.group === group)
                    .map((item) => ({
                        key: item.key,
                        icon: <item.icon className="h-4 w-4" />,
                        label: item.label,
                    })),
            })),
        [navigation],
    );

    return (
        <>
            <Link href="/" className="flex items-center gap-4">
                <ApplicationLogo className="h-12 w-12 text-[#f8f4ec]" />
                <div>
                    <p className="text-xs uppercase tracking-[0.3em] text-slate-400">
                        Financy Me
                    </p>
                    <h1 className="text-2xl font-semibold text-[#f8f4ec]">
                        Casa em ordem.
                    </h1>
                </div>
            </Link>

            <button
                type="button"
                onClick={onQuickEntry}
                className="mt-6 inline-flex w-full items-center justify-center gap-2 rounded-2xl bg-[#e07a5f] px-4 py-3 text-sm font-semibold text-white shadow-[0_16px_30px_-18px_rgba(224,122,95,0.9)] transition hover:brightness-105"
            >
                <Plus className="h-4 w-4" />
                Novo lançamento
            </button>

            <Menu
                mode="inline"
                selectedKeys={selectedKey ? [selectedKey] : []}
                items={menuItems}
                className="app-ant-menu mt-4"
                onClick={({ key }) => onNavigate(String(key))}
            />

            <div className="mt-auto rounded-[28px] border border-white/10 bg-white/5 p-5">
                <p className="text-xs uppercase tracking-[0.28em] text-slate-400">
                    Casa ativa
                </p>
                <p className="mt-3 text-lg font-semibold text-white">
                    {user.currentHouse?.name || 'Sem casa'}
                </p>
                {user.currentHouse && (
                    <p className="text-xs text-slate-400">
                        {user.currentHouse.code}
                    </p>
                )}

                <div className="mb-5 mt-5 border-t border-white/10 pt-5">
                    <p className="text-xs uppercase tracking-[0.28em] text-slate-400">
                        Conta
                    </p>
                    <p className="mt-3 text-lg font-semibold text-white">
                        {user.name}
                    </p>
                    <p className="text-sm text-slate-300">{user.email}</p>
                </div>

                <Link
                    href={route('logout')}
                    method="post"
                    as="button"
                    className="mt-5 inline-flex items-center gap-2 rounded-full border border-white/15 px-4 py-2 text-sm font-semibold text-white transition hover:bg-white/10"
                >
                    <LogOut className="h-4 w-4" />
                    Sair
                </Link>
            </div>
        </>
    );
}

const BOTTOM_NAV_KEYS = ['month', 'financial', 'dashboard'] as const;

/** Barra fixa do celular: Meu mês, Financeiro, +, Painel e Mais. */
function MobileBottomNav({
    navigation,
    selectedKey,
    onNavigate,
    onQuickEntry,
    onMore,
}: {
    navigation: NavigationItem[];
    selectedKey?: string;
    onNavigate: (key: string) => void;
    onQuickEntry: () => void;
    onMore: () => void;
}) {
    const items = BOTTOM_NAV_KEYS.map(
        (key) => navigation.find((item) => item.key === key)!,
    );
    const moreActive =
        selectedKey !== undefined &&
        !BOTTOM_NAV_KEYS.includes(
            selectedKey as (typeof BOTTOM_NAV_KEYS)[number],
        );

    const tab = (
        key: string,
        label: string,
        Icon: LucideIcon,
        active: boolean,
        onClick: () => void,
    ) => (
        <button
            key={key}
            type="button"
            onClick={onClick}
            aria-current={active ? 'page' : undefined}
            className={`flex min-w-0 flex-1 flex-col items-center gap-1 py-2 text-[11px] font-semibold transition ${
                active ? 'text-slate-900' : 'text-slate-400'
            }`}
        >
            <Icon className="h-5 w-5" strokeWidth={active ? 2.4 : 2} />
            <span className="truncate">{label}</span>
        </button>
    );

    return (
        <nav
            className="app-bottom-nav fixed inset-x-0 bottom-0 z-40 border-t border-slate-200/80 bg-white/95 backdrop-blur-xl lg:hidden"
            aria-label="Navegação principal"
        >
            <div className="mx-auto flex max-w-lg items-end px-2">
                {tab(
                    items[0].key,
                    items[0].label,
                    items[0].icon,
                    selectedKey === items[0].key,
                    () => onNavigate(items[0].key),
                )}
                {tab(
                    items[1].key,
                    items[1].label,
                    items[1].icon,
                    selectedKey === items[1].key,
                    () => onNavigate(items[1].key),
                )}
                <div className="flex flex-1 justify-center">
                    <button
                        type="button"
                        onClick={onQuickEntry}
                        aria-label="Novo lançamento"
                        className="-mt-5 flex h-14 w-14 items-center justify-center rounded-full bg-[#e07a5f] text-white shadow-[0_14px_30px_-12px_rgba(224,122,95,0.95)] transition active:scale-95"
                    >
                        <Plus className="h-7 w-7" />
                    </button>
                </div>
                {tab(
                    items[2].key,
                    items[2].label,
                    items[2].icon,
                    selectedKey === items[2].key,
                    () => onNavigate(items[2].key),
                )}
                {tab('more', 'Mais', MenuIcon, moreActive, onMore)}
            </div>
        </nav>
    );
}

export default function AuthenticatedLayout({
    header,
    children,
}: PropsWithChildren<{ header?: ReactNode }>) {
    const { auth } = usePage<PageProps>().props;
    const user = auth.user!;
    const [mobileMenuOpen, setMobileMenuOpen] = useState(false);
    const [quickEntryOpen, setQuickEntryOpen] = useState(false);

    const openQuickEntry = () => {
        setMobileMenuOpen(false);
        setQuickEntryOpen(true);
    };

    const navigation: NavigationItem[] = [
        {
            key: 'month',
            label: 'Meu mês',
            href: route('month'),
            active: route().current('month'),
            icon: CalendarDays,
            group: 'Finanças',
        },
        {
            key: 'dashboard',
            label: 'Painel',
            href: route('dashboard'),
            active: route().current('dashboard'),
            icon: LayoutDashboard,
            group: 'Finanças',
        },
        {
            key: 'financial',
            label: 'Financeiro',
            href: route('financial.index'),
            active: route().current('financial.*'),
            icon: CircleDollarSign,
            group: 'Finanças',
        },
        {
            key: 'recurring',
            label: 'Contas fixas',
            href: route('recurring.index'),
            active: route().current('recurring.*'),
            icon: Repeat,
            group: 'Finanças',
        },
        {
            key: 'accounts',
            label: 'Contas',
            href: route('accounts.index'),
            active: route().current('accounts.*'),
            icon: Wallet,
            group: 'Finanças',
        },
        {
            key: 'bank',
            label: 'Open Finance',
            href: route('bank.index'),
            active: route().current('bank.*'),
            icon: Landmark,
            group: 'Finanças',
        },
        {
            key: 'investments',
            label: 'Investimentos',
            href: route('investments.index'),
            active: route().current('investments.*'),
            icon: TrendingUp,
            group: 'Finanças',
        },
        {
            key: 'categories',
            label: 'Categorias',
            href: route('categories.index'),
            active: route().current('categories.*'),
            icon: Tags,
            group: 'Finanças',
        },
        {
            key: 'products',
            label: 'Produtos',
            href: route('products.index'),
            active: route().current('products.*'),
            icon: Boxes,
            group: 'Casa e estoque',
        },
        {
            key: 'stock',
            label: 'Estoque',
            href: route('stock.index'),
            active: route().current('stock.*'),
            icon: PackageOpen,
            group: 'Casa e estoque',
        },
        {
            key: 'purchases',
            label: 'Compras',
            href: route('purchases.index'),
            active: route().current('purchases.*'),
            icon: ReceiptText,
            group: 'Casa e estoque',
        },
        {
            key: 'prices',
            label: 'Preços',
            href: route('prices.index'),
            active: route().current('prices.*'),
            icon: BadgePercent,
            group: 'Casa e estoque',
        },
        {
            key: 'invoices',
            label: 'Notas fiscais',
            href: route('invoices.index'),
            active: route().current('invoices.*'),
            icon: ScrollText,
            group: 'Casa e estoque',
        },
        {
            key: 'profile',
            label: 'Perfil',
            href: route('profile.edit'),
            active: route().current('profile.*'),
            icon: UserCircle2,
            group: 'Conta',
        },
    ];

    const selectedKey = navigation.find((item) => item.active)?.key;
    useAutoSyncOnFocus();

    const handleNavigate = (key: string) => {
        const item = navigation.find((entry) => entry.key === key);

        if (!item) {
            return;
        }

        setMobileMenuOpen(false);
        router.visit(item.href);
    };

    return (
        <div className="app-safe-screen w-full px-3 py-3 sm:px-4 lg:px-5">
            <div className="app-safe-frame flex w-full gap-3 lg:gap-4 xl:gap-5">
                <aside className="app-sidebar hidden w-[272px] shrink-0 rounded-[32px] border border-white/70 bg-[#0f172a] p-6 text-white shadow-[0_30px_90px_-35px_rgba(15,23,42,0.88)] lg:flex lg:flex-col xl:w-[296px]">
                    <SidebarContent
                        navigation={navigation}
                        selectedKey={selectedKey}
                        user={user}
                        onNavigate={handleNavigate}
                        onQuickEntry={openQuickEntry}
                    />
                </aside>

                <div className="bg-white/78 flex min-w-0 flex-1 flex-col overflow-hidden rounded-[28px] border border-white/80 shadow-[0_25px_80px_-40px_rgba(15,23,42,0.35)] backdrop-blur-xl lg:rounded-[32px]">
                    <div className="flex items-center justify-between border-b border-slate-200/80 px-4 py-3 sm:px-6 lg:hidden">
                        <Link
                            href="/"
                            className="flex min-w-0 items-center gap-3"
                        >
                            <ApplicationLogo className="h-10 w-10 shrink-0 text-slate-900" />
                            <div className="min-w-0">
                                <p className="text-xs uppercase tracking-[0.25em] text-slate-400">
                                    Financy Me
                                </p>
                                <p className="truncate text-lg font-semibold text-slate-900">
                                    {user.name}
                                </p>
                            </div>
                        </Link>
                    </div>

                    <div className="flex-1 px-4 pb-28 pt-4 sm:px-6 sm:pb-28 sm:pt-6 lg:px-8 lg:py-7 xl:px-10">
                        {header && <div className="mb-4 sm:mb-6">{header}</div>}

                        <main className="w-full">{children}</main>
                    </div>
                </div>
            </div>

            <MobileBottomNav
                navigation={navigation}
                selectedKey={selectedKey}
                onNavigate={handleNavigate}
                onQuickEntry={openQuickEntry}
                onMore={() => setMobileMenuOpen(true)}
            />

            <QuickEntryModal
                isOpen={quickEntryOpen}
                onClose={() => setQuickEntryOpen(false)}
            />

            <Drawer
                open={mobileMenuOpen}
                onClose={() => setMobileMenuOpen(false)}
                placement="left"
                size="default"
                closable={false}
                className="app-mobile-drawer"
                rootClassName="app-mobile-drawer"
                styles={{
                    wrapper: {
                        width: 320,
                        maxWidth: '100vw',
                    },
                    body: {
                        padding: 0,
                        background: '#0f172a',
                    },
                    header: {
                        display: 'none',
                    },
                }}
            >
                <SidebarContent
                    navigation={navigation}
                    selectedKey={selectedKey}
                    user={user}
                    onNavigate={handleNavigate}
                    onQuickEntry={openQuickEntry}
                />
            </Drawer>
        </div>
    );
}
