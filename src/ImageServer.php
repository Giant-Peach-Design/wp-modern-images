<?php

namespace Giantpeach\WpModernImages;

class ImageServer
{
    private Cache $cache;

    public function __construct()
    {
        $this->cache = Cache::getInstance();
    }

    /**
     * Serve /img/<cache path>. A cached file is served as-is. A missing one is
     * built on the spot if the request carries a valid signature; if the
     * build is busy or fails, the visitor is redirected to the original
     * upload so they still see an image.
     */
    public function serve(string $imagePath, array $query = []): void
    {
        $filePath = $this->cache->getFilePath($imagePath);

        if ($filePath === '') {
            $this->notFound();
        }

        if (!file_exists($filePath)) {
            $this->buildOrFallBack($imagePath, $query);
            clearstatcache();
        }

        $this->sendFile($filePath);
    }

    private function buildOrFallBack(string $imagePath, array $query): void
    {
        $processor = ImageProcessor::getInstance();
        $params = $processor->paramsFromRequest($imagePath, $query);

        if ($params === null) {
            $this->notFound();
        }

        $sourcePath = ImageProcessor::sourceFromCachePath($imagePath);

        // Signed GIF URLs from before GIFs were passed through may still be
        // in cached pages: send them to the original rather than build.
        if (ImageProcessor::isPassthroughSource($sourcePath)) {
            $this->redirectToOriginal($processor->getSourceUrl($sourcePath));
        }

        $result = (new Generator())->build($imagePath, $sourcePath, $params);

        if ($result === Generator::BUILT || $result === Generator::EXISTS) {
            return;
        }

        $this->redirectToOriginal($processor->getSourceUrl($sourcePath));
    }

    private function sendFile(string $filePath): void
    {
        if (!file_exists($filePath)) {
            $this->notFound();
        }

        // Rejecting '..' in the requested path is not enough on its own: a
        // symlink inside the cache directory still resolves outside it, and no
        // amount of string inspection catches that. Resolve the path for real
        // and confirm where it landed before reading a byte of it.
        $realPath = realpath($filePath);
        $cacheRoot = realpath($this->cache->getCachePath());

        if ($realPath === false || $cacheRoot === false) {
            $this->notFound();
        }

        // realpath() returns backslash-separated paths on Windows, so fold
        // both sides to forward slashes before comparing prefixes.
        $realPath = str_replace('\\', '/', $realPath);
        $cacheRoot = rtrim(str_replace('\\', '/', $cacheRoot), '/') . '/';

        if (strpos($realPath, $cacheRoot) !== 0) {
            $this->notFound();
        }

        $filePath = $realPath;

        // Only ever serve the image types this plugin generates. Previously an
        // unrecognised type fell through to application/octet-stream and was
        // still sent, which turned any readable file into a download.
        $mimeType = $this->getMimeType($filePath);

        if ($mimeType === null) {
            $this->notFound();
        }

        $fileSize = filesize($filePath);
        $lastModified = filemtime($filePath);
        $etag = md5($filePath . $lastModified);

        // Handle conditional requests
        if ($this->isNotModified($etag, $lastModified)) {
            status_header(304);
            exit;
        }

        // Set headers
        status_header(200);
        header('Content-Type: ' . $mimeType);
        header('Content-Length: ' . $fileSize);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $lastModified) . ' GMT');
        header('ETag: "' . $etag . '"');
        header('Cache-Control: public, max-age=31536000, immutable');
        header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT');

        readfile($filePath);
        exit;
    }

    /**
     * Temporary: the optimised variant will exist on a later request, so
     * nothing may cache this redirect.
     */
    private function redirectToOriginal(string $url): void
    {
        nocache_headers();
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        wp_redirect($url, 302, 'WP Modern Images');
        exit;
    }

    private function notFound(): void
    {
        status_header(404);
        nocache_headers();
        exit;
    }

    /**
     * The file's MIME type, or null when it is not an image this plugin serves.
     */
    private function getMimeType(string $filePath): ?string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($filePath);

        // Whitelist valid image types
        $validTypes = [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'image/avif',
        ];

        if (in_array($mimeType, $validTypes, true)) {
            return $mimeType;
        }

        return null;
    }

    private function isNotModified(string $etag, int $lastModified): bool
    {
        $ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
        $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';

        if ($ifNoneMatch && trim($ifNoneMatch, '"') === $etag) {
            return true;
        }

        if ($ifModifiedSince && strtotime($ifModifiedSince) >= $lastModified) {
            return true;
        }

        return false;
    }
}
