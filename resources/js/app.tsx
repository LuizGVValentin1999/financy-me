import 'antd/dist/reset.css';
import '../css/app.css';
import './bootstrap';

import FlashToaster from '@/Components/FlashToaster';
import type { PageProps } from '@/types';
import { createInertiaApp } from '@inertiajs/react';
import { App as AntdApp, ConfigProvider } from 'antd';
import type { Locale } from 'antd/es/locale';
import ptBRModule from 'antd/locale/pt_BR.js';
import dayjs from 'dayjs';
import 'dayjs/locale/pt-br';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';

const appName = import.meta.env.VITE_APP_NAME || 'Financy-me';
const ptBR = (
    'default' in ptBRModule ? ptBRModule.default : ptBRModule
) as Locale;

dayjs.locale('pt-br');

if ('serviceWorker' in navigator) {
    window.addEventListener('load', () => {
        const isSecureContext =
            window.location.protocol === 'https:' ||
            window.location.hostname === 'localhost';

        if (isSecureContext) {
            navigator.serviceWorker.register('/sw.js').catch(() => {
                // Keep app startup resilient even if SW registration fails.
            });
        }
    });
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) =>
        resolvePageComponent(
            `./Pages/${name}.tsx`,
            import.meta.glob('./Pages/**/*.tsx'),
        ),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(
            <ConfigProvider
                locale={ptBR}
                theme={{
                    token: {
                        colorPrimary: '#5b7891',
                        colorPrimaryHover: '#6a87a0',
                        colorPrimaryActive: '#4a6680',
                        colorPrimaryBg: '#edf3f7',
                        colorPrimaryBgHover: '#e5eef4',
                        colorPrimaryBorder: '#bfd0dc',
                        colorPrimaryBorderHover: '#9db6c7',
                        colorPrimaryText: '#4a6680',
                        colorPrimaryTextHover: '#3f5a71',
                        colorPrimaryTextActive: '#435d74',
                        colorInfo: '#5b7891',
                        colorLink: '#5b7891',
                        colorLinkHover: '#6a87a0',
                        colorLinkActive: '#4a6680',
                        colorSuccess: '#1e7a8a',
                        colorError: '#be3d2a',
                        colorBorder: '#e8ddd0',
                        colorBorderSecondary: '#efe6da',
                        colorBgContainer: '#ffffff',
                        colorBgElevated: '#ffffff',
                        colorText: '#334155',
                        colorTextPlaceholder: '#94a3b8',
                        borderRadius: 16,
                        fontFamily: 'Manrope, sans-serif',
                    },
                    components: {
                        Button: {
                            borderRadius: 999,
                            controlHeight: 48,
                            fontWeight: 600,
                            primaryShadow:
                                '0 16px 40px -18px rgba(91, 120, 145, 0.45)',
                            dangerShadow:
                                '0 14px 30px -18px rgba(190, 61, 42, 0.75)',
                        },
                        Input: {
                            borderRadiusLG: 16,
                            controlHeightLG: 48,
                        },
                        DatePicker: {
                            borderRadiusLG: 16,
                            controlHeightLG: 48,
                        },
                        Select: {
                            borderRadiusLG: 16,
                            controlHeightLG: 48,
                            optionSelectedBg: 'rgba(111, 142, 168, 0.14)',
                        },
                        Tabs: {
                            inkBarColor: '#5b7891',
                            itemActiveColor: '#4a6680',
                            itemHoverColor: '#6a87a0',
                            itemSelectedColor: '#4a6680',
                        },
                        Modal: {
                            borderRadiusLG: 24,
                        },
                    },
                }}
            >
                <AntdApp>
                    <FlashToaster
                        initialFlash={
                            (props.initialPage.props as unknown as PageProps)
                                .flash
                        }
                    />
                    <App {...props} />
                </AntdApp>
            </ConfigProvider>,
        );
    },
    progress: {
        color: '#e07a5f',
    },
});
