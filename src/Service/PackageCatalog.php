<?php declare(strict_types=1);

namespace AeonComposerRegistry\Service;

use Composer\Config;
use Composer\Factory;
use Composer\InstalledVersions;
use Composer\IO\NullIO;
use Composer\Json\JsonFile;
use Composer\Package\PackageInterface;
use Composer\Repository\ComposerRepository;
use Composer\Semver\Comparator;
use Composer\Semver\Constraint\Constraint;
use Composer\Util\HttpDownloader;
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
     * This plugin itself: only ever offered an Update, and only when Composer manages it (vendor/).
     * Safe because the require request loads no own classes after Composer swapped the files, and
     * core's update route then runs the lifecycle in a fresh request with the new code.
     */
    public const SELF = 'arthurerlich/aeon-composer-registry';

    /**
     * @var array{0: NullIO, 1: Config, 2: HttpDownloader}|null
     */
    private ?array $composer = null;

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
        $installed = [];
        $byTechnicalName = [];
        $plugins = $this->pluginRepository->search(new Criteria(), $context)->getEntities();
        foreach ($plugins as $plugin) {
            $byTechnicalName[$plugin->getName()] = $plugin;
            if ($plugin->getComposerName() !== null) {
                $installed[$plugin->getComposerName()] = $plugin;
            }
        }

        $coreVersion = (string) InstalledVersions::getVersion('shopware/core');
        $packages = [];
        $errors = [];
        foreach ($this->registries->list() as $registry) {
            try {
                $repo = $this->repository($registry['url']);
                foreach ($repo->getPackageNames() as $name) {
                    if (isset($packages[$name])) {
                        continue; // first registry wins, same as composer's own repository priority
                    }
                    $row = $this->describe($name, $repo->findPackages($name), $coreVersion);
                    if ($row === null) {
                        continue;
                    }
                    $plugin = $installed[$name] ?? $byTechnicalName[$row['technicalName'] ?? ''] ?? null;
                    // Lives in custom/plugins: a plain require would leave Shopware on the local folder
                    // and Composer's autoloader on vendor. Offered as "convert" (PluginConverter) instead.
                    $isLocal = $plugin !== null && str_starts_with((string) $plugin->getPath(), 'custom/plugins/');
                    $packages[$name] = [
                        'registry' => $registry['url'],
                        'technicalName' => $plugin?->getName(),
                        'installedVersion' => $plugin?->getVersion(),
                        'isInstalled' => $plugin?->getInstalledAt() !== null,
                        'isActive' => $plugin?->getActive() ?? false,
                        'isLocal' => $isLocal,
                        'isSelf' => $name === self::SELF,
                        'updateAvailable' => !$isLocal && $plugin !== null && $plugin->getComposerName() === $name
                            && $row['latestVersion'] !== null
                            && Comparator::greaterThan($row['latestVersion'], $plugin->getVersion()),
                    ] + $row;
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
        $picked = self::pick($versions, $coreVersion);
        if ($picked === null) {
            return null;
        }
        [$latest, $newest] = $picked;

        $shown = $latest ?? $newest;
        $extra = $shown->getExtra();
        $class = $extra['shopware-plugin-class'] ?? null;

        return [
            'name' => $name,
            'technicalName' => \is_string($class) ? substr((string) strrchr('\\' . $class, '\\'), 1) : null,
            'label' => $extra['label'] ?? [],
            'description' => $extra['description'] ?? [],
            'latestVersion' => $latest?->getPrettyVersion(),
            'newestVersion' => $newest->getPrettyVersion(),
        ];
    }

    /**
     * @param array<PackageInterface> $versions
     *
     * @return array{0: PackageInterface|null, 1: PackageInterface}|null [newest compatible stable, newest stable]
     */
    public static function pick(array $versions, string $coreVersion): ?array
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
        foreach ($versions as $version) {
            $requires = $version->getRequires()['shopware/core'] ?? null;
            if ($requires === null || $requires->getConstraint()->matches($core)) {
                return [$version, $versions[0]];
            }
        }

        return [null, $versions[0]];
    }

    public function repository(string $url): ComposerRepository
    {
        [$io, $config, $http] = $this->composer();

        return new ComposerRepository(['url' => $url], $io, $config, $http);
    }

    /**
     * Downloads with the registry credentials from auth.json (same as `composer` would).
     */
    public function download(string $url): string
    {
        return (string) $this->composer()[2]->get($url)->getBody();
    }

    /**
     * @return array{0: NullIO, 1: Config, 2: HttpDownloader}
     */
    private function composer(): array
    {
        if ($this->composer !== null) {
            return $this->composer;
        }
        self::ensureComposerHome($this->projectDir);
        $io = new NullIO();
        $config = Factory::createConfig($io, $this->projectDir);
        $authFile = new JsonFile($this->projectDir . '/auth.json');
        if ($authFile->exists()) {
            $config->merge(['config' => $authFile->read()], $authFile->getPath());
        }
        $io->loadConfiguration($config);

        return $this->composer = [$io, $config, Factory::createHttpDownloader($io, $config)];
    }
}
