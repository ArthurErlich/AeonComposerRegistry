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

        if ($this->find($url) === null) {
            // Composer's own default name for an unnamed repository (RepositoryFactory::generateRepositoryName).
            $this->composerSource()->addRepository((string) preg_replace('{^https?://}i', '', $url), ['type' => 'composer', 'url' => $url]);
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
        $entry = $this->find($url);
        if ($entry !== null && $entry[0] !== null && !is_numeric($entry[0])) {
            $this->composerSource()->removeRepository($entry[0]);
        } elseif ($entry !== null) {
            // Unnamed list entry (written by 0.2.0 or by hand) or a numeric key, which Composer's
            // removeRepository() silently skips (int/string compare): drop it directly, form unchanged.
            $repos = $this->readComposer()->repositories;
            if (\is_object($repos)) {
                unset($repos->{$entry[1]});
            } else {
                unset($repos[$entry[1]]);
                $repos = array_values($repos);
            }
            $source = $this->composerSource();
            (array) $repos === [] ? $source->removeProperty('repositories') : $source->addProperty('repositories', $repos);
        }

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
     * The `composer` repository with this URL as [name, index], in either composer.json form: keyed
     * (`{"name": {...}}`) or list, whose entries carry the name in a `name` field since Composer 2.9.
     *
     * @return array{0: ?string, 1: int|string}|null
     */
    private function find(string $url): ?array
    {
        $repos = $this->readComposer()->repositories ?? [];
        foreach ($repos as $index => $repo) {
            if (\is_object($repo) && ($repo->type ?? null) === 'composer' && rtrim((string) ($repo->url ?? ''), '/') === rtrim($url, '/')) {
                // Keyed form: every key is a name, numeric ones ("0") included.
                $name = \is_object($repos) ? (string) $index : ($repo->name ?? null);

                return [\is_string($name) ? $name : null, $index];
            }
        }

        return null;
    }

    /**
     * Same manipulator as `composer config repositories.<name>`: named entries stay findable by name
     * and the rest of composer.json keeps its formatting. Composer turns a keyed form into a list
     * with `name` fields on the first write.
     */
    private function composerSource(): JsonConfigSource
    {
        return new JsonConfigSource(new JsonFile($this->projectDir . '/composer.json'));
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
