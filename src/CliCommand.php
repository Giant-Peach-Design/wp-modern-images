<?php

namespace Giantpeach\WpModernImages;

use WP_CLI;

/**
 * Build and maintain WP Modern Images variants.
 */
class CliCommand
{
    /**
     * Build variants that pages have asked for but that don't exist yet.
     *
     * Every time a page renders an image variant that isn't cached, it is
     * added to a pending queue. This builds everything in that queue from the
     * CLI, where there's no PHP-FPM time limit, so visitors don't have to.
     * Visit the pages first (or let traffic do it) to fill the queue.
     *
     * ## OPTIONS
     *
     * [--attachment=<id>]
     * : Only build variants of this attachment.
     *
     * [--limit=<n>]
     * : Stop after this many variants.
     *
     * ## EXAMPLES
     *
     *     wp modern-images warm
     *     wp modern-images warm --attachment=6092
     */
    public function warm(array $args, array $assoc): void
    {
        $attachment = isset($assoc['attachment']) ? (int) $assoc['attachment'] : null;
        $limit = isset($assoc['limit']) ? max(1, (int) $assoc['limit']) : null;

        $entries = Queue::all($attachment);

        if ($limit !== null) {
            $entries = array_slice($entries, 0, $limit);
        }

        if (!$entries) {
            WP_CLI::success('Nothing pending.');
            return;
        }

        $generator = new Generator();
        $counts = [Generator::BUILT => 0, Generator::EXISTS => 0, Generator::FAILED => 0, Generator::BUSY => 0, Generator::SKIPPED => 0];
        $progress = WP_CLI\Utils\make_progress_bar('Building variants', count($entries));

        foreach ($entries as $entry) {
            $result = $generator->build($entry['cache'], $entry['source'], $entry['params'], true);
            $counts[$result]++;

            if ($result === Generator::FAILED) {
                WP_CLI::warning('Failed: ' . $entry['cache']);
            }

            $progress->tick();
        }

        $progress->finish();

        $message = sprintf(
            'Built %d, already existed %d, skipped %d (GIF), failed %d.',
            $counts[Generator::BUILT],
            $counts[Generator::EXISTS],
            $counts[Generator::SKIPPED],
            $counts[Generator::FAILED]
        );

        $counts[Generator::FAILED] ? WP_CLI::warning($message) : WP_CLI::success($message);
    }

    /**
     * Show cache, queue and scratch-space usage.
     *
     * ## EXAMPLES
     *
     *     wp modern-images status
     */
    public function status(): void
    {
        $cache = Cache::getInstance();

        $rows = [
            ['item' => 'cache dir', 'value' => $cache->getCachePath()],
            ['item' => 'cache size', 'value' => size_format($this->dirSize($cache->getCachePath()))],
            ['item' => 'work dir', 'value' => $cache->getWorkPath()],
            ['item' => 'pending variants', 'value' => Queue::count()],
            ['item' => 'recently failed', 'value' => count(glob($cache->getWorkDir('failed') . '/*') ?: [])],
            ['item' => 'temp files', 'value' => count(glob($cache->getWorkDir('tmp') . '/*') ?: [])],
            ['item' => 'temp size', 'value' => size_format($this->dirSize($cache->getWorkDir('tmp')))],
            ['item' => 'cleanup scheduled', 'value' => wp_next_scheduled(Plugin::CLEANUP_HOOK) ? 'yes' : 'no'],
        ];

        WP_CLI\Utils\format_items('table', $rows, ['item', 'value']);
    }

    /**
     * Remove leftover temp files, stale locks and failure markers.
     *
     * ## OPTIONS
     *
     * [--cache]
     * : Also delete every built variant and the pending queue. Variants are
     * rebuilt on demand afterwards.
     *
     * [--yes]
     * : Skip the confirmation for --cache.
     *
     * ## EXAMPLES
     *
     *     wp modern-images clean
     *     wp modern-images clean --cache --yes
     */
    public function clean(array $args, array $assoc): void
    {
        $removed = Generator::cleanup(0);

        WP_CLI::log(sprintf(
            'Removed %d temp files, %d failure markers, %d lock files, %d stale queue entries.',
            $removed['tmp'],
            $removed['failed'],
            $removed['locks'],
            $removed['pending']
        ));

        if (empty($assoc['cache'])) {
            WP_CLI::success('Done.');
            return;
        }

        WP_CLI::confirm('Delete every built image variant?', $assoc);

        $cache = Cache::getInstance();
        $this->emptyDir($cache->getCachePath());
        $this->emptyDir($cache->getWorkDir('pending'));

        WP_CLI::success('Cache cleared.');
    }

    private function dirSize(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        $size = 0;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $size += $file->getSize();
        }

        return $size;
    }

    private function emptyDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }
}
