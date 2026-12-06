export const BASE = '/_action/aeon-composer-registry';

export interface Package {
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

export function http() {
    return Shopware.Application.getContainer('init').httpClient;
}

export function headers() {
    return {
        Authorization: `Bearer ${Shopware.Service('loginService').getToken()}`,
    };
}

export function errorDetail(error: any): string {
    return (
        error?.response?.data?.errors?.[0]?.detail ??
        error?.message ??
        String(error)
    );
}

export function currentLocale(): string {
    return Shopware.Store.get('session').currentLocale ?? 'en-GB';
}

/** Label/description maps from composer.json `extra`, keyed by locale. */
export function localized(
    map: Record<string, string> | undefined,
    fallback: string
): string {
    return map?.[currentLocale()] ?? map?.['en-GB'] ?? fallback;
}
