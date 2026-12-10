<?php declare(strict_types=1);

namespace AeonComposerRegistry\Service;

use Composer\Config\JsonConfigSource;
use Composer\Json\JsonFile;

/**
 * The project's own composer.json `repositories` list is the single source of truth:
 * no plugin table to drift out of sync with what `composer` on the CLI sees.
 * Credentials go to the project auth.json (gitignored), never back to the client.
 */
class RegistryConfig
{
    /**
     * host + path prefixes that are not plugin registries: packagist (too big to list) and
     * Shopware's conflicts repository (one metapackage, no plugins). Hidden, so they can't be removed here either.
     */
    private const IGNORED = ['repo.packagist.org', 'packagist.org', 'shopware.github.io/conflicts'];

    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * Every `type: composer` repository except the IGNORED ones.
     *
     * @return list<array{url: string, hasAuth: bool}>
     */
    public function list(): array
    {
        $auth = $this->readAuth();
        $registries = [];
        foreach ($this->readComposer()->repositories ?? [] as $repo) {
            if (!\is_object($repo) || ($repo->type ?? null) !== 'composer' || !\is_string($repo->url ?? null)) {
                continue;
            }
            if (self::isIgnored($repo->url)) {
                continue;
            }
            $host = self::host($repo->url);
            $registries[] = [
                'url' => $repo->url,
                'hasAuth' => isset($auth['http-basic'][$host]) || isset($auth['bearer'][$host]),
            ];
        }

        return $registries;
    }

    public function add(string $url, ?string $username, ?string $token): void
    {
        $url = rtrim(trim($url), '/');
        if (filter_var($url, \FILTER_VALIDATE_URL) === false || parse_url($url, \PHP_URL_SCHEME) !== 'https') {
            throw new \InvalidArgumentException('Registry URL must be a valid https:// URL.');
        }
        if (self::isIgnored($url)) {
            throw new \InvalidArgumentException('This repository (Packagist / Shopware conflicts) is built in and cannot be managed here.');
        }

        $repos = $this->readRepositories();
        if (!\in_array($url, array_map(static fn ($r) => \is_object($r) ? rtrim((string) ($r->url ?? ''), '/') : null, $repos), true)) {
            $repos[] = (object) ['type' => 'composer', 'url' => $url];
            $this->writeRepositories($repos);
        }

        if ($token !== null && $token !== '') {
            $host = self::host($url);
            $username !== null && $username !== ''
                ? $this->authSource()->addConfigSetting('http-basic.' . $host, ['username' => $username, 'password' => $token])
                : $this->authSource()->addConfigSetting('bearer.' . $host, $token);
        }
    }

    public function remove(string $url): void
    {
        $this->writeRepositories(array_values(array_filter(
            $this->readRepositories(),
            static fn ($r) => !(\is_object($r) && ($r->type ?? null) === 'composer' && rtrim((string) ($r->url ?? ''), '/') === rtrim($url, '/')),
        )));

        // Drop credentials only when no other registry still lives on that host.
        $host = self::host($url);
        foreach ($this->list() as $registry) {
            if (self::host($registry['url']) === $host) {
                return;
            }
        }
        if (is_file($this->projectDir . '/auth.json')) {
            $this->authSource()->removeConfigSetting('http-basic.' . $host);
            $this->authSource()->removeConfigSetting('bearer.' . $host);
        }
    }

    public static function isIgnored(string $url): bool
    {
        $target = self::host($url) . rtrim((string) parse_url($url, \PHP_URL_PATH), '/');
        foreach (self::IGNORED as $ignored) {
            if ($target === $ignored || str_starts_with($target, $ignored . '/')) {
                return true;
            }
        }

        return false;
    }

    public static function host(string $url): string
    {
        return strtolower((string) parse_url($url, \PHP_URL_HOST));
    }

    private function readComposer(): \stdClass
    {
        // Decoded as objects so empty `{}` survive the round trip (arrays would turn them into `[]`).
        return json_decode((string) file_get_contents($this->projectDir . '/composer.json'), false, 512, \JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<mixed>
     */
    private function readRepositories(): array
    {
        $repos = $this->readComposer()->repositories ?? [];
        if (\is_array($repos)) {
            return $repos;
        }

        // Keyed form (`{"name": {...}, "packagist.org": false}`, what `composer config repositories.x` writes):
        // normalize to the list form; the next write stores it as a list. `false` entries keep their key.
        $list = [];
        foreach ((array) $repos as $name => $repo) {
            $list[] = $repo === false ? (object) [$name => false] : $repo;
        }

        return $list;
    }

    /**
     * Replaces only the `repositories` key through Composer's own manipulator (same path as
     * `composer config`), so the rest of composer.json keeps its formatting.
     *
     * @param list<mixed> $repositories
     */
    private function writeRepositories(array $repositories): void
    {
        $source = new JsonConfigSource(new JsonFile($this->projectDir . '/composer.json'));
        $repositories === [] ? $source->removeProperty('repositories') : $source->addProperty('repositories', $repositories);
    }

    /**
     * @return array<string, mixed>
     */
    private function readAuth(): array
    {
        $file = new JsonFile($this->projectDir . '/auth.json');

        return $file->exists() ? $file->read() : [];
    }

    private function authSource(): JsonConfigSource
    {
        return new JsonConfigSource(new JsonFile($this->projectDir . '/auth.json'), true);
    }
}
