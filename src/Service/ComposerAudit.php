<?php declare(strict_types=1);

namespace AeonComposerRegistry\Service;

use Composer\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * `composer require` has no structured output for resolver failures, but since Composer 2.9 the
 * most common cause, a locked package with a security advisory, is available as JSON through
 * `composer audit --format=json`. Runs in-process, the same way core's CommandExecutor does.
 */
class ComposerAudit
{
    public function __construct(private readonly string $projectDir)
    {
    }

    /**
     * @return array<string, list<array<string, mixed>>> `advisories` of the audit JSON, keyed by package
     */
    public function advisories(): array
    {
        PackageCatalog::ensureComposerHome($this->projectDir);
        $application = new Application();
        $application->setAutoExit(false);
        $output = new BufferedOutput();
        // Exit code is non-zero whenever advisories exist, so only the JSON tells success apart.
        $application->run(new ArrayInput([
            'command' => 'audit',
            '--locked' => null,
            // Only root requirements get re-resolved (and so blocked); locked transitive packages stay as they are.
            '--direct' => null,
            '--format' => 'json',
            '--abandoned' => 'ignore',
            '--working-dir' => $this->projectDir,
            '--no-interaction' => null,
        ]), $output);

        $json = json_decode($output->fetch(), true);

        return \is_array($json) && \is_array($json['advisories'] ?? null) ? $json['advisories'] : [];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $advisories
     * @param callable(string): ?string $installedVersion
     */
    public static function describe(array $advisories, callable $installedVersion): ?string
    {
        $lines = [];
        foreach ($advisories as $package => $list) {
            foreach ($list as $advisory) {
                $lines[] = \sprintf(
                    '%s %s: %s (%s, %s)',
                    $package,
                    $installedVersion($package) ?? '',
                    $advisory['title'] ?? '',
                    $advisory['advisoryId'] ?? '',
                    $advisory['link'] ?? '',
                );
            }
        }

        return $lines === [] ? null : 'Composer blocks package versions with known security advisories, the likely cause here. '
            . 'Update these installed packages first: ' . implode(' | ', $lines);
    }
}
