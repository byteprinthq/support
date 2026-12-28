import './styles.css';
import { definePterodactylExtension } from '@pterodactyl/sdk';
import { useIsTeam, useOpenCount, useOnServer, useServerUnread } from './api';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens }) {
        screens.register('mine', named(() => import('./Mine').then((page) => ({ default: page.Account }))));
        screens.register('one', named(() => import('./One').then((page) => ({ default: page.AccountOne }))));
        screens.register('inbox', named(() => import('./team/Desk')), { visible: useIsTeam, badge: useOpenCount });
        screens.register('case', named(() => import('./team/Desk')), { visible: useIsTeam });
        const visible = ({ server }: { server?: { attributes: { uuid: string } } }) => useOnServer(server?.attributes.uuid);
        screens.register('server', named(() => import('./Mine').then((page) => ({ default: page.OnServer }))), { visible, badge: ({ server }) => useServerUnread(server?.attributes.uuid) });
        screens.register('server-one', named(() => import('./One').then((page) => ({ default: page.ServerOne }))), { visible });
        screens.register('admin', named(() => import('./admin/Admin')));
    },
});
