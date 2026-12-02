<?php

namespace Giantpeach\WpModernImages;

use League\Glide\ServerFactory;
use League\Glide\Server;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\Filesystem;

/**
 * Turns attachment + size config into Glide parameters and URLs.
 *
 * Rendering never processes an image. url() works out where a variant lives
 * (a hash, no pixels touched) and, when it is not cached yet, returns a
 * signed URL that lets the /img/ route build it on first request. The
 * expensive work happens in Generator, one variant per request, under locks.
 */
class ImageProcessor
{
    /** URL query keys. Deliberately not w/s/p: those are WordPress query vars. */
    public const QUERY_KEYS = [
        'w' => 'iw',
        'h' => 'ih',
        'fit' => 'fit',
        'fm' => 'fm',
        'q' => 'q',
    ];

    public const FITS = ['crop', 'max', 'stretch', 'contain', 'fill', 'fill-max'];
    public const FORMATS = ['jpg', 'pjpg', 'png', 'gif', 'webp', 'avif'];

    private const MAX_DIMENSION = 10000;

    private static ?ImageProcessor $instance = null;
    private ?Server $server = null;
    private Cache $cache;
    private string $uploadsPath;
    private string $uploadsUrl;

    public static function getInstance(): ImageProcessor
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        $this->cache = Cache::getInstance();
        $uploadDir = wp_upload_dir();
        $this->uploadsPath = $uploadDir['basedir'];
        $this->uploadsUrl = $uploadDir['baseurl'];
    }

    public function getServer(): Server
    {
        if ($this->server === null) {
            $this->server = ServerFactory::create([
                'source' => new Filesystem(new LocalFilesystemAdapter($this->uploadsPath)),
                'cache' => new Filesystem(new LocalFilesystemAdapter($this->cache->getCachePath())),
                'driver' => extension_loaded('imagick') ? 'imagick' : 'gd',
                'temp_dir' => $this->cache->getWorkDir('tmp'),
                'max_image_size' => (int) apply_filters('gp_modern_images_max_image_size', 4096 * 4096),
                // "<hash>.webp" rather than "<hash>", so the web server can
                // serve cached variants directly with the right Content-Type.
                'cache_with_file_extensions' => true,
            ]);
        }

        return $this->server;
    }

    /**
     * URL for one variant. Cached variants get a plain /img/ URL; missing ones
     * get the same URL plus signed build parameters. Either way the URL is
     * stable, so page caches holding it stay valid once the file exists.
     */
    public function url(int $attachmentId, array $config, string $format): ?string
    {
        // Art-directed breakpoints pointing at a GIF are left out; see isPassthrough().
        if ($this->isPassthrough($attachmentId)) {
            return null;
        }

        $variant = $this->variant($attachmentId, $config, $format);

        if ($variant === null) {
            return null;
        }

        [$sourcePath, $params, $cachePath] = $variant;

        $url = $this->cache->getFileUrl($cachePath);

        if ($this->cache->fileExists($cachePath)) {
            return $url;
        }

        Queue::add($cachePath, $sourcePath, $params, $attachmentId);

        return add_query_arg($this->signedQuery($cachePath, $params), $url);
    }

    /**
     * Kept for backwards compatibility. It used to build the image inline;
     * it now only returns its URL. Use Generator to build images.
     */
    public function process(int $attachmentId, array $params, string $format): ?string
    {
        return $this->url($attachmentId, $params, $format);
    }

    /**
     * [source path relative to uploads, Glide params, cache path], or null if
     * the attachment has no file on disk.
     */
    public function variant(int $attachmentId, array $config, string $format): ?array
    {
        $filePath = get_attached_file($attachmentId);

        if (!$filePath || !file_exists($filePath)) {
            return null;
        }

        $sourcePath = str_replace($this->uploadsPath . '/', '', $filePath);

        [$width, $height] = $this->clampToSource(
            $attachmentId,
            $filePath,
            (int) ($config['w'] ?? 0),
            (int) ($config['h'] ?? 0)
        );

        $params = [
            'w' => $width,
            'h' => $height,
            'fit' => $this->mapFitMode($config['fit'] ?? 'cover'),
            'fm' => $format,
            'q' => (int) ($config['q'] ?? 80),
        ];

        return [$sourcePath, $params, $this->getServer()->getCachePath($sourcePath, $params)];
    }

    /**
     * Never ask for more pixels than the source has. Retina 2x of a large
     * breakpoint otherwise upscales (3840px from a 2560px upload), which costs
     * far more to encode and gains nothing. Scales both sides by the same
     * factor so crops keep their aspect ratio.
     */
    private function clampToSource(int $attachmentId, string $filePath, int $width, int $height): array
    {
        $meta = wp_get_attachment_metadata($attachmentId);
        $sourceWidth = (int) ($meta['width'] ?? 0);
        $sourceHeight = (int) ($meta['height'] ?? 0);

        if (!$sourceWidth || !$sourceHeight) {
            $size = @getimagesize($filePath);
            if (!$size) {
                return [$width, $height];
            }
            [$sourceWidth, $sourceHeight] = $size;
        }

        $factor = 1.0;

        if ($width > 0) {
            $factor = min($factor, $sourceWidth / $width);
        }

        if ($height > 0) {
            $factor = min($factor, $sourceHeight / $height);
        }

        if ($factor >= 1.0) {
            return [$width, $height];
        }

        return [
            $width > 0 ? max(1, (int) floor($width * $factor)) : 0,
            $height > 0 ? max(1, (int) floor($height * $factor)) : 0,
        ];
    }

    /**
     * Query args for a variant URL: the build params under their URL keys
     * plus an HMAC over cache path and params.
     */
    private function signedQuery(string $cachePath, array $params): array
    {
        $query = [];

        foreach (self::QUERY_KEYS as $param => $key) {
            $query[$key] = $params[$param];
        }

        $query['sig'] = $this->sign($cachePath, $params);

        return $query;
    }

    public function sign(string $cachePath, array $params): string
    {
        ksort($params);

        return substr(
            hash_hmac('sha256', ltrim($cachePath, '/') . '?' . http_build_query($params), $this->signingKey()),
            0,
            32
        );
    }

    /**
     * Read and validate build params from a request's query args. Returns the
     * Glide params only if the signature matches and they hash to the
     * requested cache path; anything else is null.
     */
    public function paramsFromRequest(string $cachePath, array $query): ?array
    {
        $params = [];

        foreach (self::QUERY_KEYS as $param => $key) {
            if (!isset($query[$key]) || !is_scalar($query[$key])) {
                return null;
            }
            $params[$param] = (string) $query[$key];
        }

        foreach (['w', 'h', 'q'] as $numeric) {
            if (!ctype_digit($params[$numeric]) || (int) $params[$numeric] > self::MAX_DIMENSION) {
                return null;
            }
            $params[$numeric] = (int) $params[$numeric];
        }

        if (!in_array($params['fit'], self::FITS, true) || !in_array($params['fm'], self::FORMATS, true)) {
            return null;
        }

        $signature = isset($query['sig']) && is_string($query['sig']) ? $query['sig'] : '';

        if (!hash_equals($this->sign($cachePath, $params), $signature)) {
            return null;
        }

        // The signature already binds path and params together; this just
        // confirms the URL still matches how Glide names the file.
        if ($this->getServer()->getCachePath(self::sourceFromCachePath($cachePath), $params) !== $cachePath) {
            return null;
        }

        return $params;
    }

    /**
     * Cache paths are "<source path>/<hash>" (Glide groups cache in folders
     * named after the source), so the source is everything before the hash.
     */
    public static function sourceFromCachePath(string $cachePath): string
    {
        return dirname(ltrim($cachePath, '/'));
    }

    public function getSourceUrl(string $sourcePath): string
    {
        return $this->uploadsUrl . '/' . ltrim($sourcePath, '/');
    }

    private function signingKey(): string
    {
        if (defined('WP_MODERN_IMAGES_SIGN_KEY')) {
            return WP_MODERN_IMAGES_SIGN_KEY;
        }

        return hash('sha256', 'gp-modern-images|' . wp_salt('auth'));
    }

    /**
     * Attachments that are never processed and are served as uploaded.
     * GIFs: Glide resizes every frame of an animation, which is extremely
     * slow and memory-hungry, and the result loses the animation anyway.
     */
    public function isPassthrough(int $attachmentId): bool
    {
        return get_post_mime_type($attachmentId) === 'image/gif';
    }

    public static function isPassthroughSource(string $sourcePath): bool
    {
        return strtolower(pathinfo($sourcePath, PATHINFO_EXTENSION)) === 'gif';
    }

    public function getOriginalFormat(int $attachmentId): string
    {
        $mimeType = get_post_mime_type($attachmentId);

        $formatMap = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
        ];

        return $formatMap[$mimeType] ?? 'jpg';
    }

    public function getMimeType(string $format): string
    {
        $mimeMap = [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
        ];

        return $mimeMap[$format] ?? 'image/jpeg';
    }

    private function mapFitMode(string $fit): string
    {
        $fitMap = [
            'cover' => 'crop',
            'contain' => 'max',
            'fill' => 'stretch',
            'crop' => 'crop',
        ];

        return $fitMap[$fit] ?? 'crop';
    }
}
