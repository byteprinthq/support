import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useIsTeam, useOpenCount, useOnServer, useServerUnread } from './api';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('mine', () => import('./Mine').then((page) => ({ default: page.Account })));
        screens.register('one', () => import('./One').then((page) => ({ default: page.AccountOne })));
        screens.register('inbox', () => import('./team/Desk'), { visible: useIsTeam, badge: useOpenCount });
        screens.register('case', () => import('./team/Desk'), { visible: useIsTeam });
        const visible = ({ server }: { server?: { attributes: { uuid: string } } }) => useOnServer(server?.attributes.uuid);
        screens.register('server', () => import('./Mine').then((page) => ({ default: page.OnServer })), { visible, badge: ({ server }) => useServerUnread(server?.attributes.uuid) });
        screens.register('server-one', () => import('./One').then((page) => ({ default: page.ServerOne })), { visible });
        screens.register('admin', () => import('./admin/Admin'));
    },
});
