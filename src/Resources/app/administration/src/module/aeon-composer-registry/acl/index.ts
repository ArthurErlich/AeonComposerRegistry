Shopware.Service('privileges').addPrivilegeMappingEntry({
    category: 'permissions',
    parent: null,
    key: 'aeon_composer_registry',
    roles: {
        viewer: {
            privileges: ['aeon_composer_registry.viewer'],
            dependencies: [],
        },
        editor: {
            // Installing code: needs core's plugin maintenance right as well.
            privileges: [
                'aeon_composer_registry.editor',
                'system.plugin_maintain',
            ],
            dependencies: ['aeon_composer_registry.viewer'],
        },
    },
});
