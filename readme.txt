=== Product Bundles ===
Contributors: (add your wordpress.org username before submitting)
Tags: woocommerce, bundles, product bundles, product bundles discount, cross-sell
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 8.0
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell existing products together as one bundle: dedicated Product Bundle type, fixed / optional / mix-and-match contents, variable-product components with inline choices, fixed or calculated pricing (percentage or amount off), contents availability enforced at every step, contents stock reduced on order, coupon exclusion.

== Description ==

A free, self-contained alternative to the paid WooCommerce Product Bundles extension. No licence keys, no upsells.

A bundle is a product of the dedicated **Product Bundle** type with its own Bundle tab, so the standard integrations (feeds, page builders, snippets, import/export) keep working. Products that were flagged as bundles before this version are migrated to the new type automatically.

= What you get =

* **Three ways to build it** - a fixed bundle everyone gets exactly, optional products customers can untick, or a mix-and-match bundle with minimum/maximum item limits the customer chooses within.
* **Variable products as contents** - inline variation selectors on the product page; the chosen variation is priced, validated and reduced from stock.
* **Fixed or automatic pricing** - set your own price, or calculate the combined contents price minus a discount that can be a percentage or a fixed amount off (shown as a struck-through comparison).
* **Live totals and exact savings** - the product page recalculates the total and "you save" figure as quantities, ticks and variations change, and blocks Add to Cart the moment a required product is out of stock.
* **Availability follows the contents** - out of stock, under-stocked, removed or unpriced components disable the bundle everywhere: product page, add-to-cart by URL, and a cart/checkout re-check removes stale bundles with a clear notice.
* **Cart and order transparency** - contents and savings are listed under the line item in the cart (classic and block checkout), on the order, in customer emails and on invoices.
* **Stock sync** - when WooCommerce stock management is on, selling a bundle reduces each component's stock (idempotent, restorable on cancellation), same guards as core.
* **Coupon control** - a per-bundle toggle to exclude the bundle from coupon discounts.
* **Safe by design** - only Product Bundle products are affected; a kill switch option makes the plugin inert instantly; deactivating never leaves a sellable wrong price.

= Not included (vs the paid extension) =

Shipping weight assembly, per-slot variation choice from a pool, cart re-editing of contents, "frequently bought with" cross-sells, and the Analytics bundles report. The bundle is one line item in the cart (not a parent + child lines).

== Installation ==

1. Upload the zip in **wp-admin → Plugins → Add New → Upload Plugin**, or copy the `simple-product-bundles/` folder into `wp-content/plugins/`.
2. Activate **Product Bundles**.
3. Edit any product, choose **Product Bundle** in the Product Type dropdown, open the Bundle tab, add contents, publish.

Requires WooCommerce and PHP 8.0+.

== Frequently Asked Questions ==

= Does it work with variable products as bundle contents? =

Yes - pick a variable product as a component and customers get its variation selectors inline on the bundle page; the chosen variation drives price, stock validation and stock reduction.

= Does it work with the block checkout? =

Yes. Bundle contents and savings render in the cart through the Store API, and the order line meta is written through the same WooCommerce checkout hooks for both classic and block checkout.

= What happens if I deactivate the plugin? =

Fixed-price bundles behave as normal products. Automatic-price bundles become non-purchasable (empty price) - never purchasable at a wrong price.

= Does it slow my store down? =

No. Every hook returns early for products that are not bundles, the bundle status is evaluated once per request per bundle, and the storefront CSS/JS is only enqueued on bundle product pages.

== Changelog ==

= 1.2.1 =
* No save needed to start building: the Bundle panel now renders its full builder for every product, and choosing Product Bundle in the Product Type dropdown opens the Bundle tab straight away.
* The direction of a save is recorded by a hidden field the panel renders for real bundles, so a routine edit of any other product can never delete bundle data.

= 1.2.0 =
* Dedicated Product Bundle product type with automatic migration of previously flagged products.
* Optional (checkbox) contents and mix-and-match bundles with minimum/maximum quantity rules.
* Variable products as components with inline variation selectors, live variation pricing and stock checks.
* Percentage OR fixed-amount bundle discounts.
* Debounced frontend JS: live bundle total, exact savings, real-time Add to Cart blocking, choices mirrored into the add-to-cart form.
* Bundle identity: tag above the price, "included contents" framing, "Add bundle to basket" button, total + saving beside the button, and a success notice that names the bundle.
* Structured cart/checkout/order item meta (contents + saving) for classic and block checkout, emails and admin.
* Per-bundle toggle to exclude the bundle from coupon discounts.
* HPOS (custom_order_tables) compatibility declared.
* Admin JS/CSS moved to versioned assets/ files; admin capability for the health endpoint tightened to manage_woocommerce.

= 1.1.0 =
* Settings page (defaults, display options, kill switch), WooCommerce > Bundles list, live "Ready to sell?" health panel with "Show me what to fix", per-item price/stock columns and totals, discount presets.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.0 =
* New Product Bundle type, optional and mix-and-match contents, variable components, live pricing. Existing bundles are converted automatically; no action needed.

== Credits ==

Built by Bradley McLennan &lt;hello@bmclennan.com&gt;.
