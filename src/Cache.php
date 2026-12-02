<?php

namespace Giantpeach\WpModernImages;

class Cache
{
    private static ?Cache $instance = null;
    private string $cachePath;
    private string $cacheUrl;
    private string $workPath;

    public static function getInstance(): Cache
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        $this->cachePath = $this->resolveCachePath();
        $this->cacheUrl = $this->resolveCacheUrl();
        $this->workPath = $this->resolveWorkPath();
        $this->ensureCacheDirectoryExists();
    }

    private function resolveCachePath(): string
    {
        if (defined('WP_MODERN_IMAGES_CACHE_DIR')) {
            $path = WP_MODERN_IMAGES_CACHE_DIR;
        } else {
            // Not under wp-content/cache/: page-cache plugins treat that whole
            // directory as theirs. WP Super Cache's garbage collector deletes
            // anything in it older than its cache lifetime (30 minutes by
            // default), which wiped every built variant and forced constant
            // rebuilds.
            $path = WP_CONTENT_DIR . '/wp-modern-images-cache';
        }

        return apply_filters('gp_modern_images_cache_path', $path);
    }

    private function resolveCacheUrl(): string
    {
        if (defined('WP_MODERN_IMAGES_CACHE_URL')) {
            $url = WP_MODERN_IMAGES_CACHE_URL;
        } else {
            $url = content_url('/wp-modern-images-cache');
        }

        return apply_filters('gp_modern_images_cache_url', $url);
    }

    /**
     * Scratch space for locks, ImageMagick temp files, failure markers and the
     * pending queue. It sits beside the cache rather than inside it because
     * the cache directory is usually web-readable and none of this should be.
     */
    private function resolveWorkPath(): string
    {
        if (defined('WP_MODERN_IMAGES_WORK_DIR')) {
            $path = WP_MODERN_IMAGES_WORK_DIR;
        } else {
            $path = untrailingslashit($this->cachePath) . '-work';
        }

        return untrailingslashit(apply_filters('gp_modern_images_work_path', $path));
    }

    private function ensureCacheDirectoryExists(): void
    {
        if (!file_exists($this->cachePath)) {
            wp_mkdir_p($this->cachePath);
        }
    }

    public function getCachePath(): string
    {
        return $this->cachePath;
    }

    public function getCacheUrl(): string
    {
        return $this->cacheUrl;
    }

    /**
     * A subdirectory of the work path (locks, tmp, failed, pending), created
     * on first use.
     */
    public function getWorkDir(string $name): string
    {
        $dir = $this->workPath . '/' . $name;

        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        return $dir;
    }

    public function getWorkPath(): string
    {
        return $this->workPath;
    }

    public function getFileUrl(string $relativePath): string
    {
        return home_url('/img/' . ltrim($relativePath, '/'));
    }

    /**
     * Resolve a cache-relative path to an absolute one.
     *
     * Returns an empty string for anything trying to climb out of the cache
     * directory; callers must treat that as "not found". The argument arrives
     * straight from the ^img/(.+)$ rewrite and is therefore attacker
     * controlled, so this cannot assume it looks like a generated cache key.
     */
    public function getFilePath(string $relativePath): string
    {
        // A null byte truncates the string inside the filesystem call, so any
        // check on the tail of the path can be sidestepped with one.
        if (strpos($relativePath, "\0") !== false) {
            return '';
        }

        // Backslashes separate path segments too on some platforms, so fold
        // them in before looking for '..' rather than after.
        $normalised = str_replace('\\', '/', $relativePath);

        foreach (explode('/', $normalised) as $segment) {
            if ($segment === '..') {
                return '';
            }
        }

        return trailingslashit($this->cachePath) . ltrim($normalised, '/');
    }

    public function fileExists(string $relativePath): bool
    {
        $path = $this->getFilePath($relativePath);

        return $path !== '' && file_exists($path);
    }
}
