import Notice from '@/Components/Notice';
import SectionCard from '@/Components/SectionCard';
import StatCard from '@/Components/StatCard';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { formatCurrency, formatDate } from '@/lib/format';
import type {
    PricesPageProps,
    ProductPriceRow,
    StoreRankingRow,
} from '@/Pages/Prices/types';
import { Head, Link, router } from '@inertiajs/react';
import { Button, Empty, Input, Segmented, Tag } from 'antd';
import {
    ArrowDownRight,
    ArrowUpRight,
    ExternalLink,
    RefreshCw,
    Search,
} from 'lucide-react';
import { useMemo, useState } from 'react';

const PAGE_SIZE = 24;
const STORES_PREVIEW = 5;
const MENOR_PRECO_URL = 'https://menorpreco.notaparana.pr.gov.br/app';

type ProductFilter = 'all' | 'compared' | 'rising' | 'above';

const FILTERS: { value: ProductFilter; label: string }[] = [
    { value: 'all', label: 'Todos' },
    { value: 'compared', label: 'Em 2+ mercados' },
    { value: 'rising', label: 'Subiram' },
    { value: 'above', label: 'Paguei mais caro' },
];

function percent(value: number) {
    return `${value.toLocaleString('pt-BR', { maximumFractionDigits: 1 })}%`;
}

function shortDate(value: string) {
    const [year, month, day] = value.split('-');

    return `${day}/${month}/${year.slice(2)}`;
}

function normalize(value: string) {
    return value
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase();
}

function menorPrecoHref(term: string, local: string) {
    const params = new URLSearchParams({ termo: term });
    if (local) params.set('local', local);

    return `${MENOR_PRECO_URL}?${params.toString()}`;
}

export default function PricesIndex({
    months,
    summary,
    stores,
    products,
    menor_preco_local,
}: PricesPageProps) {
    const [refreshing, setRefreshing] = useState(false);
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<ProductFilter>('all');
    const [visible, setVisible] = useState(PAGE_SIZE);
    const [showAllStores, setShowAllStores] = useState(false);

    const reload = (nextMonths = months) => {
        setRefreshing(true);
        router.get(
            route('prices.index'),
            nextMonths === 6 ? {} : { months: nextMonths },
            {
                preserveScroll: true,
                preserveState: true,
                replace: true,
                onFinish: () => setRefreshing(false),
            },
        );
    };

    const filtered = useMemo(() => {
        const term = normalize(query.trim());

        return products.filter((product) => {
            if (
                term &&
                !normalize(
                    [product.name, product.brand, product.category]
                        .filter(Boolean)
                        .join(' '),
                ).includes(term)
            ) {
                return false;
            }

            if (filter === 'compared') return product.stores_count > 1;
            if (filter === 'rising') return (product.change_percent ?? 0) >= 5;
            if (filter === 'above') return product.above_best_percent !== null;

            return true;
        });
    }, [products, query, filter]);

    const overpaid = products.filter(
        (product) => product.above_best_percent !== null,
    ).length;
    const cheapestStore = stores.find(
        (store) => store.price_index !== null && store.compared_products >= 3,
    );

    return (
        <AuthenticatedLayout
            header={
                <div className="flex flex-col gap-4 sm:flex-row sm:flex-wrap sm:items-end sm:justify-between">
                    <div>
                        <p className="text-sm uppercase tracking-[0.28em] text-slate-400">
                            Preços
                        </p>
                        <h1 className="mt-2 text-[1.75rem] font-semibold leading-tight text-slate-900 sm:text-4xl">
                            Onde comprar mais barato.
                        </h1>
                        <p className="mt-2 max-w-2xl text-sm leading-6 text-slate-500">
                            Comparação feita com as notas das suas compras. Para
                            ver o preço de hoje em todos os mercados da região,
                            toque em “Ver no Menor Preço” em cada produto.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Segmented
                            value={months}
                            onChange={(value) => reload(Number(value))}
                            options={[
                                { value: 3, label: '3 meses' },
                                { value: 6, label: '6 meses' },
                                { value: 12, label: '12 meses' },
                            ]}
                        />
                        <Button
                            icon={<RefreshCw className="h-4 w-4" />}
                            loading={refreshing}
                            onClick={() => reload()}
                        >
                            Atualizar
                        </Button>
                    </div>
                </div>
            }
        >
            <Head title="Preços" />

            {products.length === 0 ? (
                <SectionCard
                    title="Ainda não há compras para comparar"
                    description="Escaneie o QR Code das notas fiscais das suas compras. Cada nota traz o mercado e o preço de cada item, e a comparação aparece aqui."
                >
                    <Link
                        href={route('purchases.index')}
                        className="inline-flex rounded-full bg-[#0f172a] px-5 py-3 text-sm font-semibold text-white"
                    >
                        Ir para Compras
                    </Link>
                </SectionCard>
            ) : (
                <div className="space-y-6">
                    <div className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-4">
                        <StatCard
                            label="Economia possível"
                            value={formatCurrency(summary.possible_saving)}
                            hint={`Nos últimos ${summary.saving_window_days} dias, comprando no mercado mais barato.`}
                            tone="bg-[#eef7f1]"
                        />
                        <StatCard
                            label="Produtos comparados"
                            value={String(summary.compared)}
                            hint={`De ${summary.products} produtos, comprados em 2+ mercados.`}
                            tone="bg-[#edf3ff]"
                        />
                        <StatCard
                            label="Mercados"
                            value={String(summary.stores)}
                            hint="Onde você comprou no período."
                        />
                        <StatCard
                            label="Preços em alta"
                            value={String(summary.rising)}
                            hint={
                                summary.falling > 0
                                    ? `${summary.falling} ${summary.falling === 1 ? 'caiu' : 'caíram'} no período.`
                                    : 'Subiram 5% ou mais no período.'
                            }
                            tone="bg-[#fff1ec]"
                        />
                    </div>

                    {(summary.possible_saving > 0 ||
                        cheapestStore ||
                        overpaid > 0) && (
                        <ul className="space-y-2.5">
                            {cheapestStore && (
                                <Notice
                                    tone="positive"
                                    title={`${cheapestStore.store} é o mais barato entre os seus mercados`}
                                    description={`Foi o menor preço em ${cheapestStore.cheapest_count} de ${cheapestStore.compared_products} produtos que você comprou em mais de um lugar.`}
                                />
                            )}
                            {overpaid > 0 && (
                                <Notice
                                    tone="warning"
                                    title={`${overpaid} ${overpaid === 1 ? 'produto saiu' : 'produtos saíram'} mais caro na última compra`}
                                    description="Outro mercado que você usa estava pelo menos 5% mais barato. Use o filtro “Paguei mais caro” para ver quais."
                                />
                            )}
                            <Notice
                                tone="info"
                                title="Preço de hoje na sua região"
                                description="Esta comparação usa só o que você comprou. O Menor Preço, do Nota Paraná, mostra o preço das últimas vendas em todos os mercados num raio de até 20 km."
                            />
                        </ul>
                    )}

                    {stores.length > 0 && (
                        <SectionCard
                            title="Seus mercados"
                            description="Do mais barato para o mais caro, comparando os produtos que você comprou em mais de um lugar."
                        >
                            <ul className="divide-y divide-slate-100">
                                {(showAllStores
                                    ? stores
                                    : stores.slice(0, STORES_PREVIEW)
                                ).map((store, index) => (
                                    <StoreRow
                                        key={store.key}
                                        store={store}
                                        position={index + 1}
                                    />
                                ))}
                            </ul>
                            {stores.length > STORES_PREVIEW && (
                                <div className="mt-3 flex justify-center">
                                    <Button
                                        type="text"
                                        onClick={() =>
                                            setShowAllStores(
                                                (current) => !current,
                                            )
                                        }
                                    >
                                        {showAllStores
                                            ? 'Mostrar menos'
                                            : `Ver todos (${stores.length})`}
                                    </Button>
                                </div>
                            )}
                        </SectionCard>
                    )}

                    <SectionCard
                        title="Produtos"
                        description="Último preço pago, o melhor preço entre os seus mercados e como o preço mudou."
                    >
                        <div className="mb-4 flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
                            <Input
                                allowClear
                                prefix={
                                    <Search className="h-4 w-4 text-slate-400" />
                                }
                                placeholder="Buscar produto"
                                value={query}
                                onChange={(event) => {
                                    setQuery(event.target.value);
                                    setVisible(PAGE_SIZE);
                                }}
                                className="md:max-w-xs"
                            />
                            <div className="app-no-scrollbar -mx-1 overflow-x-auto px-1">
                                <Segmented
                                    value={filter}
                                    onChange={(value) => {
                                        setFilter(value as ProductFilter);
                                        setVisible(PAGE_SIZE);
                                    }}
                                    options={FILTERS}
                                />
                            </div>
                        </div>

                        {filtered.length === 0 ? (
                            <Empty description="Nenhum produto com esse filtro." />
                        ) : (
                            <>
                                <div className="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3">
                                    {filtered
                                        .slice(0, visible)
                                        .map((product) => (
                                            <ProductCard
                                                key={product.id}
                                                product={product}
                                                local={menor_preco_local}
                                            />
                                        ))}
                                </div>
                                {filtered.length > visible && (
                                    <div className="mt-4 flex justify-center">
                                        <Button
                                            onClick={() =>
                                                setVisible(
                                                    (current) =>
                                                        current + PAGE_SIZE,
                                                )
                                            }
                                        >
                                            Mostrar mais (
                                            {filtered.length - visible})
                                        </Button>
                                    </div>
                                )}
                            </>
                        )}
                    </SectionCard>

                    <p className="px-1 text-xs leading-5 text-slate-400">
                        Os preços são os que aparecem nas suas notas e podem ter
                        mudado. O preço de cada mercado é o da última compra lá,
                        nos últimos 4 meses.
                    </p>
                </div>
            )}
        </AuthenticatedLayout>
    );
}

function StoreRow({
    store,
    position,
}: {
    store: StoreRankingRow;
    position: number;
}) {
    const index = store.price_index;
    let badge: { color: string; text: string } | null = null;

    if (index !== null) {
        badge =
            index <= 100.5
                ? { color: 'green', text: 'Mais barato' }
                : {
                      color: index > 108 ? 'red' : 'orange',
                      text: `+${percent(index - 100)} em média`,
                  };
    }

    return (
        <li className="flex items-center gap-3 py-3 first:pt-0 last:pb-0">
            <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-slate-100 text-sm font-semibold text-slate-600">
                {position}
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2">
                    <p className="truncate font-semibold text-slate-900">
                        {store.store}
                    </p>
                    {badge && (
                        <Tag color={badge.color} className="!m-0">
                            {badge.text}
                        </Tag>
                    )}
                </div>
                <p className="mt-0.5 text-xs text-slate-500">
                    {store.compared_products > 0
                        ? `Mais barato em ${store.cheapest_count} de ${store.compared_products}`
                        : 'Nada em comum com outros mercados'}
                    {' · '}
                    {store.visits} {store.visits === 1 ? 'compra' : 'compras'}
                    <span className="hidden sm:inline">
                        {' · última em '}
                        {formatDate(store.last_date)}
                    </span>
                </p>
            </div>
            <p className="shrink-0 text-right text-sm font-semibold tabular-nums text-slate-900">
                {formatCurrency(store.spent)}
                <span className="block text-xs font-normal text-slate-400">
                    gasto
                </span>
            </p>
        </li>
    );
}

function ProductCard({
    product,
    local,
}: {
    product: ProductPriceRow;
    local: string;
}) {
    const change = product.change_percent;
    const prices = product.store_prices.filter((price) => !price.stale);
    const cheapest = prices[0]?.price ?? 0;
    const lastKey = prices.find(
        (price) => price.store === product.last_store,
    )?.key;

    return (
        <article className="flex min-w-0 flex-col rounded-[22px] border border-slate-100 bg-white p-4">
            <div className="flex items-start justify-between gap-3">
                <div className="min-w-0">
                    <p className="line-clamp-2 font-semibold leading-tight text-slate-900">
                        {product.name}
                    </p>
                    <p className="mt-1 truncate text-xs text-slate-500">
                        {[product.brand, product.category]
                            .filter(Boolean)
                            .join(' · ') ||
                            `${product.purchases} ${product.purchases === 1 ? 'compra' : 'compras'}`}
                    </p>
                </div>
                <div className="shrink-0 text-right">
                    <p className="font-semibold tabular-nums text-slate-900">
                        {formatCurrency(product.last_price)}
                        <span className="text-xs font-normal text-slate-400">
                            /{product.unit}
                        </span>
                    </p>
                    <p className="text-xs text-slate-400">
                        {formatDate(product.last_date)}
                    </p>
                </div>
            </div>

            <div className="mt-3 flex flex-wrap gap-1.5">
                {change !== null && Math.abs(change) >= 5 && (
                    <Tag
                        color={change > 0 ? 'red' : 'green'}
                        className="!m-0 inline-flex items-center gap-1"
                    >
                        {change > 0 ? (
                            <ArrowUpRight className="h-3 w-3" />
                        ) : (
                            <ArrowDownRight className="h-3 w-3" />
                        )}
                        {change > 0 ? '+' : ''}
                        {percent(change)} desde {formatDate(product.first_date)}
                    </Tag>
                )}
                {product.above_best_percent !== null && (
                    <Tag color="orange" className="!m-0">
                        Pagou {percent(product.above_best_percent)} a mais
                    </Tag>
                )}
                {product.min_price <
                    (product.best_price ?? product.last_price) && (
                    <Tag className="!m-0 whitespace-normal">
                        Menor já pago: {formatCurrency(product.min_price)} em{' '}
                        {shortDate(product.min_date)}
                    </Tag>
                )}
            </div>

            {prices.length > 0 && (
                <ul className="mt-3 space-y-1">
                    {prices.slice(0, 4).map((price, index) => {
                        const isBest = index === 0 && prices.length > 1;
                        const diff =
                            cheapest > 0
                                ? (price.price / cheapest - 1) * 100
                                : 0;

                        return (
                            <li
                                key={price.key}
                                className={`flex items-center justify-between gap-3 rounded-xl px-2.5 py-1.5 text-xs ${isBest ? 'bg-emerald-50' : 'bg-slate-50'}`}
                            >
                                <span
                                    className={`min-w-0 truncate ${isBest ? 'font-semibold text-emerald-700' : 'text-slate-600'}`}
                                >
                                    {price.store}
                                    {price.key === lastKey && (
                                        <span className="font-normal text-slate-400">
                                            {' '}
                                            · última
                                        </span>
                                    )}
                                </span>
                                <span className="shrink-0 tabular-nums text-slate-700">
                                    {!isBest && diff >= 0.5 && (
                                        <span className="mr-1.5 text-slate-400">
                                            +{percent(diff)}
                                        </span>
                                    )}
                                    {formatCurrency(price.price)}
                                </span>
                            </li>
                        );
                    })}
                    {prices.length > 4 && (
                        <li className="text-xs text-slate-400">
                            + {prices.length - 4} mercados
                        </li>
                    )}
                </ul>
            )}

            <div className="mt-auto pt-3">
                <a
                    href={menorPrecoHref(product.search_term, local)}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="inline-flex items-center gap-1.5 text-sm font-semibold text-[#4a6680] hover:text-[#3f5a71]"
                >
                    Ver no Menor Preço
                    <ExternalLink className="h-3.5 w-3.5" />
                </a>
            </div>
        </article>
    );
}
