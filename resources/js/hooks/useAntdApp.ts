import { serverJustFlashed } from '@/lib/flashBus';
import { App as AntdApp } from 'antd';
import { useMemo } from 'react';

/**
 * App do antd com um `message` que não repete o que o servidor já disse:
 * success/info logo depois de um flash do servidor são ignorados.
 */
export function useAntdApp() {
    const app = AntdApp.useApp();

    return useMemo(() => {
        const raw = app.message;
        const message: typeof raw = {
            ...raw,
            success: ((...args: Parameters<typeof raw.success>) =>
                serverJustFlashed()
                    ? undefined
                    : raw.success(...args)) as typeof raw.success,
            info: ((...args: Parameters<typeof raw.info>) =>
                serverJustFlashed()
                    ? undefined
                    : raw.info(...args)) as typeof raw.info,
        };

        return { ...app, message };
    }, [app]);
}
