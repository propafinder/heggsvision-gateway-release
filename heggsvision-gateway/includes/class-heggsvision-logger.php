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

    public static function info(string $message, array $context = []): void
    {
        $logger = self::logger();
        if ($logger) {
            $logger->info($message, ['source' => self::SOURCE] + $context);
        }
    }

    public static function error(string $message, array $context = []): void
    {
        $logger = self::logger();
        if ($logger) {
            $logger->error($message, ['source' => self::SOURCE] + $context);
        }
    }
}
