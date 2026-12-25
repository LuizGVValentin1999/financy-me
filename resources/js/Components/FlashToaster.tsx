import { markServerFlash } from '@/lib/flashBus';
import { PageProps } from '@/types';
import { router } from '@inertiajs/react';
import { App as AntdApp } from 'antd';
import { useEffect, useRef } from 'react';

type Flash = PageProps['flash'] | undefined;

/**
 * Mostra as mensagens que o servidor manda depois de cada ação. Fica fora das
 * páginas, então continua montado entre navegações e mostra cada flash uma vez.
 */
export default function FlashToaster({
    initialFlash,
}: {
    initialFlash: Flash;
}) {
    const { message } = AntdApp.useApp();
    const shownInitial = useRef(false);

    useEffect(() => {
        const show = (flash: Flash) => {
            if (!flash) return;

            let shown = false;
            if (flash.error) {
                message.error(flash.error);
                shown = true;
            }
            if (flash.success) {
                message.success(flash.success);
                shown = true;
            }
            if (flash.info) {
                message.info(flash.info);
                shown = true;
            }
            if (shown) markServerFlash();
        };

        if (!shownInitial.current) {
            shownInitial.current = true;
            show(initialFlash);
        }

        return router.on('success', (event) => {
            show((event.detail.page.props as unknown as PageProps).flash);
        });
        // Registra uma vez só: o flash inicial e o ouvinte valem para a sessão toda.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    return null;
}
