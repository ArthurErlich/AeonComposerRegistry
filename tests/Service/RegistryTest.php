<?php declare(strict_types=1);

namespace AeonComposerRegistry\Tests\Service;

use AeonComposerRegistry\Service\ComposerAudit;
use AeonComposerRegistry\Service\PackageCatalog;
use AeonComposerRegistry\Service\PackageDetails;
use AeonComposerRegistry\Service\PluginConverter;
use AeonComposerRegistry\Service\RegistryConfig;
use Composer\Package\CompletePackage;
use Composer\Package\Link;
use Composer\Semver\VersionParser;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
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
        static::assertSame('AcmeFoo', $row['technicalName']); // from extra.shopware-plugin-class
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

    public function testKeepsRepositoryNamesLikeComposerConfig(): void
    {
        $dir = sys_get_temp_dir() . '/aeon-registry-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/composer.json', json_encode(['repositories' => [
            '420-seeds' => ['type' => 'composer', 'url' => 'https://git.example.com/api/packages/420-Seeds/composer'],
            'plugins' => ['type' => 'path', 'url' => 'custom/plugins/*'],
            'packagist.org' => false,
        ]]));
        $repositories = static fn (): array => json_decode((string) file_get_contents($dir . '/composer.json'), true)['repositories'];

        $config = new RegistryConfig($dir);
        $config->add('https://git.example.com/api/packages/me/composer', null, null);
        $config->add('https://git.example.com/api/packages/me/composer', null, null); // no duplicate

        static::assertSame([
            ['name' => '420-seeds', 'type' => 'composer', 'url' => 'https://git.example.com/api/packages/420-Seeds/composer'],
            ['name' => 'plugins', 'type' => 'path', 'url' => 'custom/plugins/*'],
            ['packagist.org' => false],
            ['name' => 'git.example.com/api/packages/me/composer', 'type' => 'composer', 'url' => 'https://git.example.com/api/packages/me/composer'],
        ], $repositories());

        $config->remove('https://git.example.com/api/packages/420-Seeds/composer');
        static::assertSame('plugins', $repositories()[0]['name']);
        static::assertCount(3, $repositories());

        // Unnamed list entry, as 0.2.0 wrote them.
        file_put_contents($dir . '/composer.json', json_encode(['repositories' => [
            ['type' => 'composer', 'url' => 'https://old.example.com/composer'],
            ['type' => 'path', 'url' => 'custom/plugins/*'],
        ]]));
        $config->remove('https://old.example.com/composer');
        static::assertSame([['type' => 'path', 'url' => 'custom/plugins/*']], $repositories());

        // Keyed form with a numeric key, like the "0"…"3" entries Shopware's template writes.
        file_put_contents($dir . '/composer.json', json_encode(['repositories' => [
            '0' => ['type' => 'composer', 'url' => 'https://old.example.com/composer'],
            'plugins' => ['type' => 'path', 'url' => 'custom/plugins/*'],
        ]], \JSON_FORCE_OBJECT));
        $config->remove('https://old.example.com/composer');
        static::assertSame(['plugins' => ['type' => 'path', 'url' => 'custom/plugins/*']], $repositories());

        $this->expectException(\InvalidArgumentException::class);
        $config->add('https://repo.packagist.org', null, null);
    }

    public function testIgnoresPackagistAndShopwareConflictsButNotLookalikes(): void
    {
        static::assertTrue(RegistryConfig::isIgnored('https://shopware.github.io/conflicts/'));
        static::assertTrue(RegistryConfig::isIgnored('https://shopware.github.io/conflicts'));
        static::assertTrue(RegistryConfig::isIgnored('https://repo.packagist.org'));
        static::assertFalse(RegistryConfig::isIgnored('https://shopware.github.io/conflicts-fork'));
        static::assertFalse(RegistryConfig::isIgnored('https://git.example.com/api/packages/me/composer'));
    }

    public function testConvertMovesLocalPluginAsideAndRestoresItWhenRequireFails(): void
    {
        $dir = sys_get_temp_dir() . '/aeon-convert-' . bin2hex(random_bytes(4));
        mkdir($dir . '/custom/plugins/AcmeFoo/src', 0777, true);
        file_put_contents($dir . '/custom/plugins/AcmeFoo/src/AcmeFoo.php', '<?php // plugin');
        $storage = new Filesystem(new InMemoryFilesystemAdapter());
        $converter = new PluginConverter($dir, $storage);

        try {
            $converter->convert('custom/plugins/AcmeFoo/', static fn () => throw new \RuntimeException('composer failed'));
            static::fail('require error must propagate');
        } catch (\RuntimeException) {
        }
        static::assertFileExists($dir . '/custom/plugins/AcmeFoo/src/AcmeFoo.php'); // rolled back

        $backup = $converter->convert('custom/plugins/AcmeFoo/', static function (): void {});
        static::assertDirectoryDoesNotExist($dir . '/custom/plugins/AcmeFoo');
        $zipPath = sys_get_temp_dir() . '/aeon-backup-' . bin2hex(random_bytes(4)) . '.zip';
        file_put_contents($zipPath, $storage->read($backup));
        $zip = new \ZipArchive();
        $zip->open($zipPath);
        static::assertSame('<?php // plugin', $zip->getFromName('src/AcmeFoo.php'));

        $this->expectException(\InvalidArgumentException::class);
        $converter->convert('vendor/acme/foo', static function (): void {});
    }

    public function testParsesKeepAChangelogAndPicksTheLocalizedFile(): void
    {
        $releases = PackageDetails::parseChangelog(<<<'MD'
            # Changelog

            ## [Unreleased]

            ## [0.2.0] - 2026-12-06

            ### Added

            - Fuzzy **search** in the `Management` tab,
              wrapped onto a second line
            - See [docs](https://example.com)

            ## 0.1.0
            - First release
            MD);

        static::assertSame([
            ['version' => '0.2.0', 'date' => '2026-12-06', 'groups' => [
                ['title' => 'Added', 'items' => ['Fuzzy search in the Management tab, wrapped onto a second line', 'See docs']],
            ]],
            ['version' => '0.1.0', 'date' => null, 'groups' => [['title' => null, 'items' => ['First release']]]],
        ], $releases);

        $files = ['' => 'default', 'de-DE' => 'deutsch'];
        static::assertSame('deutsch', PackageDetails::chooseChangelog($files, 'de-DE'));
        static::assertSame('default', PackageDetails::chooseChangelog($files, 'fr-FR'));
        static::assertSame('english', PackageDetails::chooseChangelog(['en-GB' => 'english'], 'ja-JP'));
        static::assertNull(PackageDetails::chooseChangelog([], 'de-DE'));
    }

    public function testDescribesAuditAdvisories(): void
    {
        $advisories = json_decode('{"swag/paypal": [{"advisoryId": "PKSA-j2kt-s1z2-f6dk", "packageName": "swag/paypal", "affectedVersions": ">=10.0.0,<10.8.1", "title": "Order id injection", "link": "https://example.test/a"}]}', true);

        static::assertSame(
            'Composer blocks package versions with known security advisories, the likely cause here. Update these installed packages first: swag/paypal 10.6.0: Order id injection (PKSA-j2kt-s1z2-f6dk, https://example.test/a)',
            ComposerAudit::describe($advisories, static fn (): string => '10.6.0'),
        );
        static::assertNull(ComposerAudit::describe([], static fn (): ?string => null));
    }

    private static function package(string $version, string $core, string $type = PackageCatalog::PLUGIN_TYPE): CompletePackage
    {
        $parser = new VersionParser();
        $package = new CompletePackage('acme/foo', $parser->normalize($version), $version);
        $package->setType($type);
        $package->setExtra(['shopware-plugin-class' => 'Acme\\Foo\\AcmeFoo']);
        $package->setRequires(['shopware/core' => new Link('acme/foo', 'shopware/core', $parser->parseConstraints($core), Link::TYPE_REQUIRE, $core)]);

        return $package;
    }
}
