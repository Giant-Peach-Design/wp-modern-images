<?php

namespace Giantpeach\WpModernImages;

/**
 * Variants that have been rendered into a page but not built yet.
 *
 * One small JSON file per variant in the work directory. Rendering adds an
 * entry the first time it hands out a signed URL; Generator removes it once
 * the file exists. `wp modern-images warm` works through what is left, so a
 * new image can be built from the CLI (no PHP-FPM time limit) instead of by
 * the first visitors.
 */
class Queue
{
    public static function add(string $cachePath, string $sourcePath, array $params, int $attachmentId): void
    {
        $file = self::file($cachePath);

        if (file_exists($file)) {
            return;
        }

        @file_put_contents($file, wp_json_encode([
            'cache' => $cachePath,
            'source' => $sourcePath,
            'params' => $params,
            'attachment' => $attachmentId,
        ]), LOCK_EX);
    }

    public static function remove(string $cachePath): void
    {
        $file = self::file($cachePath);

        if (file_exists($file)) {
            @unlink($file);
        }
    }

    /**
     * @return array<int, array{cache: string, source: string, params: array, attachment: int}>
     */
    public static function all(?int $attachmentId = null): array
    {
        $entries = [];

        foreach (glob(self::dir() . '/*.json') ?: [] as $file) {
            $entry = json_decode((string) file_get_contents($file), true);

            if (!is_array($entry) || empty($entry['cache']) || !isset($entry['source'], $entry['params'])) {
                @unlink($file);
                continue;
            }

            if ($attachmentId !== null && (int) ($entry['attachment'] ?? 0) !== $attachmentId) {
                continue;
            }

            $entries[] = $entry;
        }

        return $entries;
    }

    public static function count(): int
    {
        return count(glob(self::dir() . '/*.json') ?: []);
    }

    private static function file(string $cachePath): string
    {
        return self::dir() . '/' . md5($cachePath) . '.json';
    }

    private static function dir(): string
    {
        return Cache::getInstance()->getWorkDir('pending');
    }
}
