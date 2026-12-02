<?php

namespace Giantpeach\WpModernImages;

/**
 * Builds one variant at a time, safely.
 *
 * - Only one process builds a given variant; others wait briefly for it.
 * - At most N variants are built at once per site (filter
 *   gp_modern_images_max_concurrent, default 2), so image work can never take
 *   every PHP-FPM worker.
 * - A variant that fails is not retried for 10 minutes.
 * - ImageMagick runs single-threaded and writes its temp files to the work
 *   directory, where the hourly cleanup removes anything a killed worker
 *   left behind (they used to pile up in /tmp).
 */
class Generator
{
    public const BUILT = 'built';
    public const EXISTS = 'exists';
    public const BUSY = 'busy';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';

    private const FAILURE_TTL = 600;

    private Cache $cache;
    private ImageProcessor $processor;

    public function __construct()
    {
        $this->cache = Cache::getInstance();
        $this->processor = ImageProcessor::getInstance();
    }

    /**
     * Build a variant if it is missing. Returns one of the class constants.
     *
     * Non-blocking (web requests): give up quickly when others are busy, so
     * the caller can fall back to the original image.
     * Blocking (CLI): wait for a slot instead.
     */
    public function build(string $cachePath, string $sourcePath, array $params, bool $blocking = false): string
    {
        if ($this->cache->fileExists($cachePath)) {
            Queue::remove($cachePath);
            return self::EXISTS;
        }

        if (ImageProcessor::isPassthroughSource($sourcePath)) {
            Queue::remove($cachePath);
            return self::SKIPPED;
        }

        if (!$blocking && $this->recentlyFailed($cachePath)) {
            return self::FAILED;
        }

        $keyLock = $this->lock('key-' . md5($cachePath), $blocking);

        if ($keyLock === null) {
            // Someone else is building this exact variant; give them a moment.
            return $this->waitForFile($cachePath) ? self::EXISTS : self::BUSY;
        }

        try {
            // It may have been finished while we waited for the lock.
            if ($this->cache->fileExists($cachePath)) {
                Queue::remove($cachePath);
                return self::EXISTS;
            }

            $slot = $this->acquireSlot($blocking);

            if ($slot === null) {
                return self::BUSY;
            }

            try {
                $this->prepareImagick();
                $this->processor->getServer()->makeImage($sourcePath, $params);
                Queue::remove($cachePath);
                $this->clearFailure($cachePath);

                return self::BUILT;
            } catch (\Throwable $e) {
                error_log('WP Modern Images: Failed to build ' . $cachePath . ' - ' . $e->getMessage());
                $this->markFailed($cachePath);

                return self::FAILED;
            } finally {
                $this->release($slot);
            }
        } finally {
            $this->release($keyLock, true);
        }
    }

    private function acquireSlot(bool $blocking)
    {
        $slots = max(1, (int) apply_filters('gp_modern_images_max_concurrent', 2));

        do {
            for ($i = 0; $i < $slots; $i++) {
                $handle = $this->lock('slot-' . $i, false);
                if ($handle !== null) {
                    return $handle;
                }
            }

            if ($blocking) {
                usleep(250000);
            }
        } while ($blocking);

        return null;
    }

    private function waitForFile(string $cachePath): bool
    {
        $deadline = microtime(true) + (float) apply_filters('gp_modern_images_lock_wait', 5);

        while (microtime(true) < $deadline) {
            usleep(250000);
            clearstatcache();

            if ($this->cache->fileExists($cachePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An flock()ed handle, or null if it is held elsewhere (non-blocking).
     * flock is released by the kernel if the process dies, so a killed worker
     * can never leave a lock stuck.
     */
    private function lock(string $name, bool $blocking)
    {
        $file = $this->cache->getWorkDir('locks') . '/' . $name . '.lock';
        $handle = @fopen($file, 'c');

        if ($handle === false) {
            return null;
        }

        if (!flock($handle, $blocking ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return null;
        }

        return $handle;
    }

    private function release($handle, bool $delete = false): void
    {
        if (!is_resource($handle)) {
            return;
        }

        $path = stream_get_meta_data($handle)['uri'] ?? null;

        flock($handle, LOCK_UN);
        fclose($handle);

        if ($delete && $path) {
            @unlink($path);
        }
    }

    private function prepareImagick(): void
    {
        static $done = false;

        if ($done || !class_exists('Imagick')) {
            return;
        }

        $done = true;

        // One thread per build. Several workers each spinning up a thread per
        // core is what pushed builds past the request timeout.
        \Imagick::setResourceLimit(\Imagick::RESOURCETYPE_THREAD, 1);

        // Pixel-cache spill files go somewhere we clean up, not the shared
        // /tmp. (No RESOURCETYPE_TIME: in ImageMagick 6 it counts from the
        // first image the process ever handled, so it would start failing
        // every build in a long-lived PHP-FPM worker.)
        if (method_exists('Imagick', 'setRegistry')) {
            \Imagick::setRegistry('temporary-path', $this->cache->getWorkDir('tmp'));
        }
    }

    private function recentlyFailed(string $cachePath): bool
    {
        $marker = $this->failureMarker($cachePath);

        return file_exists($marker) && (time() - filemtime($marker)) < self::FAILURE_TTL;
    }

    private function markFailed(string $cachePath): void
    {
        @touch($this->failureMarker($cachePath));
    }

    private function clearFailure(string $cachePath): void
    {
        @unlink($this->failureMarker($cachePath));
    }

    private function failureMarker(string $cachePath): string
    {
        return $this->cache->getWorkDir('failed') . '/' . md5($cachePath);
    }

    /**
     * Hourly: remove temp files, failure markers and lock files old enough
     * that nothing can still be using them.
     */
    public static function cleanup(int $maxAge = 3600): array
    {
        $cache = Cache::getInstance();
        $removed = [];

        foreach (['tmp' => $maxAge, 'failed' => self::FAILURE_TTL, 'locks' => $maxAge, 'pending' => max($maxAge, 30 * DAY_IN_SECONDS)] as $dir => $age) {
            $removed[$dir] = 0;

            foreach (glob($cache->getWorkDir($dir) . '/*') ?: [] as $file) {
                // Slot lock files are permanent: unlinking one while it is
                // held would let an extra build start alongside it.
                if (strpos(basename($file), 'slot-') === 0) {
                    continue;
                }

                if (is_file($file) && (time() - filemtime($file)) > $age && @unlink($file)) {
                    $removed[$dir]++;
                }
            }
        }

        return $removed;
    }
}
