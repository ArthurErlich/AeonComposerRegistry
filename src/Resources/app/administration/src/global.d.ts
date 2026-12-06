// Shopware injects its Administration API as untyped globals at runtime; there's
// no official @shopware-ag type package for plugin authors to install against
// so these are declared loosely
// as `any` — good enough for editor support, and the build (swc, type-stripping
// only, no tsc typecheck) doesn't need them at all.
declare const Shopware: any;

interface Window {
    Shopware: typeof Shopware;
}

declare module '*.html.twig' {
    const template: string;
    export default template;
}

declare module '*.json' {
    const value: Record<string, unknown>;
    export default value;
}
