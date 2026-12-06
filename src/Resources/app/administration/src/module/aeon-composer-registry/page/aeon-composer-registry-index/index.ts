import template from './aeon-composer-registry-index.html.twig';

const { Mixin } = Shopware;
const BASE = '/_action/aeon-composer-registry';

interface Registry {
    url: string;
    hasAuth: boolean;
}

interface Package {
    name: string;
    label: Record<string, string>;
    description: Record<string, string>;
    latestVersion: string | null;
    newestVersion: string;
    registry: string;
    technicalName: string | null;
    installedVersion: string | null;
    isInstalled: boolean;
    isActive: boolean;
    updateAvailable: boolean;
}

function http() {
    return Shopware.Application.getContainer('init').httpClient;
}

function headers() {
    return {
        Authorization: `Bearer ${Shopware.Service('loginService').getToken()}`,
    };
}

function errorDetail(error: any): string {
    return (
        error?.response?.data?.errors?.[0]?.detail ??
        error?.message ??
        String(error)
    );
}

export default Shopware.Component.wrapComponentConfig({
    template,

    mixins: [Mixin.getByName('notification')],

    // extensionStoreActionService = core's own install/update/activate client (sw-extension module).
    inject: ['acl', 'extensionStoreActionService'],

    data() {
        return {
            registries: [] as Registry[],
            packages: [] as Package[],
            registryErrors: {} as Record<string, string>,
            isLoadingRegistries: false,
            isLoadingPackages: false,
            busyPackage: null as string | null,
            form: { url: '', username: '', token: '' },
        };
    },

    computed: {
        registryColumns() {
            return [
                {
                    property: 'url',
                    label: this.$tc(
                        'aeon-composer-registry.registries.columnUrl'
                    ),
                    primary: true,
                },
                {
                    property: 'hasAuth',
                    label: this.$tc(
                        'aeon-composer-registry.registries.columnAuth'
                    ),
                },
            ];
        },

        packageColumns() {
            return [
                {
                    property: 'label',
                    label: this.$tc(
                        'aeon-composer-registry.packages.columnName'
                    ),
                    primary: true,
                },
                {
                    property: 'installedVersion',
                    label: this.$tc(
                        'aeon-composer-registry.packages.columnInstalled'
                    ),
                },
                {
                    property: 'latestVersion',
                    label: this.$tc(
                        'aeon-composer-registry.packages.columnLatest'
                    ),
                },
                {
                    property: 'status',
                    label: this.$tc(
                        'aeon-composer-registry.packages.columnStatus'
                    ),
                },
            ];
        },

        canEdit(): boolean {
            return this.acl.can('aeon_composer_registry.editor');
        },
    },

    created() {
        this.loadRegistries();
        this.loadPackages();
    },

    methods: {
        localized(map: Record<string, string>, fallback: string): string {
            const locale = Shopware.Store.get('session').currentLocale;
            return map?.[locale] ?? map?.['en-GB'] ?? fallback;
        },

        async loadRegistries() {
            this.isLoadingRegistries = true;
            try {
                const { data } = await http().get(`${BASE}/registries`, {
                    headers: headers(),
                });
                this.registries = data.registries;
            } finally {
                this.isLoadingRegistries = false;
            }
        },

        async loadPackages() {
            this.isLoadingPackages = true;
            try {
                const { data } = await http().get(`${BASE}/packages`, {
                    headers: headers(),
                });
                this.packages = data.packages;
                this.registryErrors = data.errors;
            } catch (error) {
                this.createNotificationError({ message: errorDetail(error) });
            } finally {
                this.isLoadingPackages = false;
            }
        },

        async onAddRegistry() {
            try {
                const { data } = await http().post(
                    `${BASE}/registries`,
                    this.form,
                    { headers: headers() }
                );
                this.registries = data.registries;
                this.form = { url: '', username: '', token: '' };
                await this.loadPackages();
            } catch (error) {
                this.createNotificationError({ message: errorDetail(error) });
            }
        },

        async onRemoveRegistry(url: string) {
            const { data } = await http().post(
                `${BASE}/registries/remove`,
                { url },
                { headers: headers() }
            );
            this.registries = data.registries;
            await this.loadPackages();
        },

        actionLabel(item: Package): string | null {
            if (!item.latestVersion) {
                return null;
            }
            if (!item.technicalName || !item.isInstalled) {
                return this.$tc(
                    'aeon-composer-registry.packages.buttonInstall'
                );
            }
            if (item.updateAvailable) {
                return this.$tc('aeon-composer-registry.packages.buttonUpdate');
            }
            return null;
        },

        /**
         * Two steps on purpose: our route runs `composer require` + plugin refresh, then core's
         * extension routes run the lifecycle in fresh requests that load the new code.
         */
        async onRequire(item: Package) {
            this.busyPackage = item.name;
            try {
                const { data } = await http().post(
                    `${BASE}/require`,
                    { package: item.name, version: item.latestVersion },
                    { headers: headers(), timeout: 0 }
                );
                const name = data.technicalName as string;
                if (!data.isInstalled) {
                    await this.extensionStoreActionService.installExtension(
                        name,
                        'plugin'
                    );
                    await this.extensionStoreActionService.activateExtension(
                        name,
                        'plugin'
                    );
                } else if (item.updateAvailable) {
                    await this.extensionStoreActionService.updateExtension(
                        name,
                        'plugin',
                        false
                    );
                }
                // New plugin code (admin bundles, menu entries) only shows after a reload.
                window.location.reload();
            } catch (error) {
                this.createNotificationError({ message: errorDetail(error) });
            } finally {
                this.busyPackage = null;
            }
        },
    },
});
