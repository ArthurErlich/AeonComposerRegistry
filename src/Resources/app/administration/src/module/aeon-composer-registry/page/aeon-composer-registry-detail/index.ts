import template from './aeon-composer-registry-detail.html.twig';
import './aeon-composer-registry-detail.scss';
import {
    BASE,
    type Package,
    currentLocale,
    errorDetail,
    headers,
    http,
    localized,
} from '../../api';

const { Mixin } = Shopware;

interface Release {
    version: string;
    date: string | null;
    groups: { title: string | null; items: string[] }[];
}

interface Detail extends Package {
    shownVersion: string;
    releaseDate: string | null;
    installedAt: string | null;
    upgradedAt: string | null;
    license: string[];
    authors: string[];
    homepage: string | null;
    icon: string | null;
    changelog: Release[];
    distError: string | null;
}

interface InfoRow {
    label: string;
    value: string;
    href?: string;
}

export default Shopware.Component.wrapComponentConfig({
    template,

    mixins: [Mixin.getByName('notification')],

    data() {
        return {
            detail: null as Detail | null,
            isLoading: false,
        };
    },

    computed: {
        packageName(): string {
            return `${this.$route.params.vendor}/${this.$route.params.package}`;
        },

        title(): string {
            return this.detail
                ? localized(this.detail.label, this.detail.name)
                : this.packageName;
        },

        description(): string {
            return this.detail ? localized(this.detail.description, '') : '';
        },

        infoRows(): InfoRow[] {
            const d = this.detail;
            if (!d) {
                return [];
            }
            const t = (key: string) =>
                this.$tc(`aeon-composer-registry.detail.${key}`);
            const rows: (InfoRow | null)[] = [
                { label: t('package'), value: d.name },
                { label: t('status'), value: this.status },
                d.installedVersion
                    ? {
                          label: t('installedVersion'),
                          value: d.installedVersion,
                      }
                    : null,
                {
                    label: t('availableVersion'),
                    value:
                        d.latestVersion ??
                        this.$tc('aeon-composer-registry.detail.noCompatible'),
                },
                d.newestVersion !== d.latestVersion
                    ? { label: t('newestVersion'), value: d.newestVersion }
                    : null,
                d.releaseDate
                    ? {
                          label: t('releaseDate'),
                          value: this.formatDate(d.releaseDate),
                      }
                    : null,
                d.installedAt
                    ? {
                          label: t('installedAt'),
                          value: this.formatDate(d.installedAt, true),
                      }
                    : null,
                d.upgradedAt
                    ? {
                          label: t('upgradedAt'),
                          value: this.formatDate(d.upgradedAt, true),
                      }
                    : null,
                d.authors.length
                    ? { label: t('authors'), value: d.authors.join(', ') }
                    : null,
                d.license.length
                    ? { label: t('license'), value: d.license.join(', ') }
                    : null,
                d.homepage
                    ? {
                          label: t('homepage'),
                          value: d.homepage,
                          href: d.homepage,
                      }
                    : null,
                { label: t('registry'), value: d.registry },
            ];
            return rows.filter((row): row is InfoRow => row !== null);
        },

        status(): string {
            const d = this.detail as Detail;
            const key = d.isLocal
                ? 'statusLocal'
                : d.isActive
                  ? 'statusActive'
                  : d.isInstalled
                    ? 'statusInactive'
                    : 'statusNotInstalled';
            return this.$tc(`aeon-composer-registry.packages.${key}`);
        },
    },

    watch: {
        packageName: {
            immediate: true,
            handler() {
                this.load();
            },
        },
    },

    methods: {
        async load() {
            this.isLoading = true;
            try {
                const { data } = await http().get(`${BASE}/packages/detail`, {
                    headers: headers(),
                    params: {
                        name: this.packageName,
                        locale: currentLocale(),
                    },
                });
                this.detail = data;
            } catch (error) {
                this.createNotificationError({ message: errorDetail(error) });
            } finally {
                this.isLoading = false;
            }
        },

        /** Changelog dates are free text ("2026-12-06", "Unreleased"): format only what parses. */
        formatDate(value: string, withTime = false): string {
            const date = new Date(value);
            if (Number.isNaN(date.getTime())) {
                return value;
            }
            return date.toLocaleString(currentLocale(), {
                dateStyle: 'medium',
                ...(withTime ? { timeStyle: 'short' } : {}),
            });
        },
    },
});
