<?php declare(strict_types=1);

namespace AeonComposerRegistry\Tests\Service;

use AeonComposerRegistry\Service\PackageCatalog;
use AeonComposerRegistry\Service\RegistryConfig;
use Composer\Package\CompletePackage;
use Composer\Package\Link;
use Composer\Semver\VersionParser;
use PHPUnit\Framework\TestCase;

class RegistryTest extends TestCase
{
    public function testPicksNewestStableVersionCompatibleWithTheShop(): void
    {
        $row = PackageCatalog::describe('acme/foo', [
            self::package('1.0.0', '~6.6.0'),
            self::package('2.0.0', '~6.7.0'),
            self::package('3.0.0', '~6.8.0'),           // too new for the shop
            self::package('2.1.0-beta1', '~6.7.0'),     // not stable
            self::package('9.0.0', '~6.7.0', 'library'), // not a plugin
        ], '6.7.16.2');

        static::assertSame('2.0.0', $row['latestVersion']);
        static::assertSame('3.0.0', $row['newestVersion']);
        static::assertNull(PackageCatalog::describe('acme/lib', [self::package('1.0.0', '~6.7.0', 'library')], '6.7.16.2'));
    }

    public function testAddAndRemoveRegistryKeepsComposerJsonIntactAndStoresAuth(): void
    {
        $dir = sys_get_temp_dir() . '/aeon-registry-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/composer.json', json_encode([
            'require' => ['php' => '^8.2'],
            'extra' => ['empty' => new \stdClass()],
            'repositories' => [['type' => 'path', 'url' => 'custom/plugins/*']],
        ]));

        $config = new RegistryConfig($dir);
        $config->add('https://git.example.com/api/packages/me/composer/', 'me', 'secret');
        $config->add('https://git.example.com/api/packages/me/composer', null, null); // duplicate

        static::assertSame([['url' => 'https://git.example.com/api/packages/me/composer', 'hasAuth' => true]], $config->list());
        $auth = json_decode((string) file_get_contents($dir . '/auth.json'), true);
        static::assertSame(['username' => 'me', 'password' => 'secret'], $auth['http-basic']['git.example.com']);
        // Only `repositories` is rewritten; the rest keeps its exact bytes (and `{}` stays an object).
        static::assertStringStartsWith('{"require":{"php":"^8.2"},"extra":{"empty":{}},', (string) file_get_contents($dir . '/composer.json'));

        $config->remove('https://git.example.com/api/packages/me/composer');
        static::assertSame([], $config->list());
        $composer = json_decode((string) file_get_contents($dir . '/composer.json'), true);
        static::assertSame([['type' => 'path', 'url' => 'custom/plugins/*']], $composer['repositories']);
        static::assertArrayNotHasKey('git.example.com', json_decode((string) file_get_contents($dir . '/auth.json'), true)['http-basic'] ?? []);

        $this->expectException(\InvalidArgumentException::class);
        $config->add('http://insecure.example.com', null, null);
    }

    private static function package(string $version, string $core, string $type = PackageCatalog::PLUGIN_TYPE): CompletePackage
    {
        $parser = new VersionParser();
        $package = new CompletePackage('acme/foo', $parser->normalize($version), $version);
        $package->setType($type);
        $package->setRequires(['shopware/core' => new Link('acme/foo', 'shopware/core', $parser->parseConstraints($core), Link::TYPE_REQUIRE, $core)]);

        return $package;
    }
}
