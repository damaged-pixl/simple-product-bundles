# Product Bundles (by Bradley McLennan)

A free, self-contained alternative to the paid WooCommerce Product Bundles
extension. Single file: `simple-product-bundles.php`. GPL-2.0-or-later.

## What it does

Sell existing shop products together as one package. The customer adds the whole
bundle as a single cart item; the contents are shown on the product page, listed
in the cart and on the order, and availability follows the contents.

## Installation

Upload the zip in **wp-admin → Plugins → Add New → Upload Plugin**, or copy the
`simple-product-bundles/` folder into `wp-content/plugins/` and activate. Requires
WooCommerce and PHP 8.0+.

## How to create a bundle (wp-admin)

1. **Products → Add New** (or edit an existing product).
2. Fill in the normal fields: name, image, description, categories.
3. In the **Product Data** panel open the **Bundle** tab.
4. Tick **Bundle product**.
5. Choose **Pricing**:
   - **Fixed price** — set the price yourself in the *General* tab (Regular/Sale
     price), exactly like any normal product. Recommended for anything Google
     Shopping feeds.
   - **Automatic** — leave the price fields empty; the price is calculated as
     the combined contents price minus the **Bundle discount %** (e.g. 10 = the
     customer pays 90% of the combined price). The product page shows the
     combined price struck through next to the bundle price.
6. Under **Bundle contents** press **+ Add product**, search for each product,
   set its quantity. Repeat for every item.
7. **Publish.**

## Behaviour (verified in production)

- The product page shows an **In this bundle** box: thumbnail, name, quantity
  (and each item's price in automatic mode).
- If any content is out of stock, not enough in stock, removed, or a component
  has no price in automatic mode, the bundle shows **Out of stock: …** /
  **Pricing unavailable**, the Add to cart button disappears, adding it by URL
  is refused with a clear error, and a bundle already in the cart is removed
  with a notice at cart/checkout.
- Cart shows a **Bundle contents** line under the bundle; the order line item
  carries the same text (visible in admin, customer emails and invoices).
- If WooCommerce stock management is switched on (WooCommerce → Settings →
  Products → Inventory), selling a bundle reduces the contents' stock and
  cancelling the order puts it back. With stock management off this is inert —
  same as for normal products.
- Bundles cannot contain other bundles (blocked on save, skipped with a notice).

## Not included (vs the paid extension)

Configurable quantities / optional items / pick-and-mix, per-slot variation
choice, assembled-vs-unassembled shipping weights, bundle-sells ("frequently
bought with"), cart re-editing, and the Analytics → Bundles report. The bundle
is one line item in the cart (not a parent + child lines).

## Safety

- Only products explicitly ticked as bundles are affected; every other product
  is untouched (all hooks return early).
- Kill switch: set the option `spb_bundle_disabled` to truthy and the plugin
  goes completely inert on the next request (no file deletion needed).
- Deactivating the plugin is safe: fixed-price bundles behave as normal
  products; automatic-price bundles simply become non-purchasable (empty
  price) — never purchasable at a wrong price.

## Support and donations

Free to use, no licence keys, no upsells. If it saved you the cost of a paid
extension, a donation of £10–20 is welcome — the donation link is being set
up and will land here shortly.

Bugs and feature requests: GitHub issues.

## Credits

Built by **Bradley McLennan**.

## Traps learned (do not regress)

- **Woolentor's abandoned-cart module multiplies `get_price()` by qty and
  fatals on an empty string.** The `woocommerce_product_get_price` filter in
  this plugin returns the live computed price for automatic bundles — removing
  it reintroduces a 500 on add-to-cart.
- WooCommerce's `woocommerce_product_is_in_stock` filter returning false is
  what makes core's own cart/checkout validation block broken bundles — do not
  add a second, competing checkout blocker.
- The WooCommerce REST API on some hosts silently drops `manage_stock` /
  `stock_quantity` on product writes (200 but unchanged). Stock must be set
  from wp-admin (classic save) or `WC_Product::save()` — not wc/v3.

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
