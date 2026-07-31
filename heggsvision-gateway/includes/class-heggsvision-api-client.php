<?php

if (!defined('ABSPATH')) {
    exit;
}

class Heggsvision_API_Client
{
    private string $api_base_url;
    private string $api_key;

    public function __construct(string $api_base_url, string $api_key)
    {
        $this->api_base_url = untrailingslashit($api_base_url);
        $this->api_key = $api_key;
    }

    public function create_payment_order(WC_Order $order): array
    {
        $items = [];
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            $items[] = [
                'product_id' => $product ? (string) $product->get_id() : '',
                'sku' => $product ? (string) $product->get_sku() : '',
                'name' => $item->get_name(),
                'quantity' => (float) $item->get_quantity(),
                'unit_amount' => $item->get_quantity() > 0 ? heggsvision_amount_to_minor($item->get_total() / $item->get_quantity(), $order->get_currency()) : null,
                'total_amount' => heggsvision_amount_to_minor($item->get_total(), $order->get_currency()),
            ];
        }

        $payload = [
            'order_id' => (string) $order->get_id(),
            'amount' => heggsvision_amount_to_minor($order->get_total(), $order->get_currency()),
            'currency' => $order->get_currency(),
            'customer_email' => $order->get_billing_email(),
            'customer_name' => trim($order->get_billing_first_name() . ' ' . $order->get_billing_last_name()),
            'callback_url' => WC()->api_request_url('heggsvision_webhook'),
            'return_url' => $order->get_checkout_order_received_url(),
            'items' => $items,
        ];

        $response = wp_remote_post($this->api_base_url, [
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            'body' => wp_json_encode($payload),
        ]);

        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($status < 200 || $status >= 300 || !is_array($body)) {
            throw new RuntimeException('heggsvision API returned an invalid response.');
        }

        if (empty($body['payment_url']) || empty($body['platform_order_id'])) {
            throw new RuntimeException('heggsvision API response is missing payment data.');
        }

        return $body;
    }

    public function get_withdrawal_status(): array
    {
        return $this->request('GET', $this->withdrawals_url());
    }

    public function request_withdrawal(string $wallet_address): array
    {
        return $this->request('POST', $this->withdrawals_url(), [
            'wallet_address' => $wallet_address,
        ]);
    }

    private function withdrawals_url(): string
    {
        if (substr($this->api_base_url, -strlen('/feed')) === '/feed') {
            return substr($this->api_base_url, 0, -strlen('/feed')) . '/withdrawals';
        }

        return trailingslashit(dirname($this->api_base_url)) . 'withdrawals';
    }

    private function request(string $method, string $url, ?array $payload = null): array
    {
        $args = [
            'method' => $method,
            'timeout' => 30,
            'headers' => [
                'Authorization' => 'Bearer ' . $this->api_key,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
        ];

        if ($payload !== null) {
            $args['body'] = wp_json_encode($payload);
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            throw new RuntimeException($response->get_error_message());
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);

        if ($status < 200 || $status >= 300 || !is_array($body)) {
            $message = is_array($body) && !empty($body['error']) ? (string) $body['error'] : 'heggsvision API returned an invalid response.';
            throw new RuntimeException($message);
        }

        return $body;
    }
}

function heggsvision_amount_to_minor($amount, string $currency): int
{
    $zero_decimal = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    $factor = in_array(strtoupper($currency), $zero_decimal, true) ? 1 : 100;
    return (int) round((float) $amount * $factor);
}
