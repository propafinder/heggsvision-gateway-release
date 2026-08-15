<?php

if (!defined('ABSPATH')) {
    exit;
}

class WC_Gateway_Heggsvision extends WC_Payment_Gateway
{
    public function __construct()
    {
        $this->id = 'heggsvision';
        $this->method_title = 'heggsvision';
        $this->method_description = 'Accept payments through heggsvision.';
        $this->has_fields = false;
        $this->supports = ['products'];
        $this->init_form_fields();
        $this->init_settings();

        $this->title = $this->get_option('title', 'heggsvision');
        $this->description = $this->get_option('description', 'Pay securely with heggsvision.');
        $this->enabled = $this->get_option('enabled', 'no');
        $order_button_text = trim((string) $this->get_option('order_button_text', ''));
        $this->order_button_text = $order_button_text !== ''
            ? $order_button_text
            : __('Pay with heggsvision', 'heggsvision-gateway');

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('template_redirect', [$this, 'handle_browser_return']);
        add_action('admin_post_heggsvision_withdrawal_request', [$this, 'handle_withdrawal_request']);
    }

    public function init_form_fields(): void
    {
        $this->form_fields = [
            'enabled' => [
                'title' => 'Enable',
                'type' => 'checkbox',
                'label' => 'Enable heggsvision gateway',
                'default' => 'no',
            ],
            'title' => [
                'title' => 'Checkout title',
                'type' => 'text',
                'default' => 'heggsvision',
            ],
            'description' => [
                'title' => 'Checkout description',
                'type' => 'textarea',
                'default' => 'Pay securely with heggsvision.',
            ],
            'order_button_text' => [
                'title' => 'Order button text',
                'type' => 'text',
                'default' => 'Pay with heggsvision',
                'description' => 'Text shown on the WooCommerce place-order button when this payment method is selected.',
                'desc_tip' => true,
            ],
            'api_base_url' => [
                'title' => 'heggsvision API endpoint',
                'type' => 'text',
                'default' => 'https://heggsvision.uk/api/v1/feed',
                'description' => 'Payment order endpoint supplied by heggsvision.',
            ],
            'api_key' => [
                'title' => 'Merchant API key',
                'type' => 'password',
                'default' => '',
            ],
            'webhook_secret' => [
                'title' => 'Webhook signing secret',
                'type' => 'password',
                'default' => '',
                'description' => 'Used to verify heggsvision browser returns and server webhooks.',
            ],
            'debug_log' => [
                'title' => 'Debug log',
                'type' => 'checkbox',
                'label' => 'Enable WooCommerce logging',
                'default' => 'no',
            ],
            'withdrawal' => [
                'title' => 'Withdraw',
                'type' => 'withdrawal',
            ],
        ];
    }

    public function process_payment($order_id): array
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            throw new RuntimeException('Order not found.');
        }

        try {
            if ((float) $order->get_total() <= 0) {
                wc_add_notice(__('Order total must be greater than zero.', 'heggsvision-gateway'), 'error');
                return ['result' => 'failure'];
            }

            $client = new Heggsvision_API_Client(
                (string) $this->get_option('api_base_url'),
                (string) $this->get_option('api_key')
            );
            $payment = $client->create_payment_order($order);

            $payment_url = esc_url_raw((string) $payment['payment_url']);
            if (!$this->is_trusted_payment_url($payment_url)) {
                Heggsvision_Logger::error('Untrusted payment redirect received.', ['order_id' => $order_id, 'payment_url' => $payment_url]);
                wc_add_notice(__('Payment error: untrusted redirect.', 'heggsvision-gateway'), 'error');
                return ['result' => 'failure'];
            }

            $order->update_meta_data('_heggsvision_platform_order_id', sanitize_text_field($payment['platform_order_id']));
            $order->update_status('on-hold', 'Waiting for heggsvision payment confirmation.');
            $order->save();
            Heggsvision_Logger::info('Order redirected to heggsvision checkout.', [
                'order_id' => $order_id,
                'platform_order_id' => sanitize_text_field($payment['platform_order_id']),
            ]);

            return [
                'result' => 'success',
                'redirect' => $payment_url,
            ];
        } catch (Throwable $exception) {
            wc_add_notice(__('Unable to start heggsvision payment. Please try again.', 'heggsvision-gateway'), 'error');
            $order->add_order_note('heggsvision payment creation failed: ' . $exception->getMessage());
            Heggsvision_Logger::error('Payment creation failed.', ['order_id' => $order_id, 'error' => $exception->getMessage()]);
            return ['result' => 'failure'];
        }
    }

    public function handle_withdrawal_request(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Permission denied.', 'heggsvision-gateway'));
        }

        check_admin_referer('heggsvision_withdrawal_request');
        $wallet_address = sanitize_text_field(wp_unslash($_POST['wallet_address'] ?? ''));

        try {
            $client = new Heggsvision_API_Client(
                (string) $this->get_option('api_base_url'),
                (string) $this->get_option('api_key')
            );
            $client->request_withdrawal($wallet_address);
            // The cached status now reflects a stale "no open request" state.
            delete_transient(self::WITHDRAWAL_STATUS_TRANSIENT);
            WC_Admin_Settings::add_message(__('heggsvision withdrawal request sent to platform admin.', 'heggsvision-gateway'));
        } catch (Throwable $exception) {
            WC_Admin_Settings::add_error(sprintf(
                /* translators: %s: API error message */
                __('Unable to request withdrawal: %s', 'heggsvision-gateway'),
                $exception->getMessage()
            ));
        }

        wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=heggsvision'));
        exit;
    }

    private const WITHDRAWAL_STATUS_TRANSIENT = 'heggsvision_withdrawal_status';

    /**
     * The settings screen renders this field on every load and on every save.
     * Calling the platform inline meant a slow or unreachable API blocked the
     * whole WooCommerce payments page for up to the 30s request timeout, so the
     * result is cached briefly and refreshed after a withdrawal is requested.
     */
    private function withdrawal_status(): array
    {
        if ((string) $this->get_option('api_key') === '') {
            return ['status' => null, 'error' => ''];
        }

        $cached = get_transient(self::WITHDRAWAL_STATUS_TRANSIENT);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $client = new Heggsvision_API_Client(
                (string) $this->get_option('api_base_url'),
                (string) $this->get_option('api_key')
            );
            $result = ['status' => $client->get_withdrawal_status(), 'error' => ''];
        } catch (Throwable $exception) {
            $result = ['status' => null, 'error' => $exception->getMessage()];
        }

        set_transient(self::WITHDRAWAL_STATUS_TRANSIENT, $result, 5 * MINUTE_IN_SECONDS);

        return $result;
    }

    public function generate_withdrawal_html($key, $data): string
    {
        $resolved = $this->withdrawal_status();
        $status = $resolved['status'];
        $error = (string) $resolved['error'];

        $eligible = is_array($status) && !empty($status['eligible']);
        $currency = is_array($status) && !empty($status['currency']) ? (string) $status['currency'] : get_woocommerce_currency();
        $paid_minor = is_array($status) ? (int) ($status['paid_amount_minor'] ?? 0) : 0;
        $threshold_minor = is_array($status) ? (int) ($status['threshold_minor'] ?? 2000000) : 2000000;
        $latest = is_array($status) && isset($status['latest_request']) && is_array($status['latest_request']) ? $status['latest_request'] : null;

        $progress = sprintf(
            '%s / %s',
            wp_strip_all_tags(wc_price($paid_minor / 100, ['currency' => $currency])),
            wp_strip_all_tags(wc_price($threshold_minor / 100, ['currency' => $currency]))
        );
        $nonce = wp_create_nonce('heggsvision_withdrawal_request');

        ob_start();
        ?>
        <tr valign="top">
            <th scope="row" class="titledesc"><?php echo esc_html($data['title'] ?? 'Withdraw'); ?></th>
            <td class="forminp">
                <?php if ($error !== '') : ?>
                    <p style="margin-top:0;color:#b32d2e;"><?php echo esc_html($error); ?></p>
                <?php else : ?>
                    <p style="margin-top:0;">
                        <strong><?php echo $eligible ? esc_html__('Available', 'heggsvision-gateway') : esc_html__('Locked', 'heggsvision-gateway'); ?></strong>
                        <span class="description"><?php echo esc_html($progress); ?></span>
                    </p>
                    <?php if ($latest) : ?>
                        <p class="description">
                            <?php esc_html_e('Latest request:', 'heggsvision-gateway'); ?>
                            <code><?php echo esc_html((string) ($latest['status'] ?? 'pending')); ?></code>
                            <code><?php echo esc_html((string) ($latest['wallet_address_masked'] ?? '')); ?></code>
                        </p>
                    <?php endif; ?>
                <?php endif; ?>

                <p style="margin:0;">
                    <button type="button" class="button <?php echo $eligible ? 'button-primary' : ''; ?>" id="heggsvision-withdrawal-toggle" <?php disabled(!$eligible); ?>
                        data-action="<?php echo esc_url(admin_url('admin-post.php')); ?>"
                        data-nonce="<?php echo esc_attr($nonce); ?>">
                        <?php esc_html_e('Withdraw', 'heggsvision-gateway'); ?>
                    </button>
                    <span id="heggsvision-wallet-row" style="display:none;margin-left:8px;">
                        <input type="text" class="regular-text" id="heggsvision-wallet-address" name="wallet_address" placeholder="<?php esc_attr_e('Wallet address', 'heggsvision-gateway'); ?>" autocomplete="off" <?php disabled(!$eligible); ?> />
                        <button type="button" class="button button-primary" id="heggsvision-withdrawal-submit" <?php disabled(!$eligible); ?>>
                            <?php esc_html_e('Send', 'heggsvision-gateway'); ?>
                        </button>
                    </span>
                </p>
                <script>
                (function(){
                    var toggle = document.getElementById('heggsvision-withdrawal-toggle');
                    var row = document.getElementById('heggsvision-wallet-row');
                    var submit = document.getElementById('heggsvision-withdrawal-submit');
                    var input = document.getElementById('heggsvision-wallet-address');
                    if (!toggle || !row) return;
                    toggle.addEventListener('click', function(){ row.style.display = row.style.display === 'none' ? 'inline-block' : 'none'; });
                    if (!submit || !input) return;
                    submit.addEventListener('click', function(){
                        var form = document.createElement('form');
                        form.method = 'post';
                        form.action = toggle.getAttribute('data-action');
                        [
                            ['action', 'heggsvision_withdrawal_request'],
                            ['_wpnonce', toggle.getAttribute('data-nonce')],
                            ['wallet_address', input.value]
                        ].forEach(function(pair){
                            var field = document.createElement('input');
                            field.type = 'hidden';
                            field.name = pair[0];
                            field.value = pair[1] || '';
                            form.appendChild(field);
                        });
                        document.body.appendChild(form);
                        form.submit();
                    });
                })();
                </script>
            </td>
        </tr>
        <?php
        return ob_get_clean();
    }

    public function handle_browser_return(): void
    {
        if (empty($_GET['heggsvision_return']) || empty($_GET['order_id']) || empty($_GET['status']) || empty($_GET['platform_order_id']) || empty($_GET['signature'])) {
            return;
        }

        $order_id = absint($_GET['order_id']);
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        if ($order->get_payment_method() !== $this->id) {
            Heggsvision_Logger::error('Browser return rejected: payment method mismatch.', ['order_id' => $order_id]);
            return;
        }

        $params = [
            'heggsvision_return' => '1',
            'order_id' => (string) $order_id,
            'status' => sanitize_text_field(wp_unslash($_GET['status'])),
            'platform_order_id' => sanitize_text_field(wp_unslash($_GET['platform_order_id'])),
        ];

        if (!Heggsvision_Signature::verify_return($params, sanitize_text_field(wp_unslash($_GET['signature'])), (string) $this->get_option('webhook_secret'))) {
            $order->add_order_note('heggsvision browser return rejected: invalid signature.');
            Heggsvision_Logger::error('Browser return rejected: invalid signature.', ['order_id' => $order_id]);
            return;
        }

        $known_platform_order_id = (string) $order->get_meta('_heggsvision_platform_order_id');
        if ($known_platform_order_id === '' || !hash_equals($known_platform_order_id, $params['platform_order_id'])) {
            $order->add_order_note('heggsvision browser return rejected: platform order mismatch.');
            Heggsvision_Logger::error('Browser return rejected: platform order mismatch.', ['order_id' => $order_id]);
            return;
        }

        $status = $params['status'];
        if ($status === 'success') {
            $this->mark_paid($order, 'heggsvision browser return marked payment successful.');
        } elseif ($status === 'failed') {
            $order->update_status('failed', 'heggsvision browser return marked payment failed.');
        } else {
            $order->add_order_note('heggsvision payment pending. Waiting for server webhook.');
        }
    }

    public function mark_paid(WC_Order $order, string $note): void
    {
        if (!in_array($order->get_status(), ['processing', 'completed'], true)) {
            $order->payment_complete((string) $order->get_meta('_heggsvision_platform_order_id'));
            $order->add_order_note($note);
        }
    }

    private function is_trusted_payment_url(string $url): bool
    {
        $host = wp_parse_url($url, PHP_URL_HOST);
        $scheme = wp_parse_url($url, PHP_URL_SCHEME);
        $path = wp_parse_url($url, PHP_URL_PATH);
        if (!$host || strtolower((string) $scheme) !== 'https') {
            return false;
        }

        $allowed = [
            'heggsvision.uk',
            'www.heggsvision.uk',
        ];

        // The platform can route checkout to another approved hostname, in
        // which case a hard-coded list would reject a legitimate redirect and
        // break payments on that store. The API endpoint is set by the store
        // admin in the gateway settings, so its host is a trusted value and is
        // accepted alongside the defaults.
        $api_host = wp_parse_url((string) $this->get_option('api_base_url'), PHP_URL_HOST);
        if (is_string($api_host) && $api_host !== '') {
            $allowed[] = $api_host;
        }

        $allowed = apply_filters('heggsvision_gateway_allowed_payment_hosts', $allowed);

        return is_string($path)
            && preg_match('#^/api/pay/[a-f0-9]{64}/?$#i', $path) === 1
            && in_array(strtolower((string) $host), array_map('strtolower', $allowed), true);
    }
}
