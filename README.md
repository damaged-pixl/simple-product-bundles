# Product Bundles

A free, self-contained alternative to the paid WooCommerce Product Bundles
extension. GPL-2.0-or-later. Main file: `simple-product-bundles.php`, plus
vanilla JS/CSS in `assets/`.

## What it does

Sell existing shop products together as one package. The bundle is a product of
its own type (**Product Bundle**) with its own **Bundle** tab; the customer adds
the whole bundle as a single cart line, contents are shown on the product page,
in the cart and on the order, and availability follows the contents.

## Requirements

WooCommerce (classic or block checkout) and PHP 8.0+.

## Installation

**Download:** grab `simple-product-bundles.zip` from the
[latest release](../../releases/latest) — CI builds it from the tagged source.

Upload the zip in **wp-admin → Plugins → Add New → Upload Plugin**, or copy the
`simple-product-bundles/` folder into `wp-content/plugins/` and activate.

## How to create a bundle (wp-admin)

1. **Products → Add New** (or edit an existing product).
2. Fill in the normal fields: name, image, description, categories.
3. In the **Product Data** panel, choose **Product Bundle** in the
   **Product Type** dropdown (top right of the panel).
4. Open the **Bundle** tab and add the contents with **+ Add another product**.
5. Choose **Pricing**:
   - **Fixed price** — set the price yourself in the *General* tab (Regular/Sale
     price), exactly like any normal product. Recommended for anything Google
     Shopping feeds, and for "pick N for £X" style mix bundles.
   - **Automatic** — leave the price fields empty; the price is the combined
     contents price minus the **bundle discount**. The discount can be a
     **percentage** (e.g. 10 = the customer pays 90%) or a **fixed amount** off
     (e.g. 5 = £5 off). The product page shows the combined price struck
     through next to the bundle price.
6. Choose **How customers build it**:
   - **Fixed bundle** — everyone gets exactly the list. Tick **Optional** on a
     row to let customers untick that product (the price follows the contents
     in automatic pricing).
   - **Mix and match** — customers choose their own combination on the product
     page within a **minimum/maximum** item count. Each row's "How many"
     becomes the most a customer may take of that product (the column heading
     changes to "Max each").
7. Optionally tick **Do not apply shop coupon discounts to this bundle** —
   percentage, fixed-amount and product coupons then leave this line alone.
8. **Publish.**

## Variable products as contents

Variable products can be components. On the product page each variable
component shows its **variation attribute selectors inline**; picking an option
resolves the exact variation, updates that line's price and stock, and
recalculates the bundle total and savings immediately. The variation actually
chosen is stored with the cart item, charged, validated and reduced from stock.

## Live pricing on the product page

`assets/frontend.js` (vanilla, debounced) keeps the **bundle total** and the
**exact saving** ("Worth £x / You save £y") up to date as quantities, optional
ticks and variation choices change, keeps the headline price in step, and
**disables Add to Cart with a plain-English message** when a required product
is out of stock or the mix limits are not met. The server re-validates every
choice on submission, so the JS is a courtesy, never the authority.

## It reads as one product

The bundle's identity is presented as a single purchasable unit, not a list of
separately added items:

- A **Bundle** tag sits above the price, so the headline price reads as the
  bundle's price.
- The contents box is framed as included contents — "Add this bundle to your
  basket once and everything listed here is included." — with each product a
  link for reference only. Child product pages are untouched: they keep their
  own full prices and never show a bundle discount.
- The buy button says **Add bundle to basket**, and a **Bundle £x · You save £y**
  line sits right beside it inside the form.
- The success notice reads **"The bundle … has been added to your basket."**
- In the cart, checkout, order records, customer emails and the admin order
  screen the bundle is one line: the container product's name, with the
  contents and the exact saving shown underneath as clearly subordinate
  line-item meta.

## Behaviour (verified in production)

- The product page shows an **In this bundle** box: thumbnail, name, quantity
  or controls, per-item stock, each item's price (automatic mode), then the
  live total and savings.
- If any required content is out of stock, not enough in stock, removed, a
  component has no price in automatic mode, or a mix selection breaks the
  min/max rules, the bundle shows **Out of stock: …** / **Pricing unavailable**,
  the Add to cart button disappears (or is disabled live), adding it by URL is
  refused with a clear error, and a bundle already in the cart is removed with
  a notice at cart/checkout.
- Cart and checkout (classic **and** block checkout) show **Bundle contents**
  plus a **Bundle saving** line under the bundle; the order line item carries
  the same visible meta for customer emails, invoices and the admin order
  screen, plus a hidden machine-readable selection used for stock.
- If WooCommerce stock management is switched on (WooCommerce → Settings →
  Products → Inventory), selling a bundle reduces each component's (or chosen
  variation's) stock when the order is paid/processing/completed and puts it
  back when the order is cancelled/failed — the same guards and idempotency
  as core's own `wc_reduce_stock_levels()`. With stock management off this is
  inert, exactly like normal products.
- Bundles cannot contain other bundles (blocked on save, skipped with a
  notice).
- Coupon exclusion is per-bundle and only affects the bundle's own line.

## Not included (vs the paid extension)

Assembled-vs-unassembled shipping weights, per-slot variation choice from a
pool, cart re-editing of contents, bundle-sells ("frequently bought with"),
and the Analytics → Bundles report. The bundle is one line item in the cart
(not a parent + child lines).

## Safety

- Only products of the Product Bundle type (or products still carrying the
  bundle flag) are affected; every other product is untouched — all hooks
  return early.
- Kill switch: set the option `spb_bundle_disabled` to truthy (or use the
  checkbox in WooCommerce → Bundle Settings) and the plugin goes completely
  inert on the next request (no file deletion needed).
- Products that were flagged as bundles before this version are migrated to
  the Product Bundle type automatically on load, and the flag is still honoured
  as a fallback, so nothing breaks mid-upgrade.
- Deactivating the plugin is safe: fixed-price bundles behave as normal
  products; automatic-price bundles simply become non-purchasable (empty
  price) — never purchasable at a wrong price.

## Support and donations

Free to use, no licence keys, no upsells. If it saved you the cost of a paid
extension, a donation of £10–20 is welcome — the donation link is being set up
and will land here shortly.

Bugs and feature requests: GitHub issues.

## Credits

Built by **Bradley McLennan**.

## Traps learned (do not regress)

- **Woolentor's abandoned-cart module multiplies `get_price()` by qty and
  fatals on an empty string.** The `woocommerce_product_get_price` filter in
  this plugin returns the live computed price for automatic bundles — removing
  it reintroduces a 500 on add-to-cart. It never returns an empty string for a
  bundle in view context; a price already set for the cart is returned
  untouched so a customer's contents selection is what gets charged.
- WooCommerce's `woocommerce_product_is_in_stock` filter returning false is
  what makes core's own cart/checkout validation block broken bundles — do not
  add a second, competing checkout blocker.
- The custom product type needs `show_if_product_bundle` on the Bundle and
  Inventory tabs (core hides `show_if_simple` tabs for any other type), the
  `product_type_selector` filter for the dropdown, the `woocommerce_product_class`
  filter for the class, and a `woocommerce_product_bundle_add_to_cart` handler
  that renders core's simple add-to-cart template — without it the product page
  has no buy button at all.
- The WooCommerce REST API on some hosts silently drops `manage_stock` /
  `stock_quantity` on product writes (200 but unchanged). Stock must be set
  from wp-admin (classic save) or `WC_Product::save()` — not wc/v3.

## License

GPL-2.0-or-later — see [LICENSE](LICENSE).
