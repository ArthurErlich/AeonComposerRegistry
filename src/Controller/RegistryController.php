<?php declare(strict_types=1);

namespace AeonComposerRegistry\Controller;

use AeonComposerRegistry\Service\PackageCatalog;
use AeonComposerRegistry\Service\RegistryConfig;
use Composer\IO\NullIO;
use Shopware\Core\Framework\Context;
use Shopware\Core\Framework\DataAbstractionLayer\EntityRepository;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Criteria;
use Shopware\Core\Framework\DataAbstractionLayer\Search\Filter\EqualsFilter;
use Shopware\Core\Framework\Plugin\Composer\CommandExecutor;
use Shopware\Core\Framework\Plugin\PluginCollection;
use Shopware\Core\Framework\Plugin\PluginService;
use Shopware\Core\Framework\Routing\ApiRouteScope;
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
        private readonly CommandExecutor $composer,
        private readonly PluginService $pluginService,
        private readonly EntityRepository $pluginRepository,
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
        $package = (string) $request->request->get('package', '');
        $version = (string) $request->request->get('version', '');
        if (!preg_match(self::PACKAGE_PATTERN, $package) || !preg_match(self::VERSION_PATTERN, $version)) {
            return new JsonResponse(['errors' => [['detail' => 'Invalid package name or version.']]], Response::HTTP_BAD_REQUEST);
        }

        PackageCatalog::ensureComposerHome($this->projectDir);
        // ponytail: synchronous like core's own CommandExecutor usage; move to the message queue if it times out behind a proxy
        set_time_limit(0);
        ignore_user_abort(true);

        $this->composer->require($package . ':^' . ltrim($version, 'v'), $package);
        $this->pluginService->refreshPlugins($context, new NullIO());

        $plugin = $this->pluginRepository->search(
            (new Criteria())->addFilter(new EqualsFilter('composerName', $package)),
            $context,
        )->getEntities()->first();

        return new JsonResponse([
            'technicalName' => $plugin?->getName(),
            'isInstalled' => $plugin?->getInstalledAt() !== null,
            'isActive' => $plugin?->getActive() ?? false,
        ]);
    }
}
