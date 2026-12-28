import './styles.css';
import { definePterodactylExtension, useCurrentUser } from '@pterodactyl/sdk';
import { EggSoftware } from './EggSoftware';
import { useOpen, useSaid } from './plans';
import { named } from './named';

export default definePterodactylExtension({
    setup({ screens, forms }) {
        screens.register('main', named(() => import('./Page')), {
            // Only where Java or the Bedrock server is started. Other games do not see the entry.
            // And only where Plans leaves it open. The hook first: it is not to be skipped.
            visible: function useHere({ server }) {
                const open = useOpen('versions', server);
                return open && /(^|[\s/])(java\s|bedrock_server(?![\w-])|PocketMine-MP\.phar)/.test(server?.attributes.invocation ?? '');
            },
            // Said by the panel's own answer about the server, so nothing is asked for it.
            badge: function useNew({ server }) {
                return useSaid<{ new?: boolean }>('versions', server?.attributes.uuid)?.new ? 1 : null;
            },
        });
        // The panel answers it to administrators only, so nobody else is offered the page.
        screens.register('own', named(() => import('./Own')), { visible: () => useCurrentUser().rootAdmin });
        forms.extend('admin.egg', EggSoftware);
    },
});
