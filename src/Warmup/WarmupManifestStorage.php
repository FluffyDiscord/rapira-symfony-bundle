<?php

namespace FluffyDiscord\RapiraBundle\Warmup;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Filesystem\Filesystem;

/**
 * @invariant Keep the manifest JSON, never includable PHP: opcache serves stale reads under
 *            validate_timestamps=0, and a relocated manifest_path would execute writable code.
 */
class WarmupManifestStorage
{
    private const int VERSION = 1;

    private bool $writeFailureLogged = false;

    public function __construct(
        private readonly string                 $manifestPath,
        private readonly Filesystem             $filesystem,
        private readonly ?ParameterBagInterface $parameterBag = null,
        private readonly ?LoggerInterface       $logger = null,
    )
    {
    }

    private function getContainerBuildId(): string
    {
        // @invariant PhpDumper adds container.build_id at dump time, so it can only be read at runtime.
        try {
            $buildId = $this->parameterBag?->get('container.build_id');

            return is_string($buildId) ? $buildId : '';
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * @return array{classes: list<string>, files: list<string>}|null
     */
    public function read(): ?array
    {
        try {
            if (!is_file($this->manifestPath)) {
                return null;
            }

            $raw = file_get_contents($this->manifestPath);
            if ($raw === false) {
                return null;
            }

            $data = json_decode($raw, true);
            if (!is_array($data)) {
                return null;
            }

            if (($data['version'] ?? null) !== self::VERSION || ($data['build_id'] ?? null) !== $this->getContainerBuildId()) {
                return null;
            }

            $classes = $data['classes'] ?? null;
            $files = $data['files'] ?? null;
            if (!is_array($classes) || !is_array($files)) {
                return null;
            }

            return [
                'classes' => array_values(array_filter($classes, 'is_string')),
                'files' => array_values(array_filter($files, 'is_string')),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    public function exists(): bool
    {
        return $this->read() !== null;
    }

    /**
     * @param list<string> $classes
     * @param list<string> $files
     */
    public function write(array $classes, array $files): bool
    {
        try {
            // @invariant Drop anonymous classes, which can't be autoloaded, and names with non-UTF-8 bytes,
            // which make json_encode fail for the whole manifest.
            $isLearnable = static fn(string $symbol) => !str_contains($symbol, '@anonymous') && preg_match('//u', $symbol) === 1;
            $newClasses = array_values(array_filter($classes, $isLearnable));
            $newFiles = array_values(array_filter($files, static fn(string $file) => preg_match('//u', $file) === 1));

            $current = $this->read() ?? ['classes' => [], 'files' => []];
            $merged = [
                'version' => self::VERSION,
                'build_id' => $this->getContainerBuildId(),
                'classes' => array_values(array_unique(array_merge($current['classes'], $newClasses))),
                'files' => array_values(array_unique(array_merge($current['files'], $newFiles))),
            ];

            $json = json_encode($merged, \JSON_THROW_ON_ERROR);
            $this->filesystem->dumpFile($this->manifestPath, $json);

            return true;
        } catch (\Throwable $throwable) {
            $this->logWriteFailure($throwable->getMessage());

            return false;
        }
    }

    private function logWriteFailure(string $reason): void
    {
        if ($this->writeFailureLogged) {
            return;
        }

        $this->writeFailureLogged = true;
        $this->logger?->warning('Rapira warmup: manifest "{path}" is not writable ({reason}); learning disabled, generic warmers still run.', [
            'path' => $this->manifestPath,
            'reason' => $reason,
        ]);
    }
}
