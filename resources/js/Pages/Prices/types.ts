export interface StorePrice {
    key: string;
    store: string;
    price: number;
    date: string;
    min_price: number;
    purchases: number;
    stale: boolean;
}

export interface PricePoint {
    date: string;
    price: number;
    store: string;
}

export interface ProductPriceRow {
    id: number;
    name: string;
    brand: string | null;
    unit: string;
    category: string | null;
    search_term: string;
    purchases: number;
    stores_count: number;
    last_price: number;
    last_store: string;
    last_date: string;
    min_price: number;
    min_store: string;
    min_date: string;
    max_price: number;
    avg_price: number;
    first_price: number;
    first_date: string;
    change_percent: number | null;
    best_store: string | null;
    best_price: number | null;
    above_best_percent: number | null;
    store_prices: StorePrice[];
    history: PricePoint[];
}

export interface StoreRankingRow {
    key: string;
    store: string;
    spent: number;
    visits: number;
    last_date: string;
    compared_products: number;
    cheapest_count: number;
    price_index: number | null;
}

export interface PricesPageProps {
    months: number;
    summary: {
        products: number;
        compared: number;
        stores: number;
        possible_saving: number;
        rising: number;
        falling: number;
        saving_window_days: number;
    };
    stores: StoreRankingRow[];
    products: ProductPriceRow[];
    menor_preco_local: string;
}
