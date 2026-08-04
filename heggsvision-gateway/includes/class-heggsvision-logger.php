<?php

if (!defined('ABSPATH')) {
    exit;
}

class Heggsvision_Logger
{
    private const SOURCE = 'heggsvision-gateway';

    private static function logger()
    {
        return function_exists('wc_get_logger') ? wc_get_logger() : null;
    }

    /**
     * The gateway exposes a "Debug log" checkbox that was never actually read,
     * so informational logging ran permanently on every store. Read the stored
     * setting directly rather than instantiating the gateway: the logger is
     * called from contexts where the gateway may not be constructed yet.
     */
    private static function debug_enabled(): bool
    {
        $settings = get_option('woocommerce_heggsvision_settings', []);

        return is_array($settings) && ($settings['debug_log'] ?? 'no') === 'yes';
    }

    public static function info(string $message, array $context = []): void
    {
        if (!self::debug_enabled()) {
            return;
        }

        $logger = self::logger();
        if ($logger) {
            $logger->info($message, ['source' => self::SOURCE] + $context);
        }
    }

    /**
     * Errors are always recorded. They are rare, they indicate a failed or
     * rejected payment, and losing them because a checkbox is off would make
     * incidents undiagnosable.
     */
    public static function error(string $message, array $context = []): void
    {
        $logger = self::logger();
        if ($logger) {
            $logger->error($message, ['source' => self::SOURCE] + $context);
        }
    }
}
