<?php

if (!defined('ABSPATH')) {
    exit;
}

class Heggsvision_Webhook_Handler
{
    public function __construct()
    {
        add_action('woocommerce_api_heggsvision_webhook', [$this, 'handle']);
    }

    public function handle(): void
    {
        $raw_body = (string) file_get_contents('php://input');
        $payload = json_decode($raw_body, true);

        if (!is_array($payload) || empty($payload['order_id'])) {
            $this->respond(['error' => 'Invalid payload'], 400);
        }

        $order = wc_get_order(absint($payload['order_id']));
        if (!$order) {
            $this->respond(['error' => 'Order not found'], 404);
        }

        $gateway = $this->get_gateway();
        if (!$gateway || !$this->verify_signature($raw_body, $gateway)) {
            $order->add_order_note('heggsvision webhook rejected: invalid signature.');
            Heggsvision_Logger::error('Webhook rejected: invalid signature.', ['order_id' => $order->get_id()]);
            $this->respond(['error' => 'Invalid signature'], 401);
        }

        if ($order->get_payment_method() !== $gateway->id) {
            Heggsvision_Logger::error('Webhook rejected: payment method mismatch.', ['order_id' => $order->get_id()]);
            $this->respond(['error' => 'Payment method mismatch'], 409);
        }

        $platform_order_id = sanitize_text_field((string) ($payload['platform_order_id'] ?? ''));
        $known_platform_order_id = (string) $order->get_meta('_heggsvision_platform_order_id');
        if ($platform_order_id === '' || $known_platform_order_id === '' || !hash_equals($known_platform_order_id, $platform_order_id)) {
            $order->add_order_note('heggsvision webhook rejected: platform order mismatch.');
            Heggsvision_Logger::error('Webhook rejected: platform order mismatch.', ['order_id' => $order->get_id()]);
            $this->respond(['error' => 'Order mismatch'], 409);
        }

        $status = sanitize_text_field((string) ($payload['status'] ?? ''));
        $event = sanitize_text_field((string) ($payload['event'] ?? ''));

        if ($status === 'paid' || $event === 'payment.completed') {
            $gateway->mark_paid($order, 'heggsvision server webhook confirmed payment.');
            Heggsvision_Logger::info('Webhook confirmed payment.', ['order_id' => $order->get_id()]);
        } elseif ($status === 'refunded' || $event === 'payment.refunded') {
            $order->update_status('refunded', 'heggsvision server webhook marked payment refunded.');
            Heggsvision_Logger::info('Webhook marked payment refunded.', ['order_id' => $order->get_id()]);
        } elseif ($status === 'chargeback' || $event === 'payment.chargeback') {
            $order->update_status('failed', 'heggsvision server webhook reported a chargeback or dispute.');
            Heggsvision_Logger::info('Webhook reported chargeback.', ['order_id' => $order->get_id()]);
        } elseif ($status === 'failed' || $status === 'cancelled' || $event === 'payment.failed' || $event === 'payment.cancelled') {
            $order->update_status('failed', 'heggsvision server webhook marked payment failed.');
            Heggsvision_Logger::info('Webhook marked payment failed.', ['order_id' => $order->get_id()]);
        } else {
            $order->add_order_note('heggsvision server webhook reports pending payment.');
            Heggsvision_Logger::info('Webhook reports pending payment.', ['order_id' => $order->get_id()]);
        }

        $order->save();
        $this->respond(['ok' => true], 200);
    }

    private function get_gateway(): ?WC_Gateway_Heggsvision
    {
        $gateways = WC()->payment_gateways()->payment_gateways();
        return isset($gateways['heggsvision']) && $gateways['heggsvision'] instanceof WC_Gateway_Heggsvision
            ? $gateways['heggsvision']
            : null;
    }

    private function verify_signature(string $raw_body, WC_Gateway_Heggsvision $gateway): bool
    {
        $secret = (string) $gateway->get_option('webhook_secret');
        $signature = sanitize_text_field((string) ($_SERVER['HTTP_X_HEGGSVISION_SIGNATURE'] ?? ''));

        if ($secret === '' || $signature === '') {
            return false;
        }

        return Heggsvision_Signature::verify_raw_body($raw_body, $signature, $secret);
    }

    private function respond(array $body, int $status): void
    {
        status_header($status);
        wp_send_json($body);
    }
}
