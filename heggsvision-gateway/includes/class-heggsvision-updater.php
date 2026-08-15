<?php

defined('ABSPATH') || exit;

final class Heggsvision_Updater
{
    private const RELEASE_API = 'https://api.github.com/repos/propafinder/heggsvision-gateway-release/releases/latest';
    private const REPOSITORY_URL = 'https://github.com/propafinder/heggsvision-gateway-release';
    private const ASSET_NAME = 'heggsvision-gateway.zip';
    private const CACHE_KEY = 'heggsvision_gateway_release';

    private const SUMS_NAME = 'SHA256SUMS';

    public static function init(): void
    {
        add_action('admin_init', [self::class, 'maybe_clear_release_cache']);
        add_filter('update_plugins_github.com', [self::class, 'check_update'], 10, 4);
        add_filter('plugins_api', [self::class, 'plugin_information'], 20, 3);
        add_filter('upgrader_pre_download', [self::class, 'verified_download'], 10, 3);
    }

    /**
     * WordPress' "Check again" action clears its own update transient, but not
     * a plugin's private release cache. Honour that explicit refresh so a newly
     * published release appears immediately instead of remaining hidden.
     */
    public static function maybe_clear_release_cache(): void
    {
        if (!current_user_can('update_plugins')) {
            return;
        }

        if (isset($_GET['force-check']) && (string) $_GET['force-check'] === '1') {
            delete_site_transient(self::CACHE_KEY);
        }
    }

    /**
     * Downloads our own release asset and refuses to install it unless its
     * SHA-256 matches the SHA256SUMS published alongside it. Without this the
     * updater installs whatever the release URL happens to serve, so anyone who
     * gained control of the release channel could push arbitrary PHP to every
     * merchant store. Returns false for any package that is not ours so other
     * plugins keep their normal download path.
     */
    public static function verified_download($reply, $package, $upgrader)
    {
        if ($reply !== false || !is_string($package)) {
            return $reply;
        }

        $prefix = self::REPOSITORY_URL . '/releases/download/';
        if (strpos($package, $prefix) !== 0) {
            return $reply;
        }

        $release = self::get_release();
        if (!$release || !isset($release['sums_url']) || $release['sums_url'] === '') {
            return new WP_Error(
                'heggsvision_missing_checksums',
                __('heggsvision update aborted: the release does not publish a SHA256SUMS file.', 'heggsvision-gateway')
            );
        }

        $expected = self::expected_checksum((string) $release['sums_url']);
        if ($expected === '') {
            return new WP_Error(
                'heggsvision_missing_checksums',
                __('heggsvision update aborted: could not read the published checksum.', 'heggsvision-gateway')
            );
        }

        $file = download_url($package);
        if (is_wp_error($file)) {
            return $file;
        }

        $actual = hash_file('sha256', $file);
        if (!is_string($actual) || !hash_equals($expected, strtolower($actual))) {
            @unlink($file);
            return new WP_Error(
                'heggsvision_checksum_mismatch',
                __('heggsvision update aborted: the downloaded package does not match its published checksum.', 'heggsvision-gateway')
            );
        }

        return $file;
    }

    private static function expected_checksum(string $sumsUrl): string
    {
        $response = wp_remote_get($sumsUrl, [
            'timeout' => 10,
            'headers' => ['User-Agent' => 'heggsvision-gateway/' . HEGGSVISION_GATEWAY_VERSION],
        ]);

        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return '';
        }

        foreach (preg_split('/\R/', (string) wp_remote_retrieve_body($response)) as $line) {
            if (preg_match('/^([a-f0-9]{64})\s+\*?' . preg_quote(self::ASSET_NAME, '/') . '$/i', trim($line), $matches) === 1) {
                return strtolower($matches[1]);
            }
        }

        return '';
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
        $sumsUrl = '';
        foreach ($payload['assets'] as $asset) {
            $name = $asset['name'] ?? '';
            if ($name === self::ASSET_NAME) {
                $package = (string) ($asset['browser_download_url'] ?? '');
            } elseif ($name === self::SUMS_NAME) {
                $sumsUrl = (string) ($asset['browser_download_url'] ?? '');
            }
        }

        $downloadPrefix = self::REPOSITORY_URL . '/releases/download/';
        if (!$package || strpos($package, $downloadPrefix) !== 0) {
            return null;
        }
        if ($sumsUrl !== '' && strpos($sumsUrl, $downloadPrefix) !== 0) {
            $sumsUrl = '';
        }

        $release = [
            'version' => ltrim((string) $payload['tag_name'], 'vV'),
            'package' => $package,
            'sums_url' => $sumsUrl,
            'published_at' => (string) ($payload['published_at'] ?? ''),
            'notes' => (string) ($payload['body'] ?? ''),
        ];

        set_site_transient(self::CACHE_KEY, $release, 15 * MINUTE_IN_SECONDS);
        return $release;
    }
}
