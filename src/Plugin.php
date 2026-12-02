<?php

namespace Giantpeach\WpModernImages;

class Plugin
{
    public const CLEANUP_HOOK = 'gp_modern_images_cleanup';

    private static ?Plugin $instance = null;

    public static function init(): Plugin
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function __construct()
    {
        $this->loadHelpers();
        $this->registerHooks();
    }

    private function loadHelpers(): void
    {
        require_once WP_MODERN_IMAGES_PATH . 'src/helpers.php';
    }

    private function registerHooks(): void
    {
        add_action('init', [$this, 'addRewriteRules']);
        add_action('init', [$this, 'scheduleCleanup']);
        add_filter('query_vars', [$this, 'addQueryVars']);
        // parse_request runs before WP_Query, so image requests skip the main
        // query entirely.
        add_action('parse_request', [$this, 'handleImageRequest']);
        add_filter('redirect_canonical', [$this, 'preventTrailingSlashRedirect'], 10, 2);
        add_action(self::CLEANUP_HOOK, [Generator::class, 'cleanup']);

        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('modern-images', CliCommand::class);
        }
    }

    public function addRewriteRules(): void
    {
        add_rewrite_rule(
            '^img/(.+)$',
            'index.php?gp_image_path=$matches[1]',
            'top'
        );
    }

    public function addQueryVars(array $vars): array
    {
        $vars[] = 'gp_image_path';
        return $vars;
    }

    public function handleImageRequest(\WP $wp): void
    {
        $imagePath = $wp->query_vars['gp_image_path'] ?? '';

        if (!$imagePath || !is_string($imagePath)) {
            return;
        }

        $server = new ImageServer();
        $server->serve($imagePath, wp_unslash($_GET));
    }

    public function preventTrailingSlashRedirect($redirect_url, $requested_url)
    {
        if (get_query_var('gp_image_path')) {
            return false;
        }

        return $redirect_url;
    }

    public function scheduleCleanup(): void
    {
        if (!wp_next_scheduled(self::CLEANUP_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'hourly', self::CLEANUP_HOOK);
        }
    }

    public static function activate(): void
    {
        $instance = self::init();
        $instance->addRewriteRules();
        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        wp_clear_scheduled_hook(self::CLEANUP_HOOK);
        flush_rewrite_rules();
    }
}
