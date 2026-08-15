# heggsvision Gateway for WooCommerce

Official release channel for the heggsvision WooCommerce payment gateway.

## Installation

1. Download `heggsvision-gateway.zip` from the latest GitHub release.
2. In WordPress, open **Plugins > Add Plugin > Upload Plugin**.
3. Upload the ZIP and activate the gateway.
4. Configure the merchant credentials in **WooCommerce > Settings > Payments > heggsvision**.

Version 0.1.3 introduces the built-in release updater. Stores running an older version must install 0.1.3 manually once; later releases will appear in the standard WordPress plugin updater.

From 0.1.5 the updater verifies the SHA-256 checksum of the downloaded package against the `SHA256SUMS` asset published with each release and refuses to install a package that does not match.

Version 0.1.6 adds a configurable **Order button text** field under **WooCommerce > Settings > Payments > heggsvision**.
Version 0.1.7 makes WordPress' **Check again** action bypass the plugin's private release cache.

No payment-provider credentials or platform secrets are included in this repository.
