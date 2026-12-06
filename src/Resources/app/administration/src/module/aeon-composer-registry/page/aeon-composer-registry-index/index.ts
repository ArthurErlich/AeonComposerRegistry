import template from './aeon-composer-registry-index.html.twig';
import './aeon-composer-registry-index.scss';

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
    isLocal: boolean;
    isSelf: boolean;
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

/**
 * Fuzzy match: every needle character must appear in order. Lower score = better;
 * plain substring hits beat scattered ones, gaps between hits cost their length.
 * ponytail: subsequence scoring, swap for a real lib (fuse.js) if registries grow to thousands of packages
 */
function fuzzyScore(needle: string, haystack: string): number | null {
    const n = needle.trim().toLowerCase();
    const h = haystack.toLowerCase();
    if (n === '') {
        return 0;
    }
    const index = h.indexOf(n);
    if (index !== -1) {
        return index / 1000;
    }
    let score = 1;
    let pos = -1;
    for (const char of n) {
        const next = h.indexOf(char, pos + 1);
        if (next === -1) {
            return null;
        }
        score += next - pos - 1;
        pos = next;
    }
    return score;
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
            activeTab: 'management',
            search: '',
            selected: [] as Package[],
            convertCandidate: null as Package | null,
        };
    },

    computed: {
        tabs() {
            return [
                {
                    name: 'management',
                    label: this.$tc('aeon-composer-registry.tabs.management'),
                },
                {
                    name: 'registries',
                    label: this.$tc('aeon-composer-registry.tabs.registries'),
                },
            ];
        },

        /** Only versions that fit the running Shopware, best fuzzy match first. */
        filteredPackages(): Package[] {
            return this.packages
                .filter((item: Package) => item.latestVersion !== null)
                .map((item: Package) => ({
                    item,
                    score: fuzzyScore(
                        this.search,
                        `${this.localized(item.label, item.name)} ${item.name}`
                    ),
                }))
                .filter(({ score }) => score !== null)
                .sort((a, b) => (a.score as number) - (b.score as number))
                .map(({ item }) => item);
        },

        installableSelection(): Package[] {
            return this.selected.filter((item: Package) =>
                this.isSelectable(item)
            );
        },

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
            // Self: Update only (backend: updateAvailable is false for a custom/plugins checkout).
            if (!item.latestVersion || (item.isSelf && !item.updateAvailable)) {
                return null;
            }
            if (item.isLocal) {
                return this.$tc(
                    'aeon-composer-registry.packages.buttonConvert'
                );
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
        /** Converting moves a local folder away and self-updates reload the page, so neither is bulk-installed. */
        isSelectable(item: Package): boolean {
            return !item.isLocal && !item.isSelf && !!this.actionLabel(item);
        },

        onAction(item: Package) {
            if (item.isLocal) {
                this.convertCandidate = item;
                return;
            }
            this.onRequire([item]);
        },

        async onConfirmConvert() {
            const item = this.convertCandidate as Package;
            this.convertCandidate = null;
            await this.onRequire([item]);
        },

        async requirePackage(item: Package) {
            this.busyPackage = item.name;
            const { data } = await http().post(
                `${BASE}/${item.isLocal ? 'convert' : 'require'}`,
                {
                    package: item.name,
                    version: item.latestVersion,
                    technicalName: item.technicalName,
                },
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
            } else if (data.upgradeVersion) {
                await this.extensionStoreActionService.updateExtension(
                    name,
                    'plugin',
                    false
                );
            }
        },

        /**
         * One package or the selection, strictly one after another: parallel `composer require`
         * runs would fight over composer.json / composer.lock.
         */
        async onRequire(items: Package[]) {
            try {
                for (const item of items) {
                    await this.requirePackage(item);
                }
                // New plugin code (admin bundles, menu entries) only shows after a reload.
                window.location.reload();
            } catch (error) {
                // Keep the error visible; packages before the failing one may already be installed.
                this.createNotificationError({ message: errorDetail(error) });
                await this.loadPackages();
            } finally {
                this.busyPackage = null;
            }
        },

        onSelectionChange(selection: Record<string, Package>) {
            this.selected = Object.values(selection);
        },
    },
});
