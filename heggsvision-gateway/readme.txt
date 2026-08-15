=== heggsvision Gateway ===
Contributors: heggsvision
Tags: woocommerce, payment-gateway, heggsvision
Requires at least: 6.0
Tested up to: 6.6
Requires PHP: 7.4
Stable tag: 0.1.7
License: GPLv2 or later
WC requires at least: 8.0
WC tested up to: 9.6

Accept payments through heggsvision in your WooCommerce store.

== Description ==

heggsvision Gateway connects WooCommerce checkout to the heggsvision payment orchestration backend.
The store sends orders only to heggsvision. Provider selection and payment routing happen on the heggsvision backend.

== Configuration ==

WooCommerce → Settings → Payments → heggsvision

* API endpoint: https://heggsvision.uk/api/v1/feed
* Merchant API key: issued in the heggsvision admin
* Webhook signing secret: issued in the heggsvision admin
* Webhook URL: https://your-shop.example/wc-api/heggsvision_webhook

== Status flow ==

WooCommerce pending → on-hold → processing/completed or failed.

== Changelog ==

= 0.1.7 =
Makes WordPress "Check again" refresh the GitHub release immediately and reduces the private update cache to 15 minutes.

= 0.1.6 =
Adds a configurable WooCommerce order button label while preserving the existing gateway, order, return, and webhook behaviour.

= 0.1.5 =
Verifies the SHA-256 checksum of a downloaded update against the published SHA256SUMS before installing it.
Honours the "Debug log" setting instead of logging informational messages unconditionally. Errors are still always recorded.
Caches the withdrawal status so the WooCommerce payments settings screen no longer blocks on a platform request.
Accepts the configured API host as a trusted checkout redirect target alongside the built-in hosts.

= 0.1.4 =
Verifies the platform webhook signature before parsing or looking up a WooCommerce order.
Restricts payment redirects to approved heggsvision checkout hosts.

= 0.1.3 =
Adds secure update discovery through the official public heggsvision GitHub release channel.

= 0.1.2 =
Requires exact WooCommerce and heggsvision order matching for signed returns and webhooks.
Supports backend-selected HTTPS checkout domains with single-use payment routes.
Includes refund and chargeback status handling in the packaged plugin.

= 0.1.1 =
Adds WooCommerce compatibility headers and merchant withdrawal request support.

= 0.1.0 =
Initial heggsvision gateway.
