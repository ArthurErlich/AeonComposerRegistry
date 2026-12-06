import './acl';
import deDE from './snippet/de.json';
import enGB from './snippet/en.json';

Shopware.Component.register(
    'aeon-composer-registry-index',
    () => import('./page/aeon-composer-registry-index')
);
Shopware.Component.register(
    'aeon-composer-registry-detail',
    () => import('./page/aeon-composer-registry-detail')
);

Shopware.Module.register('aeon-composer-registry', {
    type: 'plugin',
    name: 'ComposerRegistry',
    title: 'aeon-composer-registry.general.mainMenuItemGeneral',
    description: 'aeon-composer-registry.general.descriptionTextModule',
    color: '#9AA8B5',
    icon: 'regular-plug',

    snippets: {
        'de-DE': deDE,
        'en-GB': enGB,
    },

    routes: {
        index: {
            component: 'aeon-composer-registry-index',
            path: 'index',
            meta: {
                parentPath: 'sw.settings.index.system',
                privilege: 'aeon_composer_registry.viewer',
            },
        },
        // Composer names contain a slash, hence two params.
        detail: {
            component: 'aeon-composer-registry-detail',
            path: 'detail/:vendor/:package',
            meta: {
                parentPath: 'aeon.composer.registry.index',
                privilege: 'aeon_composer_registry.viewer',
            },
        },
    },

    settingsItem: [
        {
            group: 'plugins',
            to: 'aeon.composer.registry.index',
            icon: 'regular-plug',
            privilege: 'aeon_composer_registry.viewer',
        },
    ],
});
