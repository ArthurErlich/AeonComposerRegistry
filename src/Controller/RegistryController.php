<?php declare(strict_types=1);

namespace AeonComposerRegistry\Controller;

use AeonComposerRegistry\Service\ComposerAudit;
use AeonComposerRegistry\Service\PackageCatalog;
use AeonComposerRegistry\Service\PackageDetails;
use AeonComposerRegistry\Service\PluginConverter;
use AeonComposerRegistry\Service\RegistryConfig;
use Composer\InstalledVersions;
use Composer\IO\NullIO;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin\Composer\CommandExecutor;
use Shopware\Core\Framework\Plugin\PluginCollection;
use Shopware\Core\Framework\Plugin\PluginService;
use Shopware\Core\Framework\Routing\ApiRouteScope;
use Shopware\Core\Framework\ShopwareHttpException;
use Shopware\Core\PlatformRequest;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Only the composer step lives here. install / update / activate run afterwards through core's
 * /api/_action/extension/* routes in a *new* request: the running request still has the old
 * autoloader, so lifecycle code of the freshly required version must not run in it.
 *
 * Mutating routes also require core's `system.plugin_maintain`: adding a registry and requiring
 * from it is installing code, the same trust level as uploading a plugin zip.
 */
#[Route(defaults: [PlatformRequest::ATTRIBUTE_ROUTE_SCOPE => [ApiRouteScope::ID]])]
class RegistryController
{
    private const PACKAGE_PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/';
    private const VERSION_PATTERN = '/^v?\d+(\.\d+){0,3}(-[0-9A-Za-z.]+)?$/';

    /**
     * @param EntityRepository<PluginCollection> $pluginRepository
     */
    public function __construct(
        private readonly string $projectDir,
        private readonly RegistryConfig $registries,
        private readonly PackageCatalog $catalog,
        private readonly PluginConverter $converter,
        private readonly PackageDetails $details,
        private readonly CommandExecutor $composer,
        private readonly PluginService $pluginService,
        private readonly EntityRepository $pluginRepository,
        private readonly ComposerAudit $audit,
    ) {
    }

    #[Route(
        path: '/api/_action/aeon-composer-registry/registries',
        name: 'api.action.aeon_composer_registry.registries.list',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['aeon_composer_registry.viewer']],
        methods: ['GET'],
    )]
    public function listRegistries(): JsonResponse
    {
        return new JsonResponse(['registries' => $this->registries->list()]);
    }

    #[Route(
        path: '/api/_action/aeon-composer-registry/registries',
        name: 'api.action.aeon_composer_registry.registries.add',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['aeon_composer_registry.editor', 'system.plugin_maintain']],
        methods: ['POST'],
    )]
    public function addRegistry(Request $request): JsonResponse
    {
        try {
            $this->registries->add(
                (string) $request->request->get('url', ''),
                $request->request->get('username') !== null ? (string) $request->request->get('username') : null,
                $request->request->get('token') !== null ? (string) $request->request->get('token') : null,
            );
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['errors' => [['detail' => $e->getMessage()]]], Response::HTTP_BAD_REQUEST);
        }

        return new JsonResponse(['registries' => $this->registries->list()]);
    }

    #[Route(
        path: '/api/_action/aeon-composer-registry/registries/remove',
        name: 'api.action.aeon_composer_registry.registries.remove',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['aeon_composer_registry.editor', 'system.plugin_maintain']],
        methods: ['POST'],
    )]
    public function removeRegistry(Request $request): JsonResponse
    {
        $this->registries->remove((string) $request->request->get('url', ''));

        return new JsonResponse(['registries' => $this->registries->list()]);
    }

    #[Route(
        path: '/api/_action/aeon-composer-registry/packages',
        name: 'api.action.aeon_composer_registry.packages.list',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['aeon_composer_registry.viewer']],
        methods: ['GET'],
    )]
    public function listPackages(Context $context): JsonResponse
    {
        return new JsonResponse($this->catalog->list($context));
    }

    #[Route(
        path: '/api/_action/aeon-composer-registry/packages/detail',
        name: 'api.action.aeon_composer_registry.packages.detail',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['aeon_composer_registry.viewer']],
        methods: ['GET'],
    )]
    public function packageDetail(Request $request, Context $context): JsonResponse
    {
        $name = (string) $request->query->get('name', '');
        $locale = (string) $request->query->get('locale', '');
        if (!preg_match(self::PACKAGE_PATTERN, $name)) {
            return new JsonResponse(['errors' => [['detail' => 'Invalid package name.']]], Response::HTTP_BAD_REQUEST);
        }

        $detail = $this->details->get($name, preg_match('/^[a-z]{2}-[A-Z]{2}$/', $locale) ? $locale : '', $context);
        if ($detail === null) {
            return new JsonResponse(['errors' => [['detail' => 'Package not found in the configured registries.']]], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse($detail);
    }

    /**
     * `composer require <package>:^<version>` — installs a new package or moves an installed one
     * to the new version, then refreshes Shopware's plugin list so the upgrade version is known.
     */
    #[Route(
        path: '/api/_action/aeon-composer-registry/require',
        name: 'api.action.aeon_composer_registry.require',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['aeon_composer_registry.editor', 'system.plugin_maintain']],
        methods: ['POST'],
    )]
    public function require(Request $request, Context $context): JsonResponse
    {
        $invalid = $this->validate($request);
        if ($invalid !== null) {
            return $invalid;
        }
        $package = (string) $request->request->get('package');
        if ($package === PackageCatalog::SELF && !$this->selfIsComposerManaged($context)) {
            return new JsonResponse(['errors' => [['detail' => 'This plugin is not installed via Composer and cannot update itself.']]], Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->composerRequire($package, (string) $request->request->get('version'));
        } catch (ShopwareHttpException $e) {
            return $this->composerFailure($e);
        }

        return $this->result($package, $context);
    }

    /**
     * Turns a custom/plugins plugin into a registry-managed one: local folder moved to a backup,
     * `composer require` from the registry, plugin refresh. Same technical name, so the plugin
     * keeps its install state and data; the client runs core's update if the version changed.
     */
    #[Route(
        path: '/api/_action/aeon-composer-registry/convert',
        name: 'api.action.aeon_composer_registry.convert',
        defaults: [PlatformRequest::ATTRIBUTE_ACL => ['aeon_composer_registry.editor', 'system.plugin_maintain']],
        methods: ['POST'],
    )]
    public function convert(Request $request, Context $context): JsonResponse
    {
        $invalid = $this->validate($request);
        if ($invalid !== null) {
            return $invalid;
        }
        $package = (string) $request->request->get('package');
        $version = (string) $request->request->get('version');
        if ($package === PackageCatalog::SELF) {
            return new JsonResponse(['errors' => [['detail' => 'This plugin cannot convert itself.']]], Response::HTTP_BAD_REQUEST);
        }

        $plugin = $this->pluginRepository->search(
            (new Criteria())->addFilter(new EqualsFilter('name', (string) $request->request->get('technicalName', ''))),
            $context,
        )->getEntities()->first();
        try {
            $backup = $this->converter->convert(
                (string) $plugin?->getPath(),
                fn () => $this->composerRequire($package, $version),
            );
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['errors' => [['detail' => $e->getMessage()]]], Response::HTTP_BAD_REQUEST);
        } catch (ShopwareHttpException $e) {
            return $this->composerFailure($e);
        }

        return $this->result($package, $context, ['backup' => $backup]);
    }

    /**
     * A custom/plugins checkout of this plugin must not be shadowed by a vendor copy (see PluginConverter).
     */
    private function selfIsComposerManaged(Context $context): bool
    {
        $self = $this->pluginRepository->search(
            (new Criteria())->addFilter(new EqualsFilter('composerName', PackageCatalog::SELF)),
            $context,
        )->getEntities()->first();

        return str_starts_with((string) $self?->getPath(), 'vendor/');
    }

    private function validate(Request $request): ?JsonResponse
    {
        if (!preg_match(self::PACKAGE_PATTERN, (string) $request->request->get('package', ''))
            || !preg_match(self::VERSION_PATTERN, (string) $request->request->get('version', ''))) {
            return new JsonResponse(['errors' => [['detail' => 'Invalid package name or version.']]], Response::HTTP_BAD_REQUEST);
        }

        return null;
    }

    private function composerRequire(string $package, string $version): void
    {
        PackageCatalog::ensureComposerHome($this->projectDir);
        // ponytail: synchronous like core's own CommandExecutor usage; move to the message queue if it times out behind a proxy
        set_time_limit(0);
        ignore_user_abort(true);

        $this->composer->require($package . ':^' . ltrim($version, 'v'), $package);
    }

    /**
     * Core's exception message is the whole Composer log. If the audit names insecure locked packages
     * (Composer blocks those while resolving), the admin gets that list; otherwise the log as before.
     */
    private function composerFailure(ShopwareHttpException $e): JsonResponse
    {
        $output = $e->getParameters()['output'] ?? null;
        if (!\is_string($output)) {
            throw $e;
        }

        $detail = ComposerAudit::describe(
            $this->audit->advisories(),
            static fn (string $package): ?string => InstalledVersions::isInstalled($package) ? InstalledVersions::getPrettyVersion($package) : null,
        );

        return new JsonResponse(
            ['errors' => [['detail' => $detail ?? $e->getMessage(), 'meta' => ['output' => $output]]]],
            Response::HTTP_BAD_REQUEST,
        );
    }

    /**
     * Refreshes Shopware's plugin list so the new version shows up as `upgradeVersion`.
     *
     * @param array<string, mixed> $extra
     */
    private function result(string $package, Context $context, array $extra = []): JsonResponse
    {
        $this->pluginService->refreshPlugins($context, new NullIO());

        $plugin = $this->pluginRepository->search(
            (new Criteria())->addFilter(new EqualsFilter('composerName', $package)),
            $context,
        )->getEntities()->first();

        return new JsonResponse([
            'technicalName' => $plugin?->getName(),
            'isInstalled' => $plugin?->getInstalledAt() !== null,
            'isActive' => $plugin?->getActive() ?? false,
            'upgradeVersion' => $plugin?->getUpgradeVersion(),
        ] + $extra);
    }
}
