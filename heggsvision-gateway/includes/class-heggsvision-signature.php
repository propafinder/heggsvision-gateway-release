<?php

if (!defined('ABSPATH')) {
    exit;
}

class Heggsvision_Signature
{
    public static function verify_raw_body(string $raw_body, string $signature, string $secret): bool
    {
        if ($raw_body === '' || $signature === '' || $secret === '') {
            return false;
        }

        if (strlen($signature) !== 64 || !ctype_xdigit($signature)) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $raw_body, $secret), $signature);
    }

    public static function verify_return(array $params, string $signature, string $secret): bool
    {
        if ($signature === '' || $secret === '') {
            return false;
        }

        if (strlen($signature) !== 64 || !ctype_xdigit($signature)) {
            return false;
        }

        $payload = http_build_query($params, '', '&', PHP_QUERY_RFC1738);
        return hash_equals(hash_hmac('sha256', $payload, $secret), $signature);
    }
}
