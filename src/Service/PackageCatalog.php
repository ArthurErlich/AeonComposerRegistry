<?php declare(strict_types=1);

namespace AeonComposerRegistry\Service;

use Composer\Factory;
use Composer\InstalledVersions;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\PackageInterface;
use Composer\Repository\ComposerRepository;
use Composer\Semver\Comparator;
use Composer\Semver\Constraint\Constraint;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\Plugin\PluginCollection;

/**
 * Lists the Shopware plugins offered by the configured registries, using Composer's own
 * repository classes (auth.json, caching, list.json / available-packages all handled there).
 */
class PackageCatalog
{
    public const PLUGIN_TYPE = 'shopware-platform-plugin';

    /**
     * @param EntityRepository<PluginCollection> $pluginRepository
     */
    public function __construct(
        private readonly string $projectDir,
        private readonly RegistryConfig $registries,
        private readonly EntityRepository $pluginRepository,
    ) {
    }

    /**
     * Composer refuses to start without a home dir and php-fpm usually has no HOME.
     * Same fallback the Shopware installer writes into .env.
     */
    public static function ensureComposerHome(string $projectDir): void
    {
        if (($_SERVER['COMPOSER_HOME'] ?? getenv('COMPOSER_HOME')) ?: null) {
            return;
        }
        $home = $projectDir . '/var/cache/composer';
        // No putenv(): Composer runs in-process and Platform::getEnv() reads $_SERVER first.
        $_SERVER['COMPOSER_HOME'] = $_ENV['COMPOSER_HOME'] = $home;
    }

    /**
     * @return array{packages: list<array<string, mixed>>, errors: array<string, string>}
     */
    public function list(Context $context): array
    {
        self::ensureComposerHome($this->projectDir);
        $io = new NullIO();
        $config = Factory::createConfig($io, $this->projectDir);
        $authFile = new JsonFile($this->projectDir . '/auth.json');
        if ($authFile->exists()) {
            $config->merge(['config' => $authFile->read()], $authFile->getPath());
        }
        $io->loadConfiguration($config);
        $http = Factory::createHttpDownloader($io, $config);

        $installed = [];
        $plugins = $this->pluginRepository->search(new Criteria(), $context)->getEntities();
        foreach ($plugins as $plugin) {
            if ($plugin->getComposerName() !== null) {
                $installed[$plugin->getComposerName()] = $plugin;
            }
        }

        $coreVersion = (string) InstalledVersions::getVersion('shopware/core');
        $packages = [];
        $errors = [];
        foreach ($this->registries->list() as $registry) {
            try {
                $repo = new ComposerRepository(['url' => $registry['url']], $io, $config, $http);
                foreach ($repo->getPackageNames() as $name) {
                    if (isset($packages[$name])) {
                        continue; // first registry wins, same as composer's own repository priority
                    }
                    $row = $this->describe($name, $repo->findPackages($name), $coreVersion);
                    if ($row === null) {
                        continue;
                    }
                    $plugin = $installed[$name] ?? null;
                    $packages[$name] = $row + [
                        'registry' => $registry['url'],
                        'technicalName' => $plugin?->getName(),
                        'installedVersion' => $plugin?->getVersion(),
                        'isInstalled' => $plugin?->getInstalledAt() !== null,
                        'isActive' => $plugin?->getActive() ?? false,
                        'updateAvailable' => $plugin !== null && $row['latestVersion'] !== null
                            && Comparator::greaterThan($row['latestVersion'], $plugin->getVersion()),
                    ];
                }
            } catch (\Throwable $e) {
                $errors[$registry['url']] = $e->getMessage();
            }
        }

        return ['packages' => array_values($packages), 'errors' => $errors];
    }

    /**
     * Picks the newest stable version whose shopware/core constraint accepts the running shop.
     * `newestVersion` is reported too, so the UI can say "newer version needs another Shopware".
     *
     * @param array<PackageInterface> $versions
     *
     * @return array<string, mixed>|null null when the package is not a Shopware plugin
     */
    public static function describe(string $name, array $versions, string $coreVersion): ?array
    {
        $versions = array_filter(
            $versions,
            static fn (PackageInterface $p) => $p->getType() === self::PLUGIN_TYPE && $p->getStability() === 'stable',
        );
        if ($versions === []) {
            return null;
        }
        usort($versions, static fn (PackageInterface $a, PackageInterface $b) => version_compare($b->getVersion(), $a->getVersion()));

        $core = new Constraint('==', $coreVersion);
        $latest = null;
        foreach ($versions as $version) {
            $requires = $version->getRequires()['shopware/core'] ?? null;
            if ($requires === null || $requires->getConstraint()->matches($core)) {
                $latest = $version;
                break;
            }
        }

        $shown = $latest ?? $versions[0];
        $extra = $shown->getExtra();

        return [
            'name' => $name,
            'label' => $extra['label'] ?? [],
            'description' => $extra['description'] ?? [],
            'latestVersion' => $latest?->getPrettyVersion(),
            'newestVersion' => $versions[0]->getPrettyVersion(),
        ];
    }
}
