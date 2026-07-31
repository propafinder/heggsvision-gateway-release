<?php

defined('ABSPATH') || exit;

final class Heggsvision_Updater
{
    private const RELEASE_API = 'https://api.github.com/repos/propafinder/heggsvision-gateway-release/releases/latest';
    private const REPOSITORY_URL = 'https://github.com/propafinder/heggsvision-gateway-release';
    private const ASSET_NAME = 'heggsvision-gateway.zip';
    private const CACHE_KEY = 'heggsvision_gateway_release';

    public static function init(): void
    {
        add_filter('update_plugins_github.com', [self::class, 'check_update'], 10, 4);
        add_filter('plugins_api', [self::class, 'plugin_information'], 20, 3);
    }

    public static function check_update($update, array $plugin_data, string $plugin_file, array $locales)
    {
        if ($plugin_file !== plugin_basename(HEGGSVISION_GATEWAY_FILE)) {
            return $update;
        }

        $release = self::get_release();
        if (!$release || version_compare(HEGGSVISION_GATEWAY_VERSION, $release['version'], '>=')) {
            return false;
        }

        return [
            'id' => self::REPOSITORY_URL,
            'slug' => dirname(plugin_basename(HEGGSVISION_GATEWAY_FILE)),
            'version' => $release['version'],
            'url' => self::REPOSITORY_URL,
            'package' => $release['package'],
            'tested' => '6.6',
            'requires_php' => '7.4',
            'autoupdate' => false,
        ];
    }

    public static function plugin_information($result, string $action, $args)
    {
        if ($action !== 'plugin_information' || empty($args->slug)) {
            return $result;
        }

        $slug = dirname(plugin_basename(HEGGSVISION_GATEWAY_FILE));
        if ($args->slug !== $slug) {
            return $result;
        }

        $release = self::get_release();
        if (!$release) {
            return $result;
        }

        return (object) [
            'name' => 'heggsvision Gateway for WooCommerce',
            'slug' => $slug,
            'version' => $release['version'],
            'author' => '<a href="https://heggsvision.uk">heggsvision</a>',
            'homepage' => self::REPOSITORY_URL,
            'requires' => '6.0',
            'tested' => '6.6',
            'requires_php' => '7.4',
            'download_link' => $release['package'],
            'last_updated' => $release['published_at'],
            'sections' => [
                'description' => 'WooCommerce payment gateway that routes orders through heggsvision.',
                'changelog' => nl2br(esc_html($release['notes'])),
            ],
        ];
    }

    private static function get_release(): ?array
    {
        $cached = get_site_transient(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }

        $response = wp_remote_get(self::RELEASE_API, [
            'headers' => [
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'heggsvision-gateway/' . HEGGSVISION_GATEWAY_VERSION,
                'X-GitHub-Api-Version' => '2022-11-28',
            ],
            'timeout' => 10,
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $payload = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($payload) || empty($payload['tag_name']) || empty($payload['assets'])) {
            return null;
        }

        $package = '';
        foreach ($payload['assets'] as $asset) {
            if (($asset['name'] ?? '') === self::ASSET_NAME) {
                $package = (string) ($asset['browser_download_url'] ?? '');
                break;
            }
        }

        if (!$package || strpos($package, 'https://github.com/propafinder/heggsvision-gateway-release/releases/download/') !== 0) {
            return null;
        }

        $release = [
            'version' => ltrim((string) $payload['tag_name'], 'vV'),
            'package' => $package,
            'published_at' => (string) ($payload['published_at'] ?? ''),
            'notes' => (string) ($payload['body'] ?? ''),
        ];

        set_site_transient(self::CACHE_KEY, $release, 6 * HOUR_IN_SECONDS);
        return $release;
    }
}
