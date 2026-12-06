<?php declare(strict_types=1);

namespace AeonComposerRegistry\Service;

use Composer\InstalledVersions;
use Composer\Package\CompletePackageInterface;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin\PluginCollection;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Everything the detail page shows for one package. Logo and changelog come from the dist ZIP of
 * the version the list offers, so they exist for plugins that are not installed yet and include
 * changes newer than the installed version.
 */
class PackageDetails
{
    // CHANGELOG.md, CHANGELOG.de-DE.md, and Shopware store style CHANGELOG_de-DE.md
    private const CHANGELOG_PATTERN = '/^CHANGELOG(?:[._]([a-z]{2})[-_]([a-z]{2}))?\.md$/i';

    /**
     * @param EntityRepository<PluginCollection> $pluginRepository
     */
    public function __construct(
        private readonly PackageCatalog $catalog,
        private readonly EntityRepository $pluginRepository,
        private readonly CacheInterface $cache,
    ) {
    }

    /**
     * @return array<string, mixed>|null null when no registry offers the package as a Shopware plugin
     */
    public function get(string $name, string $locale, Context $context): ?array
    {
        $row = null;
        foreach ($this->catalog->list($context)['packages'] as $package) {
            if ($package['name'] === $name) {
                $row = $package;
                break;
            }
        }
        if ($row === null) {
            return null;
        }

        $picked = PackageCatalog::pick(
            $this->catalog->repository($row['registry'])->findPackages($name),
            (string) InstalledVersions::getVersion('shopware/core'),
        );
        $package = $picked[0] ?? $picked[1] ?? null;
        if ($package === null) {
            return null;
        }

        $dist = ['icon' => null, 'changelogs' => []];
        $distError = null;
        try {
            // Dist ZIPs of a released version never change; the cache only spares the download.
            $dist = $this->cache->get(
                'aeon_composer_registry_dist_' . hash('xxh128', $name . '@' . $package->getVersion()),
                function (ItemInterface $item) use ($package): array {
                    $item->expiresAfter(86400);

                    return $this->readDist((string) $package->getDistUrl());
                },
            );
        } catch (\Throwable $e) {
            $distError = $e->getMessage();
        }

        $plugin = $row['technicalName'] === null ? null : $this->pluginRepository->search(
            (new Criteria())->addFilter(new EqualsFilter('name', $row['technicalName'])),
            $context,
        )->getEntities()->first();

        $complete = $package instanceof CompletePackageInterface ? $package : null;
        $homepage = $complete?->getHomepage();

        return $row + [
            'shownVersion' => $package->getPrettyVersion(),
            'releaseDate' => $package->getReleaseDate()?->format(\DATE_ATOM),
            'installedAt' => $plugin?->getInstalledAt()?->format(\DATE_ATOM),
            'upgradedAt' => $plugin?->getUpgradedAt()?->format(\DATE_ATOM),
            'license' => $complete?->getLicense() ?? [],
            'authors' => array_values(array_filter(array_map(
                static fn (array $author) => $author['name'] ?? null,
                $complete?->getAuthors() ?? [],
            ))),
            // Rendered as a link: only http(s), never javascript: and friends.
            'homepage' => \is_string($homepage) && preg_match('#^https?://#i', $homepage) ? $homepage : null,
            'icon' => $dist['icon'] ?? $plugin?->getIcon(),
            'changelog' => self::parseChangelog(self::chooseChangelog($dist['changelogs'], $locale) ?? ''),
            'distError' => $distError,
        ];
    }

    /**
     * @param array<string, string> $changelogs markdown keyed by locale ('' = CHANGELOG.md)
     */
    public static function chooseChangelog(array $changelogs, string $locale): ?string
    {
        return $changelogs[$locale] ?? $changelogs[''] ?? $changelogs['en-GB'] ?? (reset($changelogs) ?: null);
    }

    /**
     * Keep-a-Changelog style markdown → releases with grouped entries. Structured on purpose:
     * the text comes from third-party packages, so the admin renders it escaped, never as HTML.
     *
     * @return list<array{version: string, date: string|null, groups: list<array{title: string|null, items: list<string>}>}>
     */
    public static function parseChangelog(string $markdown): array
    {
        $releases = [];
        $release = null;
        $group = null;
        foreach (preg_split('/\R/', $markdown) ?: [] as $line) {
            if (preg_match('/^##\s+(.+)$/', $line, $m) && !str_starts_with($line, '###')) {
                if ($release !== null) {
                    $releases[] = $release;
                }
                preg_match('/^\[?([^\]]+?)\]?(?:\s+-\s+(.+))?$/', trim($m[1]), $title);
                $release = ['version' => trim($title[1] ?? $m[1]), 'date' => isset($title[2]) ? trim($title[2]) : null, 'groups' => []];
                $group = null;
            } elseif ($release !== null && preg_match('/^###\s+(.+)$/', $line, $m)) {
                $release['groups'][] = ['title' => trim($m[1]), 'items' => []];
                $group = array_key_last($release['groups']);
            } elseif ($release !== null && preg_match('/^\s*[-*]\s+(.+)$/', $line, $m)) {
                if ($group === null) {
                    $release['groups'][] = ['title' => null, 'items' => []];
                    $group = array_key_last($release['groups']);
                }
                $release['groups'][$group]['items'][] = self::plain($m[1]);
            } elseif ($release !== null && $group !== null && preg_match('/^\s{2,}(\S.*)$/', $line, $m) && $release['groups'][$group]['items'] !== []) {
                $items = &$release['groups'][$group]['items'];
                $items[array_key_last($items)] .= ' ' . self::plain($m[1]);
                unset($items);
            }
        }
        if ($release !== null) {
            $releases[] = $release;
        }

        // Empty "## [Unreleased]" headings are noise on a release page.
        return array_values(array_filter($releases, static fn (array $r) => $r['groups'] !== []));
    }

    /**
     * Drops inline markdown that would show up as raw characters (`code`, **bold**, [text](url)).
     */
    private static function plain(string $text): string
    {
        return trim((string) preg_replace(['/\[([^\]]+)\]\([^)]*\)/', '/[`*]+/'], ['$1', ''], $text));
    }

    /**
     * @return array{icon: string|null, changelogs: array<string, string>}
     */
    private function readDist(string $url): array
    {
        $zipName = uniqid('aeon_dist_', true) . '.zip';
        file_put_contents(sys_get_temp_dir() . '/' . $zipName, $this->catalog->download($url));
        $zip = new \ZipArchive();
        $opened = false;
        try {
            if ($zip->open(sys_get_temp_dir() . '/' . $zipName, \ZipArchive::RDONLY) !== true) {
                throw new \RuntimeException('Could not open the package archive.');
            }
            $opened = true;

            // ZIPs may or may not wrap everything in a top folder: take the shallowest match.
            $icon = null;
            $changelogs = [];
            $depth = [];
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $entry = (string) $zip->getNameIndex($i);
                $level = substr_count($entry, '/');
                if (str_ends_with($entry, 'Resources/config/plugin.png') && ($icon === null || $level < $icon[1])) {
                    $icon = [$entry, $level];
                }
                if (preg_match(self::CHANGELOG_PATTERN, basename($entry), $m)) {
                    $locale = isset($m[1]) && $m[1] !== '' ? strtolower($m[1]) . '-' . strtoupper($m[2]) : '';
                    if (!isset($depth[$locale]) || $level < $depth[$locale]) {
                        $depth[$locale] = $level;
                        $changelogs[$locale] = (string) $zip->getFromName($entry);
                    }
                }
            }

            return [
                'icon' => $icon === null ? null : base64_encode((string) $zip->getFromName($icon[0])),
                'changelogs' => $changelogs,
            ];
        } finally {
            if ($opened) {
                $zip->close();
            }
            unlink(sys_get_temp_dir() . '/' . $zipName);
        }
    }
}
