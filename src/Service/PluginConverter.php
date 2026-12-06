<?php declare(strict_types=1);

namespace AeonComposerRegistry\Service;

use League\Flysystem\FilesystemOperator;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Hands a custom/plugins plugin over to Composer. Core's PluginFinder prefers a local folder over
 * the vendor copy while Composer's autoloader points at vendor, so the local folder has to go.
 *
 * A ZIP of it is kept in the plugin's private file storage first (it may be a git checkout); the
 * folder itself is parked in the temp dir and only dropped once `composer require` succeeded.
 */
class PluginConverter
{
    public const BACKUP_DIR = 'replaced-plugins';

    public function __construct(
        private readonly string $projectDir,
        private readonly FilesystemOperator $aeonComposerRegistryFilesystemPrivate,
    ) {
    }

    /**
     * @param string $pluginPath plugin path relative to the project, as stored on the plugin entity
     * @param callable(): void $require
     *
     * @return string backup ZIP path in the private file storage
     */
    public function convert(string $pluginPath, callable $require): string
    {
        $folder = basename(rtrim($pluginPath, '/'));
        $source = $this->projectDir . '/custom/plugins/' . $folder;
        if (rtrim($pluginPath, '/') !== 'custom/plugins/' . $folder || $folder === '..' || !is_dir($source)) {
            throw new \InvalidArgumentException('Only plugins in custom/plugins can be converted.');
        }

        $backup = self::BACKUP_DIR . '/' . $folder . '-' . date('YmdHis') . '.zip';
        $this->backup($source, $backup);

        // Removing code from custom/plugins is the point here (core's PluginManagementService
        // deletes plugin folders the same way); plugin *data* goes through flysystem above.
        $fs = new Filesystem();
        $parkedName = uniqid('aeon_convert_', true);
        $fs->rename($source, sys_get_temp_dir() . '/' . $parkedName); // @phpstan-ignore shopware.forbidLocalDiskWrite
        try {
            $require();
        } catch (\Throwable $e) {
            $fs->rename(sys_get_temp_dir() . '/' . $parkedName, $source); // @phpstan-ignore shopware.forbidLocalDiskWrite

            throw $e;
        }
        $fs->remove(sys_get_temp_dir() . '/' . $parkedName);

        return $backup;
    }

    // ponytail: zips everything incl. node_modules/.git; add excludes if backups get too big
    private function backup(string $source, string $target): void
    {
        $zipName = uniqid('aeon_convert_', true) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open(sys_get_temp_dir() . '/' . $zipName, \ZipArchive::CREATE) !== true) {
            throw new \RuntimeException('Could not create backup ZIP.');
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($files as $file) {
            /** @var \SplFileInfo $file */
            $name = substr($file->getPathname(), \strlen($source) + 1);
            $file->isDir() ? $zip->addEmptyDir($name) : $zip->addFile($file->getPathname(), $name);
        }
        if (!$zip->close()) {
            throw new \RuntimeException('Could not write backup ZIP.');
        }

        $stream = fopen(sys_get_temp_dir() . '/' . $zipName, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Could not read backup ZIP.');
        }
        try {
            $this->aeonComposerRegistryFilesystemPrivate->writeStream($target, $stream);
        } finally {
            fclose($stream);
            unlink(sys_get_temp_dir() . '/' . $zipName);
        }
    }
}
