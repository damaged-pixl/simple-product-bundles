=== Product Bundles ===
Contributors: (add your wordpress.org username before submitting)
Tags: woocommerce, bundles, product bundles, product bundles discount, cross-sell
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell existing products together as one bundle: fixed or automatic pricing (contents minus a bundle discount), contents shown on the product page, availability enforced at every step, contents stock reduced on order.

== Description ==

A free, self-contained alternative to the paid WooCommerce Product Bundles extension. One file, no licence keys, no upsells.

A bundle is a normal simple product with the **Bundle** tab ticked, so every existing integration (feeds, page builders, snippets, import/export) keeps working unchanged.

= What you get =

* **Fixed or automatic pricing** — set your own price, or let it calculate the combined contents price minus a bundle discount percentage (shown as a struck-through comparison).
* **Contents on the product page** — an "In this bundle" box with thumbnail, name, quantity and per-item prices.
* **Availability follows the contents** — out of stock, under-stocked, removed or unpriced components disable the bundle everywhere: product page, add-to-cart by URL, and a cart/checkout re-check removes stale bundles with a clear notice.
* **Cart and order transparency** — the bundle contents are listed under the line item in the cart, on the order, in customer emails and on invoices.
* **Stock sync** — when WooCommerce stock management is on, selling a bundle reduces each component's stock; cancelling restores it.
* **Safe by design** — only products you explicitly tick as bundles are affected; a kill switch option makes the plugin inert instantly; deactivating never leaves a sellable wrong price.

= Not included (vs the paid extension) =

Configurable quantities, optional items and pick-and-mix, per-slot variation choice, shipping weight assembly, "frequently bought with" cross-sells, cart re-editing, and the Analytics bundles report.

== Installation ==

1. Upload the zip in **wp-admin → Plugins → Add New → Upload Plugin**, or copy the `simple-product-bundles/` folder into `wp-content/plugins/`.
2. Activate **Product Bundles**.
3. Edit any simple product, open the **Bundle** tab, tick **Bundle product**, add contents, publish.

Requires WooCommerce and PHP 8.0+.

== Frequently Asked Questions ==

= Does it work with variable products as bundle contents? =

Yes — a variable product can be a component; the bundle prices from its currently assigned price. The bundle itself is always a simple product.

= What happens if I deactivate the plugin? =

Fixed-price bundles behave as normal products. Automatic-price bundles become non-purchasable (empty price) — never purchasable at a wrong price.

= Does it slow my store down? =

No. Every hook returns early for products that are not bundles, and the bundle status is evaluated once per request per bundle.

== Changelog ==

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.0 =
* Initial release.
