<?php
/**
 * Plugin Name:       Product Bundles
 * Description:       Sell existing products together as one bundle: dedicated Product Bundle type, fixed / optional / mix-and-match contents, variable-product components with inline choices, fixed or calculated pricing (percentage or amount off), contents availability enforced at every step, contents stock reduced on order, coupon exclusion. Free, self-contained alternative to the paid WooCommerce Product Bundles extension.
 * Version:           1.2.1
 * Author:            Bradley McLennan
 * Author URI:        mailto:hello@bmclennan.com
 * License:           GPL-2.0-or-later
 * Requires PHP:      8.0
 * Text Domain:       simple-product-bundles
 *
 * @package ProductBundles
 *
 * Design notes (verified against WooCommerce source, do not "simplify" the hooks):
 * - A bundle is a product of the dedicated "Product Bundle" type
 *   (WC_Product_ProductBundle, a subclass of WC_Product_Simple). Products that
 *   were flagged with post meta _spb_bundle=yes as plain simples are migrated
 *   to the new type on load (spb_maybe_migrate_product_types) and are ALSO
 *   still recognised by spb_is_bundle() while they carry the flag, so nothing
 *   breaks if the type is ever switched back.
 * - The custom type still resolves to WooCommerce's own CPT data store: the
 *   factory asks for "product-product_bundle" and WC_Data_Store falls back one
 *   level to "product". No data-store registration is needed.
 * - woocommerce_product_bundle_add_to_cart renders core's own simple
 *   add-to-cart template, so the standard form/quantity/button flow is used.
 * - woocommerce_product_is_in_stock returning false for a broken bundle makes
 *   CORE's own WC_Cart::check_cart_item_stock() block cart + checkout with an
 *   error notice - no custom checkout blocking is needed or wanted.
 * - woocommerce_add_to_cart_validation gives the friendly add-time message and
 *   re-validates the customer's actual contents selection server-side.
 * - Prices: fixed mode uses the stored product price untouched. Auto mode
 *   computes sum(component prices x qty) minus the bundle discount (percent or
 *   fixed amount) in woocommerce_before_calculate_totals by calling set_price()
 *   on the cart item's product object (the canonical WooCommerce pattern;
 *   WC_Cart_Totals reads $cart_item['data']->get_price() after this action
 *   fires). Prices explicitly set for the cart are never overridden afterwards
 *   - see spb_bundle_get_price().
 * - Nothing here ever writes to a product other than one flagged as a bundle.
 *
 * v1.1.0 - admin ease-of-use release (Settings page, "Ready to sell?" health
 * panel with "Show me what to fix", per-item price/stock columns and totals,
 * discount presets, WooCommerce > Bundles list). All of it is kept in v1.2.0;
 * the evaluation engine (spb_bundle_evaluate) is still shared by the storefront
 * checks and the admin panel, so the panel cannot disagree with the shop.
 *
 * v1.2.0 - production upgrade per the architect brief:
 *   - custom Product Bundle product type + activation migration;
 *   - fixed / optional (checkbox) / mix-and-match (min-max) contents;
 *   - variable products as components with inline variation selectors;
 *   - percentage OR fixed-amount discounts with debounced live pricing and
 *     exact savings on the product page (assets/frontend.js);
 *   - structured cart/checkout/order item meta (classic + block checkout) and
 *   - a per-bundle "exclude from coupon discounts" toggle;
 *   - HPOS (custom_order_tables) compatibility declared;
 *   - admin JS/CSS moved to versioned assets/ files.
 *
 * v1.2.1 - the bundle builder no longer needs a save first:
 *   - the Bundle panel renders its full builder for EVERY product instead of
 *     a "save the product first" hint, so choosing "Product Bundle" in the
 *     Product Type dropdown shows the contents table immediately;
 *   - admin JS opens the Bundle tab as soon as the type becomes
 *     product_bundle (WooCommerce triggers woocommerce-product-type-change);
 *   - the save direction is now recorded by a hidden spb_was_bundle field the
 *     panel renders for real bundles, so a routine edit of any other product
 *     can never delete bundle data (previously the presence of the structure
 *     field in POST did that job, which only worked because the builder was
 *     hidden from non-bundles).
 */

defined( 'ABSPATH' ) || exit;

define( 'SPB_VERSION', '1.2.1' );
define( 'SPB_PLUGIN_FILE', __FILE__ );
define( 'SPB_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/* ==========================================================================
 * Registered at file scope: these must exist before WooCommerce resolves any
 * product, including during the plugins_loaded window.
 * ========================================================================== */

/**
 * Declare compatibility with WooCommerce's High-Performance Order Storage
 * (custom_order_tables). The plugin never touches order postmeta directly -
 * all order data goes through the CRUD API - so full compatibility is true.
 * Must be registered before WooCommerce fires this action on plugins_loaded.
 */
add_action( 'before_woocommerce_init', 'spb_declare_compatibility' );

function spb_declare_compatibility() {
	if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SPB_PLUGIN_FILE, true );
	}
}

/**
 * Add "Product Bundle" to the Product Type dropdown (filter name verified in
 * wc_get_product_types()).
 */
add_filter( 'product_type_selector', 'spb_add_product_type_option' );

function spb_add_product_type_option( $types ) {
	if ( ! is_array( $types ) ) {
		$types = array();
	}
	$types['product_bundle'] = __( 'Product Bundle', 'simple-product-bundles' );
	return $types;
}

/**
 * Map the product_bundle type term to our class. The class is defined lazily
 * because WC_Product_Simple is only guaranteed to exist once WooCommerce has
 * loaded; if it somehow is not, the factory falls back to WC_Product_Simple
 * (graceful, never fatal).
 */
add_filter( 'woocommerce_product_class', 'spb_map_product_class', 10, 4 );

function spb_map_product_class( $classname, $product_type, $post_type, $product_id ) {
	if ( 'product_bundle' === $product_type ) {
		spb_define_bundle_class();
		if ( class_exists( 'WC_Product_ProductBundle', false ) ) {
			return 'WC_Product_ProductBundle';
		}
	}
	return $classname;
}

/**
 * Define the product class once. Declared inside a function so the parent
 * class (autoloaded by WooCommerce) only has to exist at the moment the class
 * is first needed.
 */
function spb_define_bundle_class() {
	if ( class_exists( 'WC_Product_ProductBundle', false ) ) {
		return;
	}
	if ( ! class_exists( 'WC_Product_Simple' ) ) {
		return;
	}

	class WC_Product_ProductBundle extends WC_Product_Simple {

		/**
		 * Return the product type.
		 *
		 * @return string
		 */
		public function get_type() {
			return 'product_bundle';
		}
	}
}

/* ==========================================================================
 * Boot
 * ========================================================================== */

/**
 * Boot after every plugin file is included so WooCommerce classes exist
 * regardless of active_plugins ordering.
 *
 * The admin menu is registered BEFORE the kill switch so the switch can always
 * be turned back on from wp-admin (no database access needed).
 */
add_action( 'plugins_loaded', 'spb_bundle_init', 20 );

function spb_bundle_init() {
	if ( is_admin() ) {
		spb_bundle_admin_menu_hooks();
	}
	// Kill switch: update_option( 'spb_bundle_disabled', 1 ) (or the settings
	// page) makes the plugin inert on the next request without deleting any
	// file. Kept because this host has no file-level access for emergency
	// rollback.
	if ( get_option( 'spb_bundle_disabled' ) ) {
		return;
	}
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'spb_bundle_wc_missing_notice' );
		return;
	}
	// The product_type taxonomy is registered by WooCommerce on init
	// (priority 10). Migrating here, at plugins_loaded, would make
	// wp_set_object_terms() fail silently because the taxonomy does not
	// exist yet - so schedule it for init 20 instead, still behind the
	// kill-switch and WooCommerce guards above.
	add_action( 'init', 'spb_maybe_migrate_product_types', 20 );
	spb_bundle_hooks();
}

function spb_bundle_wc_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p><strong>Product Bundles</strong> is inactive because WooCommerce is not available.</p></div>';
}

/* ==========================================================================
 * Activation migration: flagged simple products -> Product Bundle type
 * ========================================================================== */

/**
 * Convert every product still flagged with _spb_bundle=yes whose product type
 * term is not product_bundle. Idempotent, gated by an option stamped with the
 * plugin version, and re-run automatically after a plugin upgrade.
 *
 * Runs on init (priority 20) - after WooCommerce registers the product_type
 * taxonomy at init 10 - because wp_set_object_terms() silently returns false
 * for an unregistered taxonomy. The version stamp is written only after every
 * flagged product verifiably carries the product_bundle slug, so a failed run
 * retries on the next load instead of marking itself done forever.
 *
 * The flag meta itself is never touched, so the storefront keeps working even
 * if this migration has not run yet (spb_is_bundle accepts simple+flag).
 */
function spb_maybe_migrate_product_types() {
	$done = get_option( 'spb_bundle_type_migrated' );
	if ( is_string( $done ) && SPB_VERSION === $done ) {
		return;
	}

	// Belt and braces: never attempt (or stamp) a run without the taxonomy.
	if ( ! taxonomy_exists( 'product_type' ) ) {
		return;
	}

	$ids = get_posts(
		array(
			'post_type'              => 'product',
			'post_status'            => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_term_cache' => false,
			'meta_key'               => '_spb_bundle',
			'meta_value'             => 'yes',
		)
	);

	$all_ok = true;
	foreach ( (array) $ids as $id ) {
		$terms = wp_get_object_terms( $id, 'product_type', array( 'fields' => 'slugs' ) );
		$slug  = ( ! is_wp_error( $terms ) && ! empty( $terms ) ) ? $terms[0] : 'simple';
		if ( 'product_bundle' === $slug ) {
			continue;
		}
		// Replaces the single product_type term; WooCommerce reads it back
		// through WC_Product_Factory::get_product_type().
		wp_set_object_terms( $id, 'product_bundle', 'product_type' );

		// Prove the set stuck: clear the object-term cache and re-read the
		// slug rather than trusting the call's return value.
		clean_object_term_cache( $id, 'product_type' );
		$check = wp_get_object_terms( $id, 'product_type', array( 'fields' => 'slugs' ) );
		if ( is_wp_error( $check ) || empty( $check ) || 'product_bundle' !== $check[0] ) {
			$all_ok = false;
		}
	}

	// Stamp only a fully successful run - a failed set must retry next load.
	if ( $all_ok ) {
		update_option( 'spb_bundle_type_migrated', SPB_VERSION, false );
	}
}

/* ==========================================================================
 * Settings (v1.1.0, extended in v1.2.0)
 * ========================================================================== */

function spb_bundle_setting_defaults() {
	return array(
		'default_mode'          => 'fixed',
		'default_discount'      => 0,
		'default_discount_type' => 'percent',
		'show_contents'         => 'yes',
		'show_item_prices'      => 'yes',
		'warn_unsellable'       => 'yes',
	);
}

function spb_bundle_settings() {
	$stored = get_option( 'spb_bundle_settings', array() );
	if ( ! is_array( $stored ) ) {
		$stored = array();
	}
	return array_merge( spb_bundle_setting_defaults(), $stored );
}

function spb_bundle_setting( $key ) {
	$settings = spb_bundle_settings();
	return isset( $settings[ $key ] ) ? $settings[ $key ] : '';
}

function spb_bundle_is_disabled() {
	return (bool) get_option( 'spb_bundle_disabled' );
}

/* ==========================================================================
 * Meta readers
 * ========================================================================== */

function spb_bundle_flag_raw( $post_id ) {
	return 'yes' === get_post_meta( $post_id, '_spb_bundle', true );
}

/**
 * Normalise a raw items list (POST array or JSON string) into
 * array<int,array{id:int,qty:int,optional:bool}> keyed merge, so a product
 * picked twice is merged rather than duplicated. Shared by the save handler,
 * the admin health panel and the AJAX endpoint so all three see the same
 * bundle.
 */
function spb_bundle_normalise_items( $raw ) {
	if ( is_string( $raw ) && '' !== $raw ) {
		$decoded = json_decode( $raw, true );
		if ( is_array( $decoded ) ) {
			$raw = $decoded;
		}
	}
	if ( ! is_array( $raw ) ) {
		return array();
	}
	$merged = array();
	foreach ( $raw as $row ) {
		if ( ! is_array( $row ) ) {
			continue;
		}
		$id       = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
		$qty      = isset( $row['qty'] ) ? max( 1, (int) $row['qty'] ) : 1;
		$optional = ! empty( $row['optional'] );
		if ( $id <= 0 ) {
			continue;
		}
		if ( ! isset( $merged[ $id ] ) ) {
			$merged[ $id ] = array(
				'qty'      => 0,
				'optional' => $optional,
			);
		}
		$merged[ $id ]['qty']      += $qty;
		$merged[ $id ]['optional'] = $merged[ $id ]['optional'] && $optional;
	}
	$items = array();
	foreach ( $merged as $id => $m ) {
		$items[] = array(
			'id'       => (int) $id,
			'qty'      => (int) $m['qty'],
			'optional' => (bool) $m['optional'],
		);
	}
	return $items;
}

function spb_bundle_items( $post_id ) {
	$raw   = get_post_meta( $post_id, '_spb_bundle_items', true );
	$items = spb_bundle_normalise_items( $raw );
	// Preserve stored order.
	if ( is_array( $raw ) ) {
		$by_id = array();
		foreach ( $items as $it ) {
			$by_id[ $it['id'] ] = $it;
		}
		$ordered = array();
		foreach ( $raw as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && isset( $by_id[ absint( $row['id'] ) ] ) ) {
				$ordered[] = $by_id[ absint( $row['id'] ) ];
				unset( $by_id[ absint( $row['id'] ) ] );
			}
		}
		foreach ( $by_id as $it ) {
			$ordered[] = $it;
		}
		if ( $ordered ) {
			return $ordered;
		}
	}
	return $items;
}

function spb_bundle_mode( $post_id ) {
	$mode = get_post_meta( $post_id, '_spb_bundle_mode', true );
	return in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';
}

function spb_bundle_discount( $post_id ) {
	$discount = (float) get_post_meta( $post_id, '_spb_bundle_discount', true );
	return max( 0.0, $discount );
}

/**
 * 'percent' (0-100 of the summed price) or 'amount' (a straight amount off).
 */
function spb_bundle_discount_type( $post_id ) {
	$type = get_post_meta( $post_id, '_spb_bundle_discount_type', true );
	return in_array( $type, array( 'percent', 'amount' ), true ) ? $type : 'percent';
}

/**
 * 'fixed' = everyone gets exactly what is listed (items may be optional);
 * 'mix'   = the customer builds their own within min/max quantity limits.
 */
function spb_bundle_structure( $post_id ) {
	$structure = get_post_meta( $post_id, '_spb_bundle_structure', true );
	return in_array( $structure, array( 'fixed', 'mix' ), true ) ? $structure : 'fixed';
}

function spb_bundle_min_qty( $post_id ) {
	$min = (int) get_post_meta( $post_id, '_spb_bundle_min_qty', true );
	return max( 1, $min > 0 ? $min : 2 );
}

/**
 * 0 = no maximum (the per-product "How many" limits still apply).
 */
function spb_bundle_max_qty( $post_id ) {
	return max( 0, (int) get_post_meta( $post_id, '_spb_bundle_max_qty', true ) );
}

function spb_bundle_coupon_excluded( $post_id ) {
	return 'yes' === get_post_meta( $post_id, '_spb_bundle_coupon_exclude', true );
}

/**
 * Mix-and-match quantity rules for evaluate(), or null when not a mix bundle.
 */
function spb_bundle_mix_rules( $post_id ) {
	if ( 'mix' !== spb_bundle_structure( $post_id ) ) {
		return null;
	}
	return array(
		'min' => spb_bundle_min_qty( $post_id ),
		'max' => spb_bundle_max_qty( $post_id ),
	);
}

/**
 * Is this product a bundle? Memoised per request - called from several
 * filters on every page load.
 *
 * Two ways in, deliberately: the dedicated product type (primary), and the
 * legacy flag on a plain simple product (safety net for un-migrated or
 * type-reverted products).
 */
function spb_is_bundle( $product ) {
	static $memo = array();
	if ( ! ( $product instanceof WC_Product ) ) {
		return false;
	}
	$id = $product->get_id();
	if ( ! array_key_exists( $id, $memo ) ) {
		$is = ( 'product_bundle' === $product->get_type() );
		if ( ! $is && $product->is_type( 'simple' ) ) {
			$is = spb_bundle_flag_raw( $id );
		}
		$memo[ $id ] = $is;
	}
	return $memo[ $id ];
}

/* ==========================================================================
 * Contents selection: defaults, posted choices, resolved rows
 * ========================================================================== */

/**
 * Find the variation of a variable product matching an attribute map
 * (array of attribute name => chosen slug). Same matching rule as
 * WooCommerce: every attribute value the variation specifies must match, and
 * the customer must have chosen a value for each variation attribute.
 *
 * @return int Variation id, or 0 when nothing matches.
 */
function spb_find_variation( $variable, $attrs ) {
	if ( ! ( $variable instanceof WC_Product ) || ! $variable->is_type( 'variable' ) || ! is_array( $attrs ) || empty( $attrs ) ) {
		return 0;
	}
	foreach ( $variable->get_children() as $child_id ) {
		$variation = wc_get_product( $child_id );
		if ( ! $variation || ! $variation->is_type( 'variation' ) ) {
			continue;
		}
		$matches = true;
		foreach ( $variation->get_variation_attributes() as $name => $value ) {
			if ( '' === $value || null === $value ) {
				continue; // "any" attribute on the variation.
			}
			$chosen = isset( $attrs[ $name ] ) ? (string) $attrs[ $name ] : '';
			if ( '' === $chosen || $chosen !== (string) $value ) {
				$matches = false;
				break;
			}
		}
		if ( $matches ) {
			return (int) $variation->get_id();
		}
	}
	return 0;
}

/**
 * The selection used when the customer has not (yet) chosen anything:
 * fixed bundles take every listed item at its quantity (an optional item is
 * left out when it is out of stock, so it never blocks the default view);
 * mix bundles fill the minimum in listed order, capped per product.
 *
 * Also resolves default variations for variable components.
 *
 * @param array $items      Normalised items.
 * @param string $structure 'fixed' | 'mix'.
 * @param int   $post_id    Bundle id (for the mix minimum).
 * @return array{sel:array<int,int>,var:array<int,int>}
 */
function spb_bundle_default_selection_for( $items, $structure, $post_id = 0 ) {
	$sel = array();
	$var = array();

	if ( ! is_array( $items ) ) {
		$items = array();
	}

	foreach ( $items as $it ) {
		if ( ! is_array( $it ) || empty( $it['id'] ) ) {
			continue;
		}
		$id   = (int) $it['id'];
		$comp = wc_get_product( $id );
		if ( $comp && $comp->is_type( 'variable' ) ) {
			$defaults = $comp->get_default_attributes();
			if ( ! empty( $defaults ) ) {
				$vid = spb_find_variation( $comp, $defaults );
				if ( $vid ) {
					$var[ $id ] = $vid;
				}
			}
		}
	}

	if ( 'mix' === $structure ) {
		$need = $post_id ? spb_bundle_min_qty( $post_id ) : 2;
		$need = max( 1, (int) $need );
		foreach ( $items as $it ) {
			if ( ! is_array( $it ) || empty( $it['id'] ) ) {
				continue;
			}
			$id  = (int) $it['id'];
			$cap = isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
			$take = min( $cap, max( 0, $need ) );
			$sel[ $id ] = $take;
			$need      -= $take;
		}
		foreach ( $items as $it ) {
			if ( is_array( $it ) && ! empty( $it['id'] ) && ! isset( $sel[ (int) $it['id'] ] ) ) {
				$sel[ (int) $it['id'] ] = 0;
			}
		}
	} else {
		foreach ( $items as $it ) {
			if ( ! is_array( $it ) || empty( $it['id'] ) ) {
				continue;
			}
			$id  = (int) $it['id'];
			$qty = isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
			if ( ! empty( $it['optional'] ) ) {
				$comp = wc_get_product( $id );
				if ( ! $comp || ! $comp->is_in_stock() ) {
					$qty = 0;
				}
			}
			$sel[ $id ] = $qty;
		}
	}

	return array(
		'sel' => $sel,
		'var' => $var,
	);
}

/**
 * Memoised default selection for a bundle product (storefront default view).
 */
function spb_bundle_default_selection( $product ) {
	static $cache = array();
	$id = (int) $product->get_id();
	if ( ! isset( $cache[ $id ] ) ) {
		$cache[ $id ] = spb_bundle_default_selection_for(
			spb_bundle_items( $id ),
			spb_bundle_structure( $id ),
			$id
		);
	}
	return $cache[ $id ];
}

/**
 * Turn stored items + a selection into the effective bill of materials:
 * rows with a positive quantity, each carrying the variation actually chosen.
 * Required quantities cannot be lowered by the client; optional items are
 * included only when selected; mix quantities are capped at the per-product
 * limit. Invalid variation ids fall back to the parent product.
 *
 * @param array $items     Normalised items.
 * @param string $structure 'fixed' | 'mix'.
 * @param array $selection array{sel:array,var:array}.
 * @return array<int,array{id:int,qty:int,optional:bool,variation_id:int}>
 */
function spb_bundle_rows( $items, $structure, $selection ) {
	$rows = array();
	$sel  = ( is_array( $selection ) && isset( $selection['sel'] ) && is_array( $selection['sel'] ) ) ? $selection['sel'] : array();
	$var  = ( is_array( $selection ) && isset( $selection['var'] ) && is_array( $selection['var'] ) ) ? $selection['var'] : array();

	if ( ! is_array( $items ) ) {
		return $rows;
	}

	foreach ( $items as $it ) {
		if ( ! is_array( $it ) || empty( $it['id'] ) ) {
			continue;
		}
		$id       = (int) $it['id'];
		$listed   = isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
		$optional = ! empty( $it['optional'] );

		if ( 'mix' === $structure ) {
			$qty = isset( $sel[ $id ] ) ? max( 0, (int) $sel[ $id ] ) : 0;
			$qty = min( $qty, $listed );
		} elseif ( $optional ) {
			$qty = isset( $sel[ $id ] ) ? max( 0, (int) $sel[ $id ] ) : 0;
		} else {
			$qty = $listed; // required quantities are not client-adjustable
		}

		if ( $qty <= 0 ) {
			continue;
		}

		$vid = isset( $var[ $id ] ) ? absint( $var[ $id ] ) : 0;
		if ( $vid > 0 ) {
			$variation = wc_get_product( $vid );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || (int) $variation->get_parent_id() !== $id ) {
				$vid = 0;
			}
		}

		$rows[] = array(
			'id'          => $id,
			'qty'         => $qty,
			'optional'    => $optional,
			'variation_id' => $vid,
		);
	}

	return $rows;
}

function spb_bundle_rows_from_selection( $product, $selection ) {
	$id = (int) $product->get_id();
	return spb_bundle_rows(
		spb_bundle_items( $id ),
		spb_bundle_structure( $id ),
		is_array( $selection ) ? $selection : array()
	);
}

/**
 * Rows for the default (no customer choice yet) view - what the product page,
 * feeds and get_price() see.
 */
function spb_bundle_display_rows( $product ) {
	$id = (int) $product->get_id();
	return spb_bundle_rows(
		spb_bundle_items( $id ),
		spb_bundle_structure( $id ),
		spb_bundle_default_selection( $product )
	);
}

/**
 * Resolve the customer's submitted choices (or the defaults when nothing was
 * submitted - no JavaScript, add-to-cart by URL, Store API).
 *
 * Sentinels: spb_mix_present / spb_opt_present are only sent by the frontend
 * mirror script, so "absent" reliably means "no choice was made" and the
 * defaults apply. spb_var entries override the default variation per item.
 *
 * @param WC_Product $product Bundle product.
 * @param array      $post    Request data ($_POST).
 * @return array{sel:array<int,int>,var:array<int,int>,provided:bool}
 */
function spb_bundle_posted_selection( $product, $post ) {
	$structure      = spb_bundle_structure( $product->get_id() );
	$items          = spb_bundle_items( $product->get_id() );
	$defaults       = spb_bundle_default_selection( $product );
	$sel            = $defaults['sel'];
	$var            = $defaults['var'];
	$selection_done = false;

	if ( isset( $post['spb_var'] ) && is_array( $post['spb_var'] ) ) {
		foreach ( (array) wp_unslash( $post['spb_var'] ) as $id => $vid ) {
			$id  = absint( $id );
			$vid = absint( $vid );
			if ( $id > 0 && $vid > 0 ) {
				$var[ $id ] = $vid;
			}
		}
	}

	if ( 'mix' === $structure && isset( $post['spb_mix_present'] ) ) {
		$selection_done = true;
		$raw            = ( isset( $post['spb_mix'] ) && is_array( $post['spb_mix'] ) ) ? wp_unslash( $post['spb_mix'] ) : array();
		foreach ( $items as $it ) {
			if ( ! is_array( $it ) || empty( $it['id'] ) ) {
				continue;
			}
			$id    = (int) $it['id'];
			$cap   = isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
			$value = isset( $raw[ $id ] ) ? (int) $raw[ $id ] : 0;
			$sel[ $id ] = max( 0, min( $cap, $value ) );
		}
	} elseif ( 'fixed' === $structure && isset( $post['spb_opt_present'] ) ) {
		$selection_done = true;
		$raw            = ( isset( $post['spb_opt'] ) && is_array( $post['spb_opt'] ) ) ? wp_unslash( $post['spb_opt'] ) : array();
		foreach ( $items as $it ) {
			if ( ! is_array( $it ) || empty( $it['id'] ) ) {
				continue;
			}
			$id = (int) $it['id'];
			if ( ! empty( $it['optional'] ) ) {
				$sel[ $id ] = isset( $raw[ $id ] ) ? ( isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1 ) : 0;
			} else {
				$sel[ $id ] = isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
			}
		}
	}

	return array(
		'sel'      => $sel,
		'var'      => $var,
		'provided' => $selection_done,
	);
}

/* ==========================================================================
 * Status - the single source of truth for availability + pricing
 * ========================================================================== */

/**
 * Evaluate a resolved list of rows.
 *
 * This is the ONE evaluation used by the storefront (via spb_bundle_status and
 * the add-to-cart validation) and by the admin "Ready to sell?" panel, so the
 * panel can never promise something the shop will not do.
 *
 * @param array      $items          Resolved rows (positive quantities only).
 * @param int        $bundle_qty     How many bundles the customer wants.
 * @param int        $context_post_id Product id of the bundle (self-reference check).
 * @param bool       $with_lines     Also return per-item detail (admin display).
 * @param array|null $mix            Mix rules array(min,max) or null.
 * @return array{ok:bool,priced:bool,sum:float,empty:bool,missing:array,reasons:array,lines:array}
 */
function spb_bundle_evaluate( $items, $bundle_qty = 1, $context_post_id = 0, $with_lines = false, $mix = null ) {
	$bundle_qty = max( 1, (int) $bundle_qty );
	$mix_min    = ( is_array( $mix ) && isset( $mix['min'] ) ) ? max( 1, (int) $mix['min'] ) : 0;
	$mix_max    = ( is_array( $mix ) && isset( $mix['max'] ) ) ? max( 0, (int) $mix['max'] ) : 0;

	$state = array(
		'ok'      => false,
		'priced'  => false,
		'sum'     => 0.0,
		'empty'   => false,
		'missing' => array(),
		'reasons' => array(),
		'lines'   => array(),
	);

	if ( empty( $items ) ) {
		$state['empty'] = true;
		if ( $mix ) {
			$state['reasons'][] = sprintf(
				/* translators: %d: minimum number of items */
				__( 'Choose at least %d item(s) for this bundle.', 'simple-product-bundles' ),
				$mix_min
			);
		} else {
			$state['reasons'][] = __( 'This bundle has no products in it yet.', 'simple-product-bundles' );
		}
		return $state;
	}

	$ok     = true;
	$priced = true;
	$sum    = 0.0;
	$units  = 0;

	foreach ( $items as $it ) {
		$parent_id    = isset( $it['id'] ) ? (int) $it['id'] : 0;
		$qty          = isset( $it['qty'] ) ? (int) $it['qty'] : 0;
		$variation_id = isset( $it['variation_id'] ) ? (int) $it['variation_id'] : 0;

		if ( $parent_id <= 0 || $qty <= 0 ) {
			continue;
		}

		$need   = $qty * $bundle_qty;
		$units += $qty;

		$line = $with_lines ? array(
			'id'          => $parent_id,
			'qty'         => $qty,
			'name'        => '',
			'price_html'  => '',
			'stock_state' => '',
			'stock_text'  => '',
			'line'        => 0.0,
		) : null;

		// A bundle cannot contain itself.
		if ( $context_post_id && $parent_id === (int) $context_post_id ) {
			$ok     = false;
			$priced = false;
			$state['reasons'][] = __( 'A bundle cannot contain itself.', 'simple-product-bundles' );
			if ( $with_lines ) {
				$line['name']        = __( '(this product)', 'simple-product-bundles' );
				$line['stock_state'] = 'bad';
				$line['stock_text']  = __( 'Remove it', 'simple-product-bundles' );
				$state['lines'][]    = $line;
			}
			continue;
		}

		$parent = wc_get_product( $parent_id );

		if ( ! $parent || 'trash' === $parent->get_status() ) {
			$ok     = false;
			$priced = false; // cannot price a bundle with a missing component.
			$state['missing'][] = __( 'a removed product', 'simple-product-bundles' );
			if ( $with_lines ) {
				$line['name']        = __( '(product no longer exists)', 'simple-product-bundles' );
				$line['stock_state'] = 'bad';
				$line['stock_text']  = __( 'Removed', 'simple-product-bundles' );
				$state['lines'][]    = $line;
			}
			continue;
		}

		// Bundles may not contain bundles (also blocked at save time).
		if ( spb_is_bundle( $parent ) ) {
			$ok     = false;
			$priced = false;
			$state['reasons'][] = sprintf(
				/* translators: %s: product name */
				__( 'Bundle contains "%s", which is itself a bundle.', 'simple-product-bundles' ),
				$parent->get_name()
			);
			if ( $with_lines ) {
				$line['name']        = $parent->get_name();
				$line['stock_state'] = 'bad';
				$line['stock_text']  = __( 'Is a bundle', 'simple-product-bundles' );
				$state['lines'][]    = $line;
			}
			continue;
		}

		// The component actually sold: the chosen variation when there is one.
		$comp = $parent;
		if ( $variation_id > 0 ) {
			$variation = wc_get_product( $variation_id );
			if ( $variation && $variation->is_type( 'variation' ) && (int) $variation->get_parent_id() === $parent_id ) {
				$comp = $variation;
			}
		}

		// Stock is evaluated independently of price: an out-of-stock component
		// must not remove its own price from the displayed bundle total.
		$stock_state = 'in';
		$stock_text  = __( 'In stock', 'simple-product-bundles' );

		if ( ! $comp->is_in_stock() ) {
			$ok                = false;
			$state['missing'][] = $comp->get_name();
			$stock_state       = 'out';
			$stock_text        = __( 'Out of stock', 'simple-product-bundles' );
		} elseif ( ! $comp->has_enough_stock( $need ) ) {
			$ok                = false;
			$state['missing'][] = sprintf(
				/* translators: 1: product name 2: quantity needed */
				__( '%1$s (only %2$d in stock)', 'simple-product-bundles' ),
				$comp->get_name(),
				(int) $comp->get_stock_quantity()
			);
			$stock_state       = 'low';
			$stock_text        = sprintf(
				/* translators: %d: quantity in stock */
				__( 'Only %d left', 'simple-product-bundles' ),
				(int) $comp->get_stock_quantity()
			);
		} elseif ( $comp->managing_stock() && null !== $comp->get_stock_quantity() ) {
			$stock_text = sprintf(
				/* translators: %d: quantity in stock */
				__( '%d in stock', 'simple-product-bundles' ),
				(int) $comp->get_stock_quantity()
			);
		}

		$price = $comp->get_price();
		if ( '' === $price || null === $price ) {
			$priced = false;
		} else {
			$sum += (float) $price * $qty;
		}

		if ( $with_lines ) {
			$line['name']        = $comp->get_name();
			$line['price_html']  = $comp->get_price_html();
			$line['stock_state'] = $stock_state;
			$line['stock_text']  = $stock_text;
			$line['line']        = ( '' === $price || null === $price ) ? 0.0 : (float) $price * $qty;
			$state['lines'][]    = $line;
		}
	}

	// Mix-and-match quantity rules (counted per bundle, before the cart
	// multiplier - the customer picks one bundle's worth of contents).
	if ( $mix ) {
		if ( $units < $mix_min ) {
			$ok = false;
			$state['reasons'][] = sprintf(
				/* translators: %d: minimum number of items */
				__( 'Choose at least %d item(s) for this bundle.', 'simple-product-bundles' ),
				$mix_min
			);
		} elseif ( $mix_max > 0 && $units > $mix_max ) {
			$ok = false;
			$state['reasons'][] = sprintf(
				/* translators: %d: maximum number of items */
				__( 'Choose no more than %d item(s) for this bundle.', 'simple-product-bundles' ),
				$mix_max
			);
		}
	}

	$state['ok']     = $ok;
	$state['priced'] = $priced;
	$state['sum']    = $sum;

	return $state;
}

/**
 * Evaluate a bundle product from its stored meta with the default selection
 * (storefront path: product page, feeds, is_in_stock, price).
 *
 * @param WC_Product $product    Bundle product.
 * @param int        $bundle_qty How many bundles.
 * @return array{ok:bool,priced:bool,sum:float,empty:bool,missing:array,reasons:array,lines:array}
 */
function spb_bundle_status( $product, $bundle_qty = 1 ) {
	static $cache = array();

	$bundle_qty = max( 1, (int) $bundle_qty );
	$cache_key  = $product->get_id() . '|' . $bundle_qty;
	if ( isset( $cache[ $cache_key ] ) ) {
		return $cache[ $cache_key ];
	}

	$state = spb_bundle_evaluate(
		spb_bundle_display_rows( $product ),
		$bundle_qty,
		$product->get_id(),
		false,
		spb_bundle_mix_rules( $product->get_id() )
	);

	return $cache[ $cache_key ] = $state;
}

/**
 * Apply the bundle discount to a summed price.
 *
 * @param float  $sum     Combined contents price.
 * @param float  $discount Discount value.
 * @param string $type    'percent' | 'amount'.
 * @return float
 */
function spb_bundle_apply_discount( $sum, $discount, $type ) {
	$sum      = max( 0.0, (float) $sum );
	$discount = max( 0.0, (float) $discount );
	if ( 'amount' === $type ) {
		return max( 0.0, $sum - $discount );
	}
	$discount = min( 100.0, $discount );
	return $sum * ( 1 - ( $discount / 100 ) );
}

/**
 * Final per-bundle price in auto mode from the default selection (raw, tax
 * context matches components).
 *
 * @return float|null Null when any component has no price.
 */
function spb_bundle_final_price( $product ) {
	return spb_bundle_price_for_selection( $product, null );
}

/**
 * Final per-bundle price in auto mode for an explicit selection (null =
 * default selection). Returns null when the contents cannot be priced.
 *
 * @return float|null
 */
function spb_bundle_price_for_selection( $product, $selection = null ) {
	// The default-selection path goes through the memoised status cache -
	// get_price() can be called dozens of times per request (feeds, loops,
	// related products) and must not re-evaluate each time.
	$st = ( null === $selection )
		? spb_bundle_status( $product )
		: spb_bundle_evaluate(
			spb_bundle_rows_from_selection( $product, $selection ),
			1,
			$product->get_id(),
			false,
			spb_bundle_mix_rules( $product->get_id() )
		);
	if ( ! $st['priced'] ) {
		return null;
	}
	return spb_bundle_apply_discount(
		$st['sum'],
		spb_bundle_discount( $product->get_id() ),
		spb_bundle_discount_type( $product->get_id() )
	);
}

/**
 * How much the customer saves with this selection versus buying the contents
 * separately (0 when it cannot be computed or there is no saving).
 *
 * @param float
 */
function spb_bundle_saving( $product, $selection = null ) {
	$st = ( null === $selection )
		? spb_bundle_status( $product )
		: spb_bundle_evaluate(
			spb_bundle_rows_from_selection( $product, $selection ),
			1,
			$product->get_id(),
			false,
			spb_bundle_mix_rules( $product->get_id() )
		);
	if ( ! $st['priced'] ) {
		return 0.0;
	}
	$worth = $st['sum'];
	if ( 'auto' === spb_bundle_mode( $product->get_id() ) ) {
		$paid = spb_bundle_apply_discount(
			$worth,
			spb_bundle_discount( $product->get_id() ),
			spb_bundle_discount_type( $product->get_id() )
		);
	} else {
		$price = $product->get_price();
		$paid  = ( '' === $price || null === $price ) ? $worth : (float) $price;
	}
	return max( 0.0, $worth - $paid );
}

/**
 * Human-readable failure text for notices.
 */
function spb_bundle_error_text( $product, $st ) {
	$bits = array();
	if ( ! empty( $st['missing'] ) ) {
		$bits[] = sprintf(
			/* translators: %s: comma-separated product names */
			__( 'out of stock: %s', 'simple-product-bundles' ),
			spb_bundle_join_limited( $st['missing'] )
		);
	}
	foreach ( $st['reasons'] as $reason ) {
		$bits[] = $reason;
	}
	if ( empty( $bits ) ) {
		$bits[] = __( 'the contents are not available right now.', 'simple-product-bundles' );
	}
	return sprintf(
		/* translators: 1: bundle name 2: reasons */
		__( 'Sorry, "%1$s" cannot be added to your cart: %2$s', 'simple-product-bundles' ),
		$product->get_name(),
		implode( ' ', $bits )
	);
}

function spb_bundle_join_limited( $names, $limit = 3 ) {
	$names = array_values( array_unique( $names ) );
	if ( count( $names ) <= $limit ) {
		return implode( ', ', $names );
	}
	$head = array_slice( $names, 0, $limit );
	return sprintf(
		/* translators: 1: names 2: count of remaining */
		__( '%1$s and %2$d more', 'simple-product-bundles' ),
		implode( ', ', $head ),
		count( $names ) - $limit
	);
}

/* ==========================================================================
 * Admin health - the plain-English "can customers buy this?" answer
 * ========================================================================== */

/**
 * Plain-text price for messages that are escaped again on display.
 * wc_price() emits HTML entities (&pound;); esc_html() would turn those into
 * &amp;pound; and the admin would read the literal entity, so decode back to
 * a real currency character here.
 *
 * @param float $amount Price amount.
 * @return string
 */
function spb_price_text( $amount ) {
	return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
}

/**
 * Build the admin health report for a bundle as it currently stands in the
 * edit form (so staff see problems BEFORE saving).
 *
 * @param int        $post_id       Product id (0 for a brand new product).
 * @param array      $items         Normalised items.
 * @param string      $mode          'fixed' | 'auto'.
 * @param float      $discount      Discount value.
 * @param array|null $form_price    array('regular'=>?string,'sale'=>?string) from the form, or null to read the saved product.
 * @param string      $structure     'fixed' | 'mix'.
 * @param int        $min           Mix minimum.
 * @param int        $max           Mix maximum (0 = unlimited).
 * @param string      $discount_type 'percent' | 'amount'.
 * @return array{sellable:bool,checks:array,preview:array,items:array,sum:float,discount:float,final:float,saving:float}
 */
function spb_bundle_health( $post_id, $items, $mode, $discount, $form_price = null, $structure = 'fixed', $min = 2, $max = 0, $discount_type = 'percent' ) {
	$mode          = in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';
	$structure     = in_array( $structure, array( 'fixed', 'mix' ), true ) ? $structure : 'fixed';
	$discount_type = in_array( $discount_type, array( 'percent', 'amount' ), true ) ? $discount_type : 'percent';
	$min           = max( 1, (int) $min );
	$max           = max( 0, (int) $max );
	$discount      = (float) $discount;
	$discount      = ( 'amount' === $discount_type ) ? max( 0.0, $discount ) : max( 0.0, min( 100.0, $discount ) );

	// Evaluate every listed item at its full quantity, so the per-item table
	// shows a line for each row (including optional ones a customer could
	// untick), while variable components use their default variation.
	$defaults = spb_bundle_default_selection_for( $items, $structure, $post_id );
	$sel      = array();
	foreach ( (array) $items as $it ) {
		if ( is_array( $it ) && ! empty( $it['id'] ) ) {
			$sel[ (int) $it['id'] ] = isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
		}
	}
	$rows = spb_bundle_rows( $items, $structure, array( 'sel' => $sel, 'var' => $defaults['var'] ) );
	$st   = spb_bundle_evaluate( $rows, 1, $post_id, true, null );

	$ok   = $st['ok'];
	$bad  = array();
	$warn = array();
	$good = array();

	// 1. Contents.
	if ( $st['empty'] ) {
		$bad[] = __( 'No products in the bundle yet. Use "+ Add another product" below.', 'simple-product-bundles' );
	} else {
		$good[] = sprintf(
			/* translators: %d: number of products */
			_n( '%d product in the bundle', '%d products in the bundle', count( $items ), 'simple-product-bundles' ),
			count( $items )
		);
		if ( count( $items ) < 2 ) {
			$warn[] = __( 'Only one product in the list. A bundle usually has two or more.', 'simple-product-bundles' );
		}
	}

	// 2. Structural problems (removed product, nested bundle, self).
	foreach ( $st['reasons'] as $reason ) {
		if ( $st['empty'] ) {
			continue; // already reported above.
		}
		$bad[] = $reason;
	}

	// 3. Stock.
	if ( ! empty( $st['missing'] ) ) {
		$bad[] = sprintf(
			/* translators: %s: product names */
			__( 'Out of stock: %s', 'simple-product-bundles' ),
			spb_bundle_join_limited( $st['missing'] )
		);
	}

	// 4. Structure: optional items and mix-and-match quantity rules.
	$optional_count = 0;
	$caps           = 0;
	foreach ( (array) $items as $it ) {
		if ( ! is_array( $it ) || empty( $it['id'] ) ) {
			continue;
		}
		$caps += isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
		if ( ! empty( $it['optional'] ) ) {
			$optional_count++;
		}
	}

	if ( 'mix' === $structure && ! $st['empty'] ) {
		if ( $min > $caps ) {
			$bad[] = sprintf(
				/* translators: 1: minimum 2: the most that can be picked in total */
				__( 'The minimum is %1$d item(s) but customers can only pick %2$d in total. Lower the minimum or raise the "How many" limits.', 'simple-product-bundles' ),
				$min,
				$caps
			);
		}
		if ( $max > 0 && $max < $min ) {
			$bad[] = sprintf(
				/* translators: 1: maximum 2: minimum */
				__( 'The maximum (%1$d) is lower than the minimum (%2$d).', 'simple-product-bundles' ),
				$max,
				$min
			);
		}
		if ( $min <= $caps && ! ( $max > 0 && $max < $min ) ) {
			$good[] = ( $max > 0 )
				? sprintf(
					/* translators: 1: minimum 2: maximum */
					__( 'Customers build their own mix: at least %1$d item(s), at most %2$d.', 'simple-product-bundles' ),
					$min,
					$max
				)
				: sprintf(
					/* translators: %d: minimum */
					__( 'Customers build their own mix: at least %d item(s), no maximum.', 'simple-product-bundles' ),
					$min
				);
		}
	}

	if ( 'fixed' === $structure && $optional_count > 0 ) {
		if ( 'fixed' === $mode ) {
			$warn[] = __( 'Optional products are ticked by default, but the price you set does not change when a customer unticks one. Use automatic pricing if the price should follow the contents.', 'simple-product-bundles' );
		} else {
			$good[] = sprintf(
				/* translators: %d: number of optional products */
				_n( '%d optional product customers can untick.', '%d optional products customers can untick.', $optional_count, 'simple-product-bundles' ),
				$optional_count
			);
		}
	}

	// 5. Price.
	$regular = null;
	$sale    = null;
	if ( 'fixed' === $mode ) {
		if ( is_array( $form_price ) && isset( $form_price['regular'] ) && '' !== $form_price['regular'] && null !== $form_price['regular'] ) {
			$regular = (float) $form_price['regular'];
			$sale    = ( isset( $form_price['sale'] ) && '' !== $form_price['sale'] && null !== $form_price['sale'] ) ? (float) $form_price['sale'] : null;
		} elseif ( $post_id ) {
			$prod = wc_get_product( $post_id );
			if ( $prod ) {
				$rp = $prod->get_regular_price();
				if ( '' !== $rp && null !== $rp ) {
					$regular = (float) $rp;
					$sp      = $prod->get_sale_price();
					$sale    = ( '' !== $sp && null !== $sp ) ? (float) $sp : null;
				}
			}
		}
	}

	$final   = 0.0;
	$sum     = (float) $st['sum'];
	$saving  = 0.0;
	$preview = array();

	if ( 'auto' === $mode ) {
		if ( ! $st['priced'] ) {
			$bad[] = __( 'One of the products has no price set, so the bundle cannot be priced.', 'simple-product-bundles' );
		} else {
			$final  = spb_bundle_apply_discount( $sum, $discount, $discount_type );
			$saving = $sum - $final;
			if ( 'amount' === $discount_type ) {
				$good[] = sprintf(
					/* translators: 1: combined price 2: discount amount */
					__( 'The products add up to %1$s, minus a %2$s bundle discount.', 'simple-product-bundles' ),
					spb_price_text( $sum ),
					spb_price_text( $discount )
				);
			} else {
				$good[] = sprintf(
					/* translators: 1: combined price 2: discount percent */
					__( 'The products add up to %1$s, minus a %2$s%% bundle discount.', 'simple-product-bundles' ),
					spb_price_text( $sum ),
					wc_format_localized_decimal( $discount )
				);
			}
			$preview = array(
				'kind'      => 'auto',
				'sum'       => $sum,
				'final'     => $final,
				'saving'    => $saving,
				'discount'  => $discount,
				'discount_type' => $discount_type,
			);
		}
	} else {
		if ( null === $regular || $regular <= 0 ) {
			$bad[] = __( 'No price set. Press "Set the price now" below - a bundle cannot be sold without a price.', 'simple-product-bundles' );
		} else {
			$good[] = sprintf(
				/* translators: %s: price */
				__( 'Price set: %s', 'simple-product-bundles' ),
				spb_price_text( $regular )
			);
			$final = ( null !== $sale && $sale > 0 && $sale < $regular ) ? $sale : $regular;
			$preview = array(
				'kind'     => 'fixed',
				'regular'  => $regular,
				'sale'     => ( null !== $sale && $sale > 0 && $sale < $regular ) ? $sale : null,
				'final'    => $final,
				'saving'   => ( null !== $sale && $sale > 0 && $sale < $regular ) ? ( $regular - $sale ) : 0.0,
			);
		}
	}

	$sellable = $ok && empty( $bad );

	return array(
		'sellable' => $sellable,
		'checks'   => array(
			'good' => $good,
			'warn' => $warn,
			'bad'  => $bad,
		),
		'preview'  => $preview,
		'items'    => $st['lines'],
		'sum'      => $sum,
		'discount' => $discount,
		'final'    => $final,
		'saving'   => $saving,
	);
}

/**
 * Render the health report as HTML.
 */
function spb_bundle_health_html( $h, $post_id = 0 ) {
	$sellable = ! empty( $h['sellable'] );
	$css      = $sellable ? 'spb-health-ok' : 'spb-health-bad';

	$out  = '<div class="spb-health ' . esc_attr( $css ) . '" id="spb-bundle-health">';
	$out .= '<p class="spb-health-title">';
	$out .= $sellable
		? '<span class="spb-health-icon">&#10003;</span> ' . esc_html__( 'Ready to sell', 'simple-product-bundles' )
		: '<span class="spb-health-icon">&#10007;</span> ' . esc_html__( 'Customers cannot buy this yet', 'simple-product-bundles' );
	$out .= '</p>';

	$out .= '<ul class="spb-health-list">';
	foreach ( $h['checks']['bad'] as $msg ) {
		$out .= '<li class="spb-c-bad"><span class="spb-health-icon">&#10007;</span> ' . esc_html( $msg ) . '</li>';
	}
	foreach ( $h['checks']['warn'] as $msg ) {
		$out .= '<li class="spb-c-warn"><span class="spb-health-icon">!</span> ' . esc_html( $msg ) . '</li>';
	}
	foreach ( $h['checks']['good'] as $msg ) {
		$out .= '<li class="spb-c-good"><span class="spb-health-icon">&#10003;</span> ' . esc_html( $msg ) . '</li>';
	}
	$out .= '</ul>';

	if ( ! empty( $h['preview'] ) ) {
		$p    = $h['preview'];
		$out .= '<p class="spb-health-preview">';
		if ( 'auto' === $p['kind'] ) {
			$out .= esc_html__( 'What the customer pays:', 'simple-product-bundles' ) . ' ';
			if ( $p['discount'] > 0 && $p['final'] < $p['sum'] ) {
				$out .= wp_kses_post( wc_format_sale_price( wc_price( $p['sum'] ), wc_price( $p['final'] ) ) );
				$out .= ' <span class="spb-health-saving">(' . esc_html__( 'they save', 'simple-product-bundles' ) . ' ' . wp_kses_post( wc_price( $p['saving'] ) ) . ')</span>';
			} else {
				$out .= '<strong>' . wp_kses_post( wc_price( $p['final'] ) ) . '</strong>';
			}
		} else {
			$out .= esc_html__( 'What the customer pays:', 'simple-product-bundles' ) . ' ';
			if ( ! empty( $p['sale'] ) ) {
				$out .= wp_kses_post( wc_format_sale_price( wc_price( $p['regular'] ), wc_price( $p['sale'] ) ) );
			} else {
				$out .= '<strong>' . wp_kses_post( wc_price( $p['final'] ) ) . '</strong>';
			}
		}
		$out .= '</p>';
	}

	$out .= '<p class="spb-health-actions">';
	if ( ! $sellable ) {
		$out .= '<button type="button" class="button button-primary spb-fix-first">' . esc_html__( 'Show me what to fix', 'simple-product-bundles' ) . '</button> ';
	}
	if ( $post_id ) {
		$out .= '<a class="button" href="' . esc_url( get_edit_post_link( $post_id ) ) . '">' . esc_html__( 'Edit', 'simple-product-bundles' ) . '</a> ';
		$out .= '<a class="button" href="' . esc_url( get_permalink( $post_id ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'View on the shop', 'simple-product-bundles' ) . '</a>';
	}
	$out .= '</p>';

	$out .= '</div>';
	return $out;
}

/* ==========================================================================
 * Frontend: price, purchasable, stock, availability
 * ========================================================================== */

/**
 * Auto-mode bundles have no stored price, but third-party code (and core
 * helpers) read get_price() directly and expect a numeric string - Woolentor's
 * abandoned-cart tracker fatally crashed on the empty string ("string * int").
 *
 * Return the live computed price for view context; '0' when it cannot be
 * computed (such a bundle is never purchasable - see spb_bundle_purchasable).
 * A price that has already been set for THIS object during cart calculation
 * (spb_bundle_apply_cart_price recorded it) is returned untouched, so a
 * customer's contents selection is what the cart charges - never the default
 * selection. Edit context is untouched (WC_Data only filters 'view'), so the
 * admin price field stays empty and the stored value never lies.
 */
function spb_bundle_get_price( $price, $product ) {
	if ( ! spb_is_bundle( $product ) || 'auto' !== spb_bundle_mode( $product->get_id() ) ) {
		return $price;
	}

	$oid = spl_object_id( $product );
	if ( isset( $GLOBALS['spb_cart_priced'][ $oid ] )
		&& isset( $GLOBALS['spb_cart_priced'][ $oid ]['id'] )
		&& (int) $GLOBALS['spb_cart_priced'][ $oid ]['id'] === (int) $product->get_id() ) {
		return $GLOBALS['spb_cart_priced'][ $oid ]['price'];
	}

	$final = spb_bundle_final_price( $product );
	return null !== $final ? (string) $final : '0';
}

function spb_bundle_price_html( $price, $product ) {
	if ( ! spb_is_bundle( $product ) || 'auto' !== spb_bundle_mode( $product->get_id() ) ) {
		return $price;
	}

	$st = spb_bundle_status( $product );
	if ( ! $st['priced'] ) {
		// A component has no price: show nothing, availability explains why.
		return '';
	}

	$sum      = $st['sum'];
	$discount = spb_bundle_discount( $product->get_id() );
	$final    = spb_bundle_apply_discount( $sum, $discount, spb_bundle_discount_type( $product->get_id() ) );

	if ( $final < $sum ) {
		$html = wc_format_sale_price(
			wc_get_price_to_display( $product, array( 'price' => $sum ) ),
			wc_get_price_to_display( $product, array( 'price' => $final ) )
		);
	} else {
		$html = wc_price( wc_get_price_to_display( $product, array( 'price' => $final ) ) );
	}

	return $html . $product->get_price_suffix();
}

function spb_bundle_purchasable( $purchasable, $product ) {
	if ( ! spb_is_bundle( $product ) ) {
		return $purchasable;
	}
	$st = spb_bundle_status( $product );
	if ( ! $st['ok'] ) {
		return false;
	}
	if ( 'auto' === spb_bundle_mode( $product->get_id() ) ) {
		return (bool) $st['priced'];
	}
	// Fixed mode keeps core's own rule (price must be set).
	return $purchasable;
}

function spb_bundle_in_stock( $in_stock, $product ) {
	if ( ! spb_is_bundle( $product ) ) {
		return $in_stock;
	}
	// Recursion guard: spb_bundle_status() never calls is_in_stock() on a
	// bundle (nested bundles are skipped), but never risk a stack overflow.
	static $running = false;
	if ( $running ) {
		return $in_stock;
	}
	$running = true;
	$st      = spb_bundle_status( $product );
	$running = false;

	if ( ! $st['ok'] ) {
		return false;
	}
	if ( 'auto' === spb_bundle_mode( $product->get_id() ) && ! $st['priced'] ) {
		// Cannot sell what cannot be priced.
		return false;
	}
	return true;
}

function spb_bundle_availability( $availability, $product ) {
	if ( ! spb_is_bundle( $product ) ) {
		return $availability;
	}

	$st   = spb_bundle_status( $product );
	$mode = spb_bundle_mode( $product->get_id() );

	if ( ! $st['ok'] ) {
		if ( $st['empty'] ) {
			return array(
				'availability' => __( 'Not yet available', 'simple-product-bundles' ),
				'class'        => 'out-of-stock',
			);
		}
		$bits = array();
		if ( ! empty( $st['missing'] ) ) {
			$bits[] = sprintf(
				/* translators: %s: product names */
				__( 'Out of stock: %s', 'simple-product-bundles' ),
				spb_bundle_join_limited( $st['missing'] )
			);
		}
		foreach ( $st['reasons'] as $reason ) {
			$bits[] = $reason;
		}
		return array(
			'availability' => implode( ' ', $bits ),
			'class'        => 'out-of-stock',
		);
	}

	if ( 'auto' === $mode && ! $st['priced'] ) {
		return array(
			'availability' => __( 'Pricing unavailable', 'simple-product-bundles' ),
			'class'        => 'out-of-stock',
		);
	}

	return $availability;
}

/* ==========================================================================
 * Frontend: configuration payload, assets, contents block
 * ========================================================================== */

/**
 * Display price (tax context of the store) for one component, or null.
 *
 * @return float|null
 */
function spb_display_price( $product ) {
	$price = $product->get_price();
	if ( '' === $price || null === $price ) {
		return null;
	}
	return (float) wc_get_price_to_display( $product, array( 'price' => (float) $price ) );
}

/**
 * Stock facts the frontend needs to block Add to Cart in real time.
 */
function spb_stock_info( $product ) {
	$managing = (bool) $product->managing_stock();
	return array(
		'managing'    => $managing,
		'qty'         => $managing ? $product->get_stock_quantity() : null,
		'status'      => $product->get_stock_status(),
		'purchasable' => (bool) $product->is_purchasable(),
	);
}

/**
 * Variation attribute selectors for a variable product: global attributes as
 * taxonomy terms, custom attributes as their raw option strings.
 *
 * @return array<int,array{name:string,label:string,options:array<int,array{value:string,label:string}>}>
 */
function spb_bundle_attribute_options( $variable ) {
	$out = array();
	if ( ! ( $variable instanceof WC_Product ) || ! $variable->is_type( 'variable' ) ) {
		return $out;
	}
	foreach ( $variable->get_attributes() as $name => $attr ) {
		if ( ! ( $attr instanceof WC_Product_Attribute ) || ! $attr->get_variation() ) {
			continue;
		}
		$options = array();
		if ( taxonomy_exists( $name ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $name,
					'hide_empty' => false,
				)
			);
			if ( ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$options[] = array(
						'value' => $term->slug,
						'label' => $term->name,
					);
				}
			}
		} else {
			foreach ( (array) $attr->get_options() as $opt ) {
				$opt = (string) $opt;
				if ( '' === $opt ) {
					continue;
				}
				$options[] = array(
					'value' => $opt,
					'label' => $opt,
				);
			}
		}
		if ( empty( $options ) ) {
			continue;
		}
		$label = $attr->get_label();
		$out[] = array(
			'name'    => (string) $name,
			'label'   => ( '' !== $label ) ? $label : (string) $name,
			'options' => $options,
		);
	}
	return $out;
}

/**
 * Everything assets/frontend.js needs to recalculate price and stock live.
 * Prices are display prices so the maths matches what the customer sees.
 */
function spb_bundle_frontend_config( $product ) {
	$post_id   = (int) $product->get_id();
	$structure = spb_bundle_structure( $post_id );
	$mode      = spb_bundle_mode( $post_id );
	$items     = spb_bundle_items( $post_id );
	$default   = spb_bundle_default_selection( $product );

	$out_items     = array();
	$has_optional  = false;

	foreach ( $items as $it ) {
		if ( ! is_array( $it ) || empty( $it['id'] ) ) {
			continue;
		}
		$id   = (int) $it['id'];
		$comp = wc_get_product( $id );
		if ( ! $comp ) {
			continue;
		}
		$optional = ! empty( $it['optional'] );
		if ( $optional ) {
			$has_optional = true;
		}

		$item = array(
			'id'       => $id,
			'name'     => $comp->get_name(),
			'qty'      => isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1,
			'optional' => $optional,
			'selected' => isset( $default['sel'][ $id ] ) ? (int) $default['sel'][ $id ] : 0,
			'variable' => $comp->is_type( 'variable' ),
			'price'    => spb_display_price( $comp ),
			'stock'    => spb_stock_info( $comp ),
		);

		if ( $comp->is_type( 'variable' ) ) {
			$item['attributes']         = spb_bundle_attribute_options( $comp );
			$item['defaults']           = $comp->get_default_attributes();
			$item['selectedVariation']  = isset( $default['var'][ $id ] ) ? (int) $default['var'][ $id ] : 0;
			$item['variations']         = array();
			foreach ( $comp->get_children() as $vid ) {
				$variation = wc_get_product( $vid );
				if ( ! $variation || ! $variation->is_type( 'variation' ) || 'publish' !== $variation->get_status() ) {
					continue;
				}
				$item['variations'][] = array(
					'id'    => (int) $variation->get_id(),
					'attrs' => $variation->get_variation_attributes(),
					'price' => spb_display_price( $variation ),
					'stock' => spb_stock_info( $variation ),
				);
				if ( count( $item['variations'] ) >= 200 ) {
					break;
				}
			}
		}

		$out_items[] = $item;
	}

	$fixed_price = null;
	if ( 'fixed' === $mode ) {
		$price = $product->get_price();
		if ( '' !== $price && null !== $price && (float) $price > 0 ) {
			$fixed_price = (float) $price;
		}
	}

	return array(
		'productId'      => $post_id,
		'structure'     => $structure,
		'mode'          => $mode,
		'min'           => spb_bundle_min_qty( $post_id ),
		'max'           => spb_bundle_max_qty( $post_id ),
		'discountType'  => spb_bundle_discount_type( $post_id ),
		'discountValue' => spb_bundle_discount( $post_id ),
		'fixedPrice'    => $fixed_price,
		'hasOptional'   => $has_optional,
		'currency'      => array(
			// get_woocommerce_currency_symbol() returns an HTML entity
			// (&pound; / &#36; / &euro;). The frontend prints these values as
			// plain text, so decode to a real currency character here - see
			// the money() guard in assets/frontend.js.
			'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
			'position' => get_option( 'woocommerce_currency_pos' ),
			'decimals' => wc_get_price_decimals(),
			'decimal'  => wc_get_price_decimal_separator(),
			'thousand' => wc_get_price_thousand_separator(),
		),
		'items'         => $out_items,
		'i18n'          => array(
			'total'         => __( 'Bundle total', 'simple-product-bundles' ),
			'worth'         => __( 'Worth %s', 'simple-product-bundles' ),
			'save'          => __( 'You save %s', 'simple-product-bundles' ),
			'chooseAtLeast' => __( 'Choose at least %d item(s).', 'simple-product-bundles' ),
			'chooseMore'    => __( 'Choose %d more.', 'simple-product-bundles' ),
			'chooseBetween' => __( 'Choose between %1$d and %2$d items.', 'simple-product-bundles' ),
			'chooseOptions' => __( 'Choose the options for %s.', 'simple-product-bundles' ),
			'outOfStock'    => __( 'Out of stock', 'simple-product-bundles' ),
		),
	);
}

/**
 * Enqueue the storefront CSS/JS on bundle product pages only. The config is
 * printed as inline JSON immediately before the script (wp_add_inline_script,
 * so it is never mistaken for a localized scalar-only payload).
 */
function spb_frontend_assets() {
	if ( ! is_singular( 'product' ) || ! function_exists( 'wc_get_product' ) ) {
		return;
	}
	$product = wc_get_product( get_queried_object_id() );
	if ( ! $product || ! spb_is_bundle( $product ) ) {
		return;
	}

	wp_enqueue_style( 'spb-frontend', SPB_PLUGIN_URL . 'assets/frontend.css', array(), SPB_VERSION );
	wp_enqueue_script( 'spb-frontend', SPB_PLUGIN_URL . 'assets/frontend.js', array(), SPB_VERSION, true );
	wp_add_inline_script(
		'spb-frontend',
		'var spbBundle = ' . wp_json_encode( spb_bundle_frontend_config( $product ) ) . ';',
		'before'
	);
}

/**
 * The "In this bundle" block on the single product page (between excerpt and
 * add-to-cart). Contains the interactive controls; assets/frontend.js mirrors
 * them into the add-to-cart form on submit (WooCommerce's own add-to-cart
 * carries no nonce - every value is re-validated server-side regardless).
 */
function spb_bundle_render_contents() {
	if ( is_admin() ) {
		return;
	}
	if ( 'yes' !== spb_bundle_setting( 'show_contents' ) ) {
		return;
	}
	global $product;
	if ( ! ( $product instanceof WC_Product ) ) {
		$product = wc_get_product( get_the_ID() );
	}
	if ( ! ( $product instanceof WC_Product ) || ! spb_is_bundle( $product ) ) {
		return;
	}

	$post_id     = (int) $product->get_id();
	$structure   = spb_bundle_structure( $post_id );
	$mode        = spb_bundle_mode( $post_id );
	$items       = spb_bundle_items( $post_id );
	$show_prices = ( 'yes' === spb_bundle_setting( 'show_item_prices' ) );
	$default     = spb_bundle_default_selection( $product );
	$rows        = spb_bundle_rows( $items, $structure, $default );
	$st          = spb_bundle_evaluate( $rows, 1, $post_id, true, spb_bundle_mix_rules( $post_id ) );

	echo '<div class="spb-bundle-contents" id="spb-bundle-contents">';
	echo '<h2>' . esc_html__( 'In this bundle', 'simple-product-bundles' ) . '</h2>';
	echo '<p class="spb-bundle-included-note">'
		. esc_html__( 'Add this bundle to your basket once and everything listed here is included.', 'simple-product-bundles' )
		. '</p>';

	if ( empty( $items ) ) {
		echo '<p class="spb-bundle-unavailable">' . esc_html__( 'This bundle is not yet available.', 'simple-product-bundles' ) . '</p>';
		echo '</div>';
		return;
	}

	echo '<ul class="spb-bundle-items">';
	foreach ( $items as $it ) {
		if ( ! is_array( $it ) || empty( $it['id'] ) ) {
			continue;
		}
		$id   = (int) $it['id'];
		$comp = wc_get_product( $id );
		if ( ! $comp ) {
			continue;
		}
		$listed_qty  = isset( $it['qty'] ) ? max( 1, (int) $it['qty'] ) : 1;
		$sel_qty     = isset( $default['sel'][ $id ] ) ? (int) $default['sel'][ $id ] : 0;
		$is_variable = $comp->is_type( 'variable' );
		$is_optional = ! empty( $it['optional'] ) && 'fixed' === $structure;

		echo '<li class="spb-bundle-item" data-item="' . esc_attr( $id ) . '">';

		$thumb_id = get_post_thumbnail_id( $id );
		if ( $thumb_id ) {
			$src = wp_get_attachment_image_url( $thumb_id, 'woocommerce_thumbnail' );
			if ( $src ) {
				echo '<img src="' . esc_url( $src ) . '" alt="" loading="lazy" />';
			}
		}

		echo '<a class="spb-item-name" href="' . esc_url( $comp->get_permalink() ) . '">' . esc_html( $comp->get_name() ) . '</a>';

		if ( 'mix' === $structure ) {
			echo '<span class="spb-item-qty">';
			echo '<label class="screen-reader-text" for="spb-mix-' . esc_attr( $id ) . '">'
				. esc_html(
					sprintf(
						/* translators: %s: product name */
						__( 'How many %s', 'simple-product-bundles' ),
						$comp->get_name()
					)
				) . '</label>';
			echo '<input type="number" class="spb-mix-input" id="spb-mix-' . esc_attr( $id ) . '"'
				. ' name="spb_mix[' . esc_attr( $id ) . ']"'
				. ' min="0" max="' . esc_attr( $listed_qty ) . '" step="1"'
				. ' value="' . esc_attr( $sel_qty ) . '" data-max="' . esc_attr( $listed_qty ) . '" />';
			echo '</span>';
		} elseif ( $is_optional ) {
			echo '<span class="spb-item-optional"><label><input type="checkbox" class="spb-opt-input"'
				. ' name="spb_opt[' . esc_attr( $id ) . ']" value="1" '
				. checked( $sel_qty > 0, true, false ) . ' /> '
				. esc_html__( 'Include', 'simple-product-bundles' ) . '</label></span>';
		} elseif ( $listed_qty > 1 ) {
			echo ' <span class="spb-bundle-qty">&times; ' . (int) $listed_qty . '</span>';
		}

		// Variable components: inline variation selectors (JS resolves the
		// variation into the hidden field, which the submit mirror carries).
		if ( $is_variable ) {
			$default_vid = isset( $default['var'][ $id ] ) ? (int) $default['var'][ $id ] : 0;
			echo '<input type="hidden" class="spb-var-input" name="spb_var[' . esc_attr( $id ) . ']" value="' . esc_attr( $default_vid ) . '" />';
			$attr_defaults = $comp->get_default_attributes();
			foreach ( spb_bundle_attribute_options( $comp ) as $attr ) {
				$field_id = 'spb-var-' . $id . '-' . sanitize_html_class( $attr['name'] );
				echo '<span class="spb-var-attr"><label for="' . esc_attr( $field_id ) . '">' . esc_html( $attr['label'] ) . '</label> ';
				echo '<select id="' . esc_attr( $field_id ) . '" class="spb-var-select"'
					. ' data-item="' . esc_attr( $id ) . '" data-attr="' . esc_attr( $attr['name'] ) . '">';
				echo '<option value="">' . esc_html__( 'Choose&hellip;', 'simple-product-bundles' ) . '</option>';
				$chosen = isset( $attr_defaults[ $attr['name'] ] ) ? (string) $attr_defaults[ $attr['name'] ] : '';
				foreach ( $attr['options'] as $opt ) {
					echo '<option value="' . esc_attr( $opt['value'] ) . '" '
						. selected( $chosen, $opt['value'], false ) . '>'
						. esc_html( $opt['label'] ) . '</option>';
				}
				echo '</select></span>';
			}
		}

		// Stock line (frontend.js refreshes it when a variation changes).
		if ( ! $comp->is_in_stock() ) {
			$stock_class = 'spb-stock-out';
			$stock_text  = __( 'Out of stock', 'simple-product-bundles' );
		} elseif ( $is_variable ) {
			$stock_class = 'spb-stock-in';
			$stock_text  = __( 'In stock', 'simple-product-bundles' );
		} elseif ( $comp->managing_stock() && null !== $comp->get_stock_quantity() ) {
			$stock_class = 'spb-stock-in';
			$stock_text  = sprintf(
				/* translators: %d: quantity in stock */
				__( '%d in stock', 'simple-product-bundles' ),
				(int) $comp->get_stock_quantity()
			);
		} else {
			$stock_class = 'spb-stock-in';
			$stock_text  = __( 'In stock', 'simple-product-bundles' );
		}
		echo '<span class="spb-item-stock ' . esc_attr( $stock_class ) . '" data-item-stock="' . esc_attr( $id ) . '">'
			. esc_html( $stock_text ) . '</span>';

		if ( $show_prices && 'auto' === $mode && '' !== $comp->get_price() ) {
			// Show each component exactly as it displays on its own page
			// (handles the store's tax display settings and sale prices).
			echo '<span class="spb-bundle-item-price" data-item-price="' . esc_attr( $id ) . '">'
				. wp_kses_post( $comp->get_price_html() ) . '</span>';
		}

		echo '</li>';
	}
	echo '</ul>';

	// Running total + exact savings (JS keeps them live as choices change).
	$totals = spb_bundle_display_totals( $product );
	$worth  = $totals['worth'];
	$final  = $totals['final'];
	$saving = $totals['saving'];

	echo '<div class="spb-bundle-totals">';
	echo '<span class="spb-total-label">' . esc_html__( 'Bundle total', 'simple-product-bundles' ) . '</span>';
	echo '<strong class="spb-bundle-total-price" data-spb-total>'
		. ( null !== $final ? wp_kses_post( wc_price( $final ) ) : '&mdash;' ) . '</strong>';
	echo '<span class="spb-bundle-worth" data-spb-worth' . ( $saving > 0.009 ? '' : ' hidden' ) . '>'
		. ( $saving > 0.009
			? wp_kses_post( sprintf( __( 'Worth %s', 'simple-product-bundles' ), wc_price( $worth ) ) )
			: '' ) . '</span>';
	echo '<span class="spb-bundle-savings" data-spb-saving' . ( $saving > 0.009 ? '' : ' hidden' ) . '>'
		. ( $saving > 0.009
			? wp_kses_post( sprintf( __( 'You save %s', 'simple-product-bundles' ), wc_price( $saving ) ) )
			: '' ) . '</span>';
	echo '</div>';

	$blocked = ! $st['ok'] || ( 'auto' === $mode && ! $st['priced'] );
	if ( $blocked ) {
		$avail = spb_bundle_availability( array( 'availability' => '', 'class' => '' ), $product );
		echo '<p class="spb-bundle-unavailable spb-bundle-message" id="spb-bundle-message">' . esc_html( $avail['availability'] ) . '</p>';
	} else {
		echo '<p class="spb-bundle-message" id="spb-bundle-message" aria-live="polite"></p>';
	}

	echo '</div>';
}

/**
 * The three numbers shown for a bundle: what the customer pays, what the
 * contents are worth, and the exact saving. Shared by the contents box and
 * the Add-to-basket summary line so the two can never disagree.
 *
 * @return array{final:float|null,worth:float,saving:float}
 */
function spb_bundle_display_totals( $product ) {
	$st    = spb_bundle_status( $product );
	$mode  = spb_bundle_mode( $product->get_id() );
	$worth = $st['sum'];
	$final = null;

	if ( ! $st['empty'] ) {
		if ( 'auto' === $mode ) {
			if ( $st['priced'] ) {
				$final = spb_bundle_apply_discount(
					$worth,
					spb_bundle_discount( $product->get_id() ),
					spb_bundle_discount_type( $product->get_id() )
				);
			}
		} else {
			$price = $product->get_price();
			$price = ( '' === $price || null === $price ) ? 0 : (float) $price;
			$final = $price > 0 ? $price : null;
		}
	}

	$saving = ( null !== $final ) ? max( 0.0, $worth - $final ) : 0.0;

	return array(
		'final'  => $final,
		'worth'  => $worth,
		'saving' => $saving,
	);
}

/**
 * A small "Bundle" tag above the price so the headline price reads as the
 * bundle's price rather than the container product's own price.
 */
function spb_bundle_badge() {
	if ( is_admin() ) {
		return;
	}
	global $product;
	if ( ! ( $product instanceof WC_Product ) ) {
		$product = wc_get_product( get_the_ID() );
	}
	if ( ! ( $product instanceof WC_Product ) || ! spb_is_bundle( $product ) ) {
		return;
	}
	echo '<span class="spb-bundle-tag">' . esc_html__( 'Bundle', 'simple-product-bundles' ) . '</span>';
}

/**
 * Compact "Bundle £x · You save £y" line inside the add-to-cart form, right
 * above the quantity and the button - the bundle's total and saving where the
 * purchase decision happens (field-report requirement: the saving must sit
 * next to the Add button). Only renders when the buyable form itself renders.
 */
function spb_bundle_cta_price() {
	if ( is_admin() ) {
		return;
	}
	global $product;
	if ( ! ( $product instanceof WC_Product ) ) {
		$product = wc_get_product( get_the_ID() );
	}
	if ( ! ( $product instanceof WC_Product ) || ! spb_is_bundle( $product ) ) {
		return;
	}

	$totals = spb_bundle_display_totals( $product );
	$saving = $totals['saving'];
	$show   = $saving > 0.009;

	echo '<div class="spb-bundle-cta" id="spb-bundle-cta">';
	echo '<span class="spb-cta-tag">' . esc_html__( 'Bundle', 'simple-product-bundles' ) . '</span>';
	echo '<strong class="spb-cta-total" data-spb-total>'
		. ( null !== $totals['final'] ? wp_kses_post( wc_price( $totals['final'] ) ) : '&mdash;' ) . '</strong>';
	echo '<span class="spb-cta-sep" data-spb-saving-sep' . ( $show ? '' : ' hidden' ) . ' aria-hidden="true">&middot;</span>';
	echo '<span class="spb-bundle-worth" data-spb-worth' . ( $show ? '' : ' hidden' ) . '>'
		. ( $show ? wp_kses_post( sprintf( __( 'Worth %s', 'simple-product-bundles' ), wc_price( $totals['worth'] ) ) ) : '' ) . '</span>';
	echo '<span class="spb-bundle-savings" data-spb-saving' . ( $show ? '' : ' hidden' ) . '>'
		. ( $show ? wp_kses_post( sprintf( __( 'You save %s', 'simple-product-bundles' ), wc_price( $saving ) ) ) : '' ) . '</span>';
	echo '</div>';
}

/**
 * The buy button says what it actually buys: "Add bundle to basket".
 *
 * @param string  $text    Button text.
 * @param WC_Product $product Product the text is for.
 * @return string
 */
function spb_bundle_button_text( $text, $product ) {
	if ( $product instanceof WC_Product && spb_is_bundle( $product ) ) {
		return __( 'Add bundle to basket', 'simple-product-bundles' );
	}
	return $text;
}

/**
 * The success notice names the bundle as one thing ("The bundle ... has been
 * added to your basket.") instead of a bare product title. Core builds
 * $message = esc_html( $added_text ) . ' <a ...View cart...</a>'; only the
 * head is rebuilt, the trailing button is preserved byte-for-byte.
 *
 * @param string $message  Rendered notice HTML.
 * @param array  $products Product id => quantity being added.
 * @param bool   $show_qty Whether quantities were requested.
 * @return string
 */
function spb_bundle_cart_message( $message, $products, $show_qty ) {
	if ( ! is_array( $products ) || empty( $products ) ) {
		return $message;
	}

	$titles = array();
	foreach ( $products as $pid => $qty ) {
		$pid    = (int) $pid;
		$qty    = (int) $qty;
		$bundle = wc_get_product( $pid );
		if ( ! $bundle || ! spb_is_bundle( $bundle ) ) {
			return $message; // not (only) a bundle: leave core's wording alone
		}
		$titles[] = ( 1 !== $qty ? wc_stock_amount( $qty ) . ' &times; ' : '' )
			. sprintf(
				/* translators: %s: bundle name */
				_x( '&ldquo;%s&rdquo;', 'Item name in quotes', 'woocommerce' ),
				wp_strip_all_tags( $bundle->get_name() )
			);
	}

	$added_text = sprintf(
		/* translators: %s: quoted bundle name(s) */
		__( 'The bundle %s has been added to your basket.', 'simple-product-bundles' ),
		wc_format_list_of_items( $titles )
	);

	// Preserve core's trailing "View cart" / "Continue shopping" button (or
	// the button-less variant) exactly as it is.
	$split = strpos( $message, ' <a ' );
	$tail  = ( false === $split ) ? '' : substr( $message, $split );

	return esc_html( $added_text ) . $tail;
}

/* ==========================================================================
 * Frontend: cart / checkout / coupons
 * ========================================================================== */

function spb_bundle_validate_add( $passed, $product_id, $quantity ) {
	if ( ! $passed ) {
		return $passed;
	}
	$product = wc_get_product( $product_id );
	if ( ! $product || ! spb_is_bundle( $product ) ) {
		return $passed;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce's
	// own add-to-cart request carries no nonce; every value read here is
	// re-derived and re-validated against stored bundle data below.
	$selection = spb_bundle_posted_selection( $product, $_POST );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$rows = spb_bundle_rows_from_selection( $product, $selection );
	$st   = spb_bundle_evaluate( $rows, $quantity, $product_id, false, spb_bundle_mix_rules( $product_id ) );

	if ( ! $st['ok'] ) {
		wc_add_notice( spb_bundle_error_text( $product, $st ), 'error' );
		return false;
	}
	if ( 'auto' === spb_bundle_mode( $product_id ) && ! $st['priced'] ) {
		wc_add_notice(
			sprintf(
				/* translators: %s: bundle name */
				__( 'Sorry, "%s" cannot be added to your cart right now - a product in the bundle has no price set.', 'simple-product-bundles' ),
				$product->get_name()
			),
			'error'
		);
		return false;
	}
	return $passed;
}

/**
 * Store the resolved contents selection with the cart item so pricing, stock
 * checks, cart display, the order line and stock reduction all read the SAME
 * choice. Different selections produce different cart item keys, so the same
 * bundle with different picks becomes its own line (core behaviour of
 * wc_generate_cart_id).
 */
function spb_bundle_add_cart_item_data( $cart_item_data, $product_id, $variation_id, $quantity ) {
	$product = wc_get_product( $product_id );
	if ( ! $product || ! spb_is_bundle( $product ) ) {
		return $cart_item_data;
	}

	// phpcs:disable WordPress.Security.NonceVerification.Missing -- see
	// spb_bundle_validate_add(): re-validated server-side, no nonce in core.
	$selection = spb_bundle_posted_selection( $product, $_POST );
	// phpcs:enable WordPress.Security.NonceVerification.Missing

	$sel = array();
	foreach ( (array) $selection['sel'] as $k => $v ) {
		$sel[ (int) $k ] = (int) $v;
	}
	$var = array();
	foreach ( (array) $selection['var'] as $k => $v ) {
		$var[ (int) $k ] = (int) $v;
	}

	$cart_item_data['_spb_bundle'] = array(
		'sel' => $sel,
		'var' => $var,
	);
	return $cart_item_data;
}

/**
 * Auto pricing in the cart. Canonical pattern: set the price on the cart
 * item's product object before totals run (WC_Cart_Totals reads
 * $cart_item['data']->get_price() after this action fires). The chosen price
 * is recorded so spb_bundle_get_price() returns it verbatim afterwards.
 */
function spb_bundle_apply_cart_price( $cart ) {
	if ( ! ( $cart instanceof WC_Cart ) ) {
		return;
	}
	foreach ( $cart->get_cart() as $cart_item ) {
		if ( empty( $cart_item['data'] ) || ! ( $cart_item['data'] instanceof WC_Product ) ) {
			continue;
		}
		$p = $cart_item['data'];
		if ( ! spb_is_bundle( $p ) || 'auto' !== spb_bundle_mode( $p->get_id() ) ) {
			continue;
		}
		$selection = ( isset( $cart_item['_spb_bundle'] ) && is_array( $cart_item['_spb_bundle'] ) )
			? $cart_item['_spb_bundle']
			: null;
		$final = spb_bundle_price_for_selection( $p, $selection );
		if ( null !== $final ) {
			$p->set_price( $final );
			$GLOBALS['spb_cart_priced'][ spl_object_id( $p ) ] = array(
				'id'    => (int) $p->get_id(),
				'price' => (string) $final,
			);
		}
	}
}

/**
 * Re-validate every bundle in the cart when the cart is checked (cart page
 * load and again during checkout validation), using the selection the
 * customer actually picked. A bundle whose contents are no longer sellable is
 * removed with a clear notice - the same pattern core uses for deleted
 * products (WC_Cart::check_cart_item_validity).
 */
function spb_bundle_check_cart() {
	$cart = WC()->cart;
	if ( ! ( $cart instanceof WC_Cart ) ) {
		return;
	}
	foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
		if ( empty( $cart_item['data'] ) || ! ( $cart_item['data'] instanceof WC_Product ) ) {
			continue;
		}
		$p = $cart_item['data'];
		if ( ! spb_is_bundle( $p ) ) {
			continue;
		}
		$qty       = isset( $cart_item['quantity'] ) ? max( 1, (int) $cart_item['quantity'] ) : 1;
		$selection = ( isset( $cart_item['_spb_bundle'] ) && is_array( $cart_item['_spb_bundle'] ) )
			? $cart_item['_spb_bundle']
			: null;
		$rows   = ( null === $selection ) ? spb_bundle_display_rows( $p ) : spb_bundle_rows_from_selection( $p, $selection );
		$st     = spb_bundle_evaluate( $rows, $qty, $p->get_id(), false, spb_bundle_mix_rules( $p->get_id() ) );
		$mode   = spb_bundle_mode( $p->get_id() );
		$broken = ! $st['ok'] || ( 'auto' === $mode && ! $st['priced'] );
		if ( $broken ) {
			$cart->set_quantity( $cart_item_key, 0 );
			wc_add_notice( spb_bundle_error_text( $p, $st ), 'error' );
		}
	}
}

/**
 * Show the contents under the line item in cart, checkout (classic) and -
 * through the Store API's CartItem schema, which applies this same filter -
 * in the block checkout. The order itself is handled in
 * spb_bundle_order_item_meta().
 */
function spb_bundle_item_data( $data, $cart_item ) {
	if ( empty( $cart_item['data'] ) || ! ( $cart_item['data'] instanceof WC_Product ) ) {
		return $data;
	}
	$p = $cart_item['data'];
	if ( ! spb_is_bundle( $p ) ) {
		return $data;
	}

	$selection = ( isset( $cart_item['_spb_bundle'] ) && is_array( $cart_item['_spb_bundle'] ) )
		? $cart_item['_spb_bundle']
		: null;

	$data[] = array(
		'key'   => __( 'Bundle contents', 'simple-product-bundles' ),
		'value' => spb_bundle_contents_text( $p, $selection ),
	);

	$saving = spb_bundle_saving( $p, $selection );
	if ( $saving > 0.009 ) {
		$data[] = array(
			'key'   => __( 'Bundle saving', 'simple-product-bundles' ),
			'value' => wp_kses_post( wc_price( $saving ) ),
		);
	}
	return $data;
}

/**
 * Exclude bundles whose toggle is set from ANY coupon's per-item discount
 * (percent, fixed_product and fixed_cart all funnel through this filter -
 * verified in WC_Discounts and WC_Coupon::get_discount_amount).
 *
 * @param float $discounting_amount Discount that would otherwise apply.
 * @param array|null $cart_item     Cart item (may be null for non-cart callers).
 * @param bool  $single             Single-unit calculation.
 * @param WC_Coupon $coupon         The coupon.
 * @return float
 */
function spb_coupon_discount_amount( $discount, $discounting_amount, $cart_item, $single, $coupon ) {
	if ( is_array( $cart_item ) && isset( $cart_item['data'] ) && $cart_item['data'] instanceof WC_Product ) {
		$p = $cart_item['data'];
		if ( spb_is_bundle( $p ) && spb_bundle_coupon_excluded( $p->get_id() ) ) {
			return 0;
		}
	}
	return $discount;
}

/**
 * Order line item: visible contents + saving for emails/admin/invoices, plus
 * the machine-readable selection used by stock reduction (hidden by the
 * leading underscore in get_formatted_meta_data).
 */
function spb_bundle_order_item_meta( $item, $cart_item_key, $values, $order ) {
	if ( empty( $values['data'] ) || ! ( $values['data'] instanceof WC_Product ) ) {
		return;
	}
	$p = $values['data'];
	if ( ! spb_is_bundle( $p ) ) {
		return;
	}

	$selection = ( isset( $values['_spb_bundle'] ) && is_array( $values['_spb_bundle'] ) )
		? $values['_spb_bundle']
		: null;

	$item->add_meta_data( __( 'Bundle contents', 'simple-product-bundles' ), spb_bundle_contents_text( $p, $selection ), true );

	$saving = spb_bundle_saving( $p, $selection );
	if ( $saving > 0.009 ) {
		$item->add_meta_data( __( 'Bundle saving', 'simple-product-bundles' ), wp_kses_post( wc_price( $saving ) ), true );
	}

	$sel = array();
	$var = array();
	if ( is_array( $selection ) ) {
		foreach ( (array) $selection['sel'] as $k => $v ) {
			$sel[ (int) $k ] = (int) $v;
		}
		foreach ( (array) $selection['var'] as $k => $v ) {
			$var[ (int) $k ] = (int) $v;
		}
	} else {
		$defaults = spb_bundle_default_selection( $p );
		$sel      = $defaults['sel'];
		$var      = $defaults['var'];
	}
	$item->add_meta_data( '_spb_bundle_selection', array( 'sel' => $sel, 'var' => $var ), true );
}

/**
 * Plain-text contents list: "Product A x1, Product B x2", honouring the
 * customer's selection (variation names included).
 */
function spb_bundle_contents_text( $product, $selection = null ) {
	$rows = ( null === $selection ) ? spb_bundle_display_rows( $product ) : spb_bundle_rows_from_selection( $product, $selection );
	$parts = array();
	foreach ( $rows as $row ) {
		$comp_id = ! empty( $row['variation_id'] ) ? (int) $row['variation_id'] : (int) $row['id'];
		$comp    = wc_get_product( $comp_id );
		if ( ! $comp ) {
			continue;
		}
		$name = $comp->get_name();
		if ( $row['qty'] > 1 ) {
			$name .= ' x' . (int) $row['qty'];
		}
		$parts[] = $name;
	}
	return implode( ', ', $parts );
}

/* ==========================================================================
 * Stock: reduce contents on paid/processing, restore on cancel
 * ========================================================================== */

/**
 * Deduct the individual component (or variation) stock when an order is
 * paid/processing/completed - the per-child equivalent of core's
 * wc_reduce_stock_levels(), mirroring its guards (manage-stock option and the
 * woocommerce_can_reduce_order_stock filter). Inert when the shop does not
 * manage stock. Idempotent via the _spb_bundle_stock_reduced order meta.
 */
function spb_bundle_reduce_stock( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || $order->get_meta( '_spb_bundle_stock_reduced' ) ) {
		return;
	}
	// Mirror core's guards (wc_reduce_stock_levels / wc_maybe_reduce_stock_levels).
	if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
		return;
	}
	if ( ! apply_filters( 'woocommerce_can_reduce_order_stock', true, $order ) ) {
		return;
	}

	$reduced_any = false;
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$product = $item->get_product();
		if ( ! $product || ! spb_is_bundle( $product ) ) {
			continue;
		}
		$bundle_qty = max( 1, (int) $item->get_quantity() );

		$selection = $item->get_meta( '_spb_bundle_selection', true );
		$rows      = ( is_array( $selection ) && ! empty( $selection ) )
			? spb_bundle_rows_from_selection( $product, $selection )
			: spb_bundle_display_rows( $product );

		$amounts = array();
		foreach ( $rows as $row ) {
			$comp_id = ! empty( $row['variation_id'] ) ? (int) $row['variation_id'] : (int) $row['id'];
			$comp    = wc_get_product( $comp_id );
			if ( ! $comp || ! $comp->managing_stock() ) {
				continue;
			}
			$need = $row['qty'] * $bundle_qty;
			$new  = wc_update_product_stock( $comp, $need, 'decrease' );
			if ( is_wp_error( $new ) || false === $new ) {
				continue;
			}
			$amounts[ $comp_id ] = ( isset( $amounts[ $comp_id ] ) ? $amounts[ $comp_id ] : 0 ) + $need;
		}
		if ( $amounts ) {
			$item->update_meta_data( '_spb_bundle_reduced', $amounts );
			$item->save();
			$reduced_any = true;
		}
	}

	if ( $reduced_any ) {
		$order->update_meta_data( '_spb_bundle_stock_reduced', 1 );
		$order->save();
	}
}

function spb_bundle_restore_stock( $order_id ) {
	$order = wc_get_order( $order_id );
	if ( ! $order || ! $order->get_meta( '_spb_bundle_stock_reduced' ) ) {
		return;
	}
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$amounts = $item->get_meta( '_spb_bundle_reduced', true );
		if ( ! is_array( $amounts ) || empty( $amounts ) ) {
			continue;
		}
		foreach ( $amounts as $pid => $amount ) {
			$comp = wc_get_product( absint( $pid ) );
			if ( $comp && $comp->managing_stock() && (int) $amount > 0 ) {
				wc_update_product_stock( $comp, (int) $amount, 'increase' );
			}
		}
		$item->delete_meta_data( '_spb_bundle_reduced' );
		$item->save();
	}
	$order->delete_meta_data( '_spb_bundle_stock_reduced' );
	$order->save();
}

/* ==========================================================================
 * Admin: assets
 * ========================================================================== */

/**
 * Versioned admin CSS/JS on the product editor only (replaces the old inline
 * admin_footer block). Config is printed as inline JSON before the script.
 */
function spb_admin_assets( $hook ) {
	if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
		return;
	}
	$screen = get_current_screen();
	if ( ! $screen || 'product' !== $screen->post_type ) {
		return;
	}

	wp_enqueue_style( 'spb-admin', SPB_PLUGIN_URL . 'assets/admin.css', array(), SPB_VERSION );
	wp_enqueue_script( 'spb-admin', SPB_PLUGIN_URL . 'assets/admin.js', array( 'jquery' ), SPB_VERSION, true );

	$post_id = ( isset( $GLOBALS['post'] ) && $GLOBALS['post'] instanceof WP_Post ) ? (int) $GLOBALS['post']->ID : 0;

	wp_add_inline_script(
		'spb-admin',
		'var spbAdmin = ' . wp_json_encode(
			array(
				'postId'  => $post_id,
				'nonce'   => wp_create_nonce( 'spb_bundle_health' ),
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'modeFixed'  => __( 'You type the price yourself in the Price box below. Good for Google Shopping and for anything you want to price as a deal.', 'simple-product-bundles' ),
					'modeAuto'   => __( 'The price is the products added up, minus a discount. Leave the Price box empty.', 'simple-product-bundles' ),
					'qtyFixed'   => __( 'How many', 'simple-product-bundles' ),
					'qtyMix'     => __( 'Max each', 'simple-product-bundles' ),
					'helpPercent'=> __( 'A percentage of the added-up price, e.g. 10 means the customer pays 90%.', 'simple-product-bundles' ),
					'helpAmount' => __( 'A straight amount taken off the added-up price, e.g. 5 means 5 off.', 'simple-product-bundles' ),
				),
			)
		) . ';',
		'before'
	);
}

/* ==========================================================================
 * Admin: Product Data tab
 * ========================================================================== */

function spb_bundle_data_tab( $tabs ) {
	$tabs['spb_bundle'] = array(
		'label'    => __( 'Bundle', 'simple-product-bundles' ),
		'target'   => 'spb_bundle_data',
		'class'    => array( 'show_if_product_bundle' ),
		'priority' => 25,
	);

	// The Inventory tab (SKU, stock) is show_if_simple/variable/grouped/
	// external in core, so the custom type must be added explicitly or the
	// tab disappears for bundles.
	if ( isset( $tabs['inventory']['class'] ) && is_array( $tabs['inventory']['class'] ) ) {
		$tabs['inventory']['class'][] = 'show_if_product_bundle';
	} elseif ( isset( $tabs['inventory'] ) ) {
		$tabs['inventory']['class'] = array( 'show_if_product_bundle' );
	}

	return $tabs;
}

function spb_bundle_render_row( $idx, $row, $post_id, $template = false, $line = null, $structure = 'fixed' ) {
	$id          = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
	$qty         = isset( $row['qty'] ) ? max( 1, (int) $row['qty'] ) : 1;
	$optional    = ! empty( $row['optional'] );
	$price_html  = ( $line && isset( $line['price_html'] ) ) ? $line['price_html'] : '';
	$stock_text  = ( $line && isset( $line['stock_text'] ) ) ? $line['stock_text'] : '';
	$stock_state = ( $line && isset( $line['stock_state'] ) ) ? $line['stock_state'] : '';
	?>
	<tr class="spb-bundle-row" data-comp-id="<?php echo esc_attr( $id ); ?>">
		<td>
			<select class="wc-product-search" style="width:100%;"
				name="spb_bundle_items[<?php echo esc_attr( $idx ); ?>][id]"
				data-action="woocommerce_json_search_products"
				data-exclude="<?php echo esc_attr( $post_id ); ?>"
				data-placeholder="<?php esc_attr_e( 'Type a product name&hellip;', 'simple-product-bundles' ); ?>">
				<option value=""></option>
				<?php
				if ( $id && ! $template ) {
					$comp = wc_get_product( $id );
					if ( $comp ) {
						echo '<option value="' . esc_attr( $id ) . '" selected="selected">' . esc_html( wp_strip_all_tags( $comp->get_formatted_name() ) ) . '</option>';
					}
				}
				?>
			</select>
		</td>
		<td style="width:74px;">
			<input type="number" class="short spb-bundle-qty-input" min="1" step="1"
				name="spb_bundle_items[<?php echo esc_attr( $idx ); ?>][qty]"
				value="<?php echo esc_attr( $qty ); ?>" />
		</td>
		<td class="spb-optional-col" style="width:58px;text-align:center;">
			<input type="checkbox" class="spb-bundle-optional"
				name="spb_bundle_items[<?php echo esc_attr( $idx ); ?>][optional]" value="1"
				<?php checked( $optional ); ?>
				aria-label="<?php esc_attr_e( 'Optional product', 'simple-product-bundles' ); ?>" />
		</td>
		<td class="spb-cell-price" style="width:106px;"><?php echo wp_kses_post( $price_html ); ?></td>
		<td class="spb-cell-stock spb-stock-<?php echo esc_attr( $stock_state ? $stock_state : 'none' ); ?>" style="width:104px;"><?php echo esc_html( $stock_text ); ?></td>
		<td style="width:46px;text-align:center;">
			<button type="button" class="button spb-bundle-row-remove" aria-label="<?php esc_attr_e( 'Remove product', 'simple-product-bundles' ); ?>">&times;</button>
		</td>
	</tr>
	<?php
}

function spb_bundle_render_panel() {
	global $post;
	$post_id        = ( $post instanceof WP_Post ) ? (int) $post->ID : 0;
	$product        = $post_id ? wc_get_product( $post_id ) : false;
	$is_bundle_type = ( $product && 'product_bundle' === $product->get_type() );

	/*
	 * The panel renders in FULL for every product, not only for bundles
	 * (v1.2.1): choosing "Product Bundle" in the Product Type dropdown has to
	 * show the builder straight away, with no save in between. Stored values
	 * always win - the shop defaults only seed a product that has never been
	 * a bundle - so a flagged-but-un-migrated product still shows what is
	 * stored and can never be overwritten with blanks.
	 */
	$has_stored = $is_bundle_type || 'yes' === get_post_meta( $post_id, '_spb_bundle', true );

	$def_mode = spb_bundle_setting( 'default_mode' );
	$def_mode = in_array( $def_mode, array( 'fixed', 'auto' ), true ) ? $def_mode : 'fixed';
	$def_type = spb_bundle_setting( 'default_discount_type' );
	$def_type = in_array( $def_type, array( 'percent', 'amount' ), true ) ? $def_type : 'percent';

	$mode           = $has_stored ? spb_bundle_mode( $post_id ) : $def_mode;
	$discount       = $has_stored ? spb_bundle_discount( $post_id ) : (float) spb_bundle_setting( 'default_discount' );
	$discount_type  = $has_stored ? spb_bundle_discount_type( $post_id ) : $def_type;
	$structure      = $has_stored ? spb_bundle_structure( $post_id ) : 'fixed';
	$min            = $has_stored ? spb_bundle_min_qty( $post_id ) : 2;
	$max            = $has_stored ? spb_bundle_max_qty( $post_id ) : 0;
	$coupon_exclude = $has_stored ? spb_bundle_coupon_excluded( $post_id ) : false;
	$items          = $has_stored ? spb_bundle_items( $post_id ) : array();

	// Health is always computed: an empty bundle is a perfectly valid (if
	// unsellable) one, so the box is already right the moment the type
	// switches, with no save and no reload in between.
	$health      = spb_bundle_health( $post_id, $items, $mode, $discount, null, $structure, $min, $max, $discount_type );
	$lines_by_id = array();
	foreach ( $health['items'] as $line ) {
		$lines_by_id[ $line['id'] ] = $line;
	}

	$regular = '';
	$sale    = '';
	if ( $post_id ) {
		$prod = wc_get_product( $post_id );
		if ( $prod ) {
			$regular = $prod->get_regular_price();
			$sale    = $prod->get_sale_price();
		}
	}
	?>
	<div id="spb_bundle_data" class="panel woocommerce_options_panel hidden">
		<?php if ( spb_bundle_is_disabled() ) : ?>
			<div class="notice notice-error inline"><p>
				<strong><?php esc_html_e( 'Bundle features are switched OFF.', 'simple-product-bundles' ); ?></strong>
				<?php
				printf(
					/* translators: %s: settings URL */
					esc_html__( 'This product is not being treated as a bundle. Turn them back on in %s.', 'simple-product-bundles' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=spb-bundle-settings' ) ) . '">' . esc_html__( 'Bundle Settings', 'simple-product-bundles' ) . '</a>'
				);
				?>
			</p></div>
		<?php endif; ?>

		<?php if ( $is_bundle_type ) : ?>
			<input type="hidden" name="spb_was_bundle" value="1" />
		<?php endif; ?>

			<div class="spb-steps">
				<strong><?php esc_html_e( 'How to build a bundle:', 'simple-product-bundles' ); ?></strong>
				<ol>
					<li><?php esc_html_e( 'Add the products you want to sell together below.', 'simple-product-bundles' ); ?></li>
					<li><?php esc_html_e( 'Pick how it is priced - and, if customers should choose, how they choose it.', 'simple-product-bundles' ); ?></li>
					<li><?php esc_html_e( 'Press Publish. The box above tells you whether customers can buy it right now.', 'simple-product-bundles' ); ?></li>
				</ol>
			</div>

			<div class="spb-health-wrap">
				<?php echo spb_bundle_health_html( $health, $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</div>

			<div class="options_group">
				<p class="form-field">
					<label for="spb_bundle_mode"><?php esc_html_e( 'How is it priced?', 'simple-product-bundles' ); ?></label>
					<select name="spb_bundle_mode" id="spb_bundle_mode">
						<option value="fixed" <?php selected( $mode, 'fixed' ); ?>><?php esc_html_e( 'I set the price myself', 'simple-product-bundles' ); ?></option>
						<option value="auto" <?php selected( $mode, 'auto' ); ?>><?php esc_html_e( 'Work it out from the products inside', 'simple-product-bundles' ); ?></option>
					</select>
					<span class="description spb-mode-help">
						<?php
						echo 'fixed' === $mode
							? esc_html__( 'You type the price yourself in the Price box below. Good for Google Shopping and for anything you want to price as a deal.', 'simple-product-bundles' )
							: esc_html__( 'The price is the products added up, minus a discount. Leave the Price box empty.', 'simple-product-bundles' );
						?>
					</span>
				</p>

				<p class="form-field spb-bundle-price-row"<?php echo ( 'fixed' === $mode ) ? '' : ' style="display:none"'; ?>>
					<label for="spb_bundle_price_display"><?php esc_html_e( 'Price you charge', 'simple-product-bundles' ); ?></label>
					<span id="spb_bundle_price_display" class="spb-price-display">
						<?php
						if ( '' !== $regular && null !== $regular && (float) $regular > 0 ) {
							$rp = (float) $regular;
							$sp = ( '' !== $sale && null !== $sale && (float) $sale > 0 && (float) $sale < $rp ) ? (float) $sale : null;
							echo null !== $sp
								? wp_kses_post( wc_format_sale_price( wc_price( $rp ), wc_price( $sp ) ) )
								: '<strong>' . wp_kses_post( wc_price( $rp ) ) . '</strong>';
						} else {
							echo '<span class="spb-price-missing">' . esc_html__( 'No price set yet', 'simple-product-bundles' ) . '</span>';
						}
						?>
					</span>
					<button type="button" class="button spb-goto-price"><?php esc_html_e( 'Set the price now', 'simple-product-bundles' ); ?></button>
					<span class="description"><?php esc_html_e( 'The price box is on the General tab - this button takes you straight to it.', 'simple-product-bundles' ); ?></span>
				</p>

				<p class="form-field spb-discount-type-row"<?php echo ( 'auto' === $mode ) ? '' : ' style="display:none"'; ?>>
					<label for="spb_bundle_discount_type"><?php esc_html_e( 'Discount type', 'simple-product-bundles' ); ?></label>
					<select name="spb_bundle_discount_type" id="spb_bundle_discount_type">
						<option value="percent" <?php selected( $discount_type, 'percent' ); ?>><?php esc_html_e( 'Percentage off', 'simple-product-bundles' ); ?></option>
						<option value="amount" <?php selected( $discount_type, 'amount' ); ?>><?php esc_html_e( 'Fixed amount off', 'simple-product-bundles' ); ?></option>
					</select>
					<span class="description spb-discount-type-help">
						<?php
						echo 'amount' === $discount_type
							? esc_html__( 'A straight amount taken off the added-up price, e.g. 5 means 5 off.', 'simple-product-bundles' )
							: esc_html__( 'A percentage of the added-up price, e.g. 10 means the customer pays 90%.', 'simple-product-bundles' );
						?>
					</span>
				</p>

				<p class="form-field spb-bundle-discount-row"<?php echo ( 'auto' === $mode ) ? '' : ' style="display:none"'; ?>>
					<label for="spb_bundle_discount"><?php esc_html_e( 'Bundle discount', 'simple-product-bundles' ); ?></label>
					<input type="number" step="0.1" min="0" max="100" name="spb_bundle_discount" id="spb_bundle_discount" value="<?php echo esc_attr( $discount ); ?>" placeholder="0" />
					<span class="spb-presets">
						<button type="button" class="button spb-preset" data-val="0"><?php esc_html_e( 'None', 'simple-product-bundles' ); ?></button>
						<button type="button" class="button spb-preset" data-val="5">5%</button>
						<button type="button" class="button spb-preset" data-val="10">10%</button>
						<button type="button" class="button spb-preset" data-val="15">15%</button>
						<button type="button" class="button spb-preset" data-val="20">20%</button>
					</span>
					<span class="description spb-discount-help"><?php esc_html_e( 'How much less than the added-up price the customer pays. 0 means no discount.', 'simple-product-bundles' ); ?></span>
				</p>
			</div>

			<div class="options_group">
				<p class="form-field">
					<label for="spb_bundle_structure"><?php esc_html_e( 'How customers build it', 'simple-product-bundles' ); ?></label>
					<select name="spb_bundle_structure" id="spb_bundle_structure">
						<option value="fixed" <?php selected( $structure, 'fixed' ); ?>><?php esc_html_e( 'Fixed bundle - everyone gets exactly this', 'simple-product-bundles' ); ?></option>
						<option value="mix" <?php selected( $structure, 'mix' ); ?>><?php esc_html_e( 'Mix and match - customers choose, within limits', 'simple-product-bundles' ); ?></option>
					</select>
					<span class="description spb-structure-help">
						<?php
						echo 'mix' === $structure
							? esc_html__( 'Customers pick their own combination on the product page, within the limits below.', 'simple-product-bundles' )
							: esc_html__( 'Everyone gets exactly the list below. Tick Optional on a row to let customers untick it.', 'simple-product-bundles' );
						?>
					</span>
				</p>

				<p class="form-field spb-mix-fields"<?php echo ( 'mix' === $structure ) ? '' : ' style="display:none"'; ?>>
					<label for="spb_bundle_min_qty"><?php esc_html_e( 'Minimum items', 'simple-product-bundles' ); ?></label>
					<input type="number" min="1" step="1" name="spb_bundle_min_qty" id="spb_bundle_min_qty" value="<?php echo esc_attr( $min ); ?>" />
					<label for="spb_bundle_max_qty" class="spb-max-label"><?php esc_html_e( 'Maximum items', 'simple-product-bundles' ); ?></label>
					<input type="number" min="0" step="1" name="spb_bundle_max_qty" id="spb_bundle_max_qty" value="<?php echo esc_attr( $max ); ?>" />
					<span class="description"><?php esc_html_e( 'In mix and match, each product\'s "How many" becomes the most a customer may take of it. Maximum 0 means as many as those limits allow.', 'simple-product-bundles' ); ?></span>
				</p>

				<p class="form-field">
					<input type="checkbox" name="spb_bundle_coupon_exclude" id="spb_bundle_coupon_exclude" value="1" <?php checked( $coupon_exclude ); ?> />
					<label for="spb_bundle_coupon_exclude" class="checkbox-label"><?php esc_html_e( 'Do not apply shop coupon discounts to this bundle', 'simple-product-bundles' ); ?></label>
					<span class="description"><?php esc_html_e( 'Percentage, fixed-amount and product coupons will not reduce the price of this bundle. Delivery discounts and other cart rules are unaffected.', 'simple-product-bundles' ); ?></span>
				</p>
			</div>

			<div class="options_group">
				<p class="form-field"><label><?php esc_html_e( "What's in the bundle", 'simple-product-bundles' ); ?></label></p>

				<table class="widefat striped spb-bundle-items-table spb-structure-<?php echo esc_attr( $structure ); ?>">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Product', 'simple-product-bundles' ); ?></th>
							<th class="spb-qty-col" style="width:74px;"><?php esc_html_e( 'How many', 'simple-product-bundles' ); ?></th>
							<th class="spb-optional-col" style="width:58px;"><?php esc_html_e( 'Optional', 'simple-product-bundles' ); ?></th>
							<th style="width:106px;"><?php esc_html_e( 'Price', 'simple-product-bundles' ); ?></th>
							<th style="width:104px;"><?php esc_html_e( 'In stock', 'simple-product-bundles' ); ?></th>
							<th style="width:46px;"><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'simple-product-bundles' ); ?></span></th>
						</tr>
					</thead>
					<tbody id="spb-bundle-items-rows">
						<?php foreach ( $items as $i => $row ) : ?>
							<?php spb_bundle_render_row( $i, $row, $post_id, false, isset( $lines_by_id[ $row['id'] ] ) ? $lines_by_id[ $row['id'] ] : null, $structure ); ?>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr class="spb-bundle-totals">
							<th colspan="3"><?php esc_html_e( 'Added up:', 'simple-product-bundles' ); ?></th>
							<th class="spb-total-sum"><?php echo ( $health && $health['sum'] > 0 ) ? wp_kses_post( wc_price( $health['sum'] ) ) : '&mdash;'; ?></th>
							<th class="spb-total-final" colspan="2"><?php echo ( $health && $health['sellable'] && $health['final'] > 0 ) ? wp_kses_post( wc_price( $health['final'] ) ) : '&mdash;'; ?></th>
						</tr>
					</tfoot>
				</table>

				<p style="margin-top:8px;">
					<button type="button" class="button button-primary" id="spb-bundle-add-row">+ <?php esc_html_e( 'Add another product', 'simple-product-bundles' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Start typing a product name and pick it from the list. Use "How many" for more than one of the same thing (in mix and match it is the most a customer may take). Variable products are fine - customers choose the variation on the product page.', 'simple-product-bundles' ); ?></p>

				<script type="text/template" id="spb-bundle-row-tpl"><?php spb_bundle_render_row( '__IDX__', array( 'id' => 0, 'qty' => 1 ), $post_id, true, null, $structure ); ?></script>
			</div>
	</div>
	<?php
}

/**
 * Save. Only runs on a genuine classic product-meta save (nonce-verified by
 * us as well as core), so REST writes, quick edits and bulk edits can never
 * touch bundle meta.
 *
 * The Product Type dropdown decides the direction: saving as product_bundle
 * writes the bundle; switching a bundle to another type removes its bundle
 * data (the old "untick the flag" behaviour); saving a plain simple product
 * never deletes anything, so an un-migrated flagged product survives a
 * routine edit.
 */
function spb_bundle_save( $post_id, $post ) {
	if ( ! ( $post instanceof WP_Post ) || 'product' !== $post->post_type ) {
		return;
	}
	// Distinguish a classic Product Data save from any other caller.
	if ( empty( $_POST['woocommerce_meta_nonce'] )
		|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ), 'woocommerce_save_data' ) ) {
		return;
	}
	if ( empty( $_POST['post_ID'] ) || absint( $_POST['post_ID'] ) !== $post_id ) {
		return;
	}

	$posted_type = isset( $_POST['product-type'] ) ? sanitize_title( wp_unslash( $_POST['product-type'] ) ) : '';
	if ( '' === $posted_type ) {
		return;
	}

	if ( 'product_bundle' !== $posted_type ) {
		// Which screen produced this POST?
		if ( isset( $_POST['spb_bundle_flag'] ) ) {
			// A pre-upgrade (v1.1.0) edit screen whose "Bundle product" box
			// was ticked when it rendered: the operator was editing a bundle
			// there. Fall through and save as a bundle - a stale form must
			// never convert a bundle away.
		} elseif ( isset( $_POST['spb_was_bundle'] ) ) {
			// The panel rendered as a bundle (it carries spb_was_bundle only
			// for real bundles) and the Product Type was deliberately switched
			// away - the old "untick the flag" conversion. Since v1.2.1 the
			// builder renders for every product, so this hidden field - not
			// the presence of the structure field - is what says the screen
			// started out as a bundle.
			delete_post_meta( $post_id, '_spb_bundle' );
			delete_post_meta( $post_id, '_spb_bundle_items' );
			delete_post_meta( $post_id, '_spb_bundle_mode' );
			delete_post_meta( $post_id, '_spb_bundle_discount' );
			delete_post_meta( $post_id, '_spb_bundle_discount_type' );
			delete_post_meta( $post_id, '_spb_bundle_structure' );
			delete_post_meta( $post_id, '_spb_bundle_min_qty' );
			delete_post_meta( $post_id, '_spb_bundle_max_qty' );
			delete_post_meta( $post_id, '_spb_bundle_coupon_exclude' );
			return;
		} else {
			// The screen rendered as something that is not a bundle: a genuine
			// simple/variable product, or a page opened before the type
			// migration took effect. Leave any bundle data untouched, so a
			// routine edit can never wipe a bundle.
			return;
		}
	}

	$mode = isset( $_POST['spb_bundle_mode'] ) ? sanitize_key( wp_unslash( $_POST['spb_bundle_mode'] ) ) : spb_bundle_setting( 'default_mode' );
	$mode = in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';

	$discount_type = isset( $_POST['spb_bundle_discount_type'] ) ? sanitize_key( wp_unslash( $_POST['spb_bundle_discount_type'] ) ) : spb_bundle_setting( 'default_discount_type' );
	$discount_type = in_array( $discount_type, array( 'percent', 'amount' ), true ) ? $discount_type : 'percent';

	$discount = isset( $_POST['spb_bundle_discount'] ) ? (float) wp_unslash( $_POST['spb_bundle_discount'] ) : (float) spb_bundle_setting( 'default_discount' );
	$discount = ( 'amount' === $discount_type ) ? max( 0.0, $discount ) : max( 0.0, min( 100.0, $discount ) );

	$structure = isset( $_POST['spb_bundle_structure'] ) ? sanitize_key( wp_unslash( $_POST['spb_bundle_structure'] ) ) : 'fixed';
	$structure = in_array( $structure, array( 'fixed', 'mix' ), true ) ? $structure : 'fixed';

	$min = isset( $_POST['spb_bundle_min_qty'] ) ? max( 1, (int) wp_unslash( $_POST['spb_bundle_min_qty'] ) ) : 2;
	$max = isset( $_POST['spb_bundle_max_qty'] ) ? max( 0, (int) wp_unslash( $_POST['spb_bundle_max_qty'] ) ) : 0;

	$coupon_exclude = empty( $_POST['spb_bundle_coupon_exclude'] ) ? '' : 'yes';

	$validated = array();
	$skipped   = array();
	$raw       = isset( $_POST['spb_bundle_items'] ) ? wp_unslash( $_POST['spb_bundle_items'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	if ( is_array( $raw ) ) {
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id       = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			$qty      = isset( $row['qty'] ) ? max( 1, (int) $row['qty'] ) : 1;
			$optional = ! empty( $row['optional'] );
			if ( $id <= 0 || $id === $post_id ) {
				continue;
			}
			$comp = wc_get_product( $id );
			if ( ! $comp ) {
				continue;
			}
			if ( spb_is_bundle( $comp ) ) {
				// Bundles may not contain bundles.
				$skipped[] = $comp->get_name();
				continue;
			}
			if ( isset( $validated[ $id ] ) ) {
				$validated[ $id ]['qty']      += $qty;
				$validated[ $id ]['optional'] = $validated[ $id ]['optional'] && $optional;
			} else {
				$validated[ $id ] = array(
					'qty'      => $qty,
					'optional' => $optional,
				);
			}
		}
	}

	$items_out = array();
	foreach ( $validated as $id => $m ) {
		$items_out[] = array(
			'id'       => (int) $id,
			'qty'      => (int) $m['qty'],
			'optional' => (bool) $m['optional'],
		);
	}

	update_post_meta( $post_id, '_spb_bundle', 'yes' );
	update_post_meta( $post_id, '_spb_bundle_items', $items_out );
	update_post_meta( $post_id, '_spb_bundle_mode', $mode );
	update_post_meta( $post_id, '_spb_bundle_discount', $discount );
	update_post_meta( $post_id, '_spb_bundle_discount_type', $discount_type );
	update_post_meta( $post_id, '_spb_bundle_structure', $structure );
	update_post_meta( $post_id, '_spb_bundle_min_qty', $min );
	update_post_meta( $post_id, '_spb_bundle_max_qty', $max );
	update_post_meta( $post_id, '_spb_bundle_coupon_exclude', $coupon_exclude );

	$notices = array();
	if ( $skipped ) {
		$notices[] = sprintf(
			/* translators: %s: product names */
			__( 'Skipped (bundles cannot contain bundles): %s', 'simple-product-bundles' ),
			implode( ', ', array_unique( $skipped ) )
		);
	}

	// Plain-English "this will not sell" warning, only if enabled.
	if ( 'yes' === spb_bundle_setting( 'warn_unsellable' ) ) {
		$health = spb_bundle_health( $post_id, spb_bundle_normalise_items( $items_out ), $mode, $discount, null, $structure, $min, $max, $discount_type );
		if ( empty( $health['sellable'] ) ) {
			$notices[] = __( 'This bundle is saved, but customers still cannot buy it:', 'simple-product-bundles' )
				. ' ' . implode( ' ', $health['checks']['bad'] );
		}
	}

	if ( $notices ) {
		set_transient(
			'spb_bundle_notice_' . $post_id,
			$notices,
			60
		);
	}
}

function spb_bundle_admin_notice() {
	if ( ! empty( $GLOBALS['post'] ) && 'product' === $GLOBALS['post']->post_type ) {
		$key     = 'spb_bundle_notice_' . $GLOBALS['post']->ID;
		$message = get_transient( $key );
		if ( $message ) {
			delete_transient( $key );
			$messages = is_array( $message ) ? $message : array( $message );
			echo '<div class="notice notice-warning is-dismissible"><p><strong>'
				. esc_html__( 'Bundle', 'simple-product-bundles' ) . ':</strong><br />';
			foreach ( $messages as $m ) {
				echo esc_html( $m ) . '<br />';
			}
			echo '</p></div>';
		}
	}
}

/* ==========================================================================
 * Admin: health AJAX (live "Ready to sell?" panel)
 * ========================================================================== */

function spb_bundle_health_ajax() {
	check_ajax_referer( 'spb_bundle_health', 'nonce' );

	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_send_json_error( array( 'message' => __( 'Not allowed.', 'simple-product-bundles' ) ) );
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
		wp_send_json_error( array( 'message' => __( 'Not allowed.', 'simple-product-bundles' ) ) );
	}

	$items = spb_bundle_normalise_items( isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : '[]' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$mode  = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'fixed';
	$mode  = in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';

	$structure = isset( $_POST['structure'] ) ? sanitize_key( wp_unslash( $_POST['structure'] ) ) : 'fixed';
	$structure = in_array( $structure, array( 'fixed', 'mix' ), true ) ? $structure : 'fixed';

	$discount_type = isset( $_POST['discount_type'] ) ? sanitize_key( wp_unslash( $_POST['discount_type'] ) ) : 'percent';
	$discount_type = in_array( $discount_type, array( 'percent', 'amount' ), true ) ? $discount_type : 'percent';

	$discount = isset( $_POST['discount'] ) ? (float) wp_unslash( $_POST['discount'] ) : 0;
	$discount = ( 'amount' === $discount_type ) ? max( 0.0, $discount ) : max( 0.0, min( 100.0, $discount ) );

	$min = isset( $_POST['min'] ) ? max( 1, (int) wp_unslash( $_POST['min'] ) ) : 2;
	$max = isset( $_POST['max'] ) ? max( 0, (int) wp_unslash( $_POST['max'] ) ) : 0;

	$form_price = null;
	if ( 'fixed' === $mode ) {
		$form_price = array(
			'regular' => isset( $_POST['regular_price'] ) ? sanitize_text_field( wp_unslash( $_POST['regular_price'] ) ) : '',
			'sale'    => isset( $_POST['sale_price'] ) ? sanitize_text_field( wp_unslash( $_POST['sale_price'] ) ) : '',
		);
	}

	$health = spb_bundle_health( $post_id, $items, $mode, $discount, $form_price, $structure, $min, $max, $discount_type );

	// Re-render the box so the client never has to interpret the structure.
	wp_send_json_success(
		array(
			'sellable'   => $health['sellable'],
			'html'       => spb_bundle_health_html( $health, $post_id ),
			'checks'     => $health['checks'],
			'preview'    => $health['preview'],
			'items'      => $health['items'],
			'sum'        => $health['sum'],
			'final'      => $health['final'],
			'sum_html'   => $health['sum'] > 0 ? wc_price( $health['sum'] ) : '',
			'final_html' => ( $health['sellable'] && $health['final'] > 0 ) ? wc_price( $health['final'] ) : '',
		)
	);
}

/* ==========================================================================
 * Admin: Bundles list column
 * ========================================================================== */

function spb_bundle_columns( $columns ) {
	$columns['spb_bundle'] = __( 'Bundle', 'simple-product-bundles' );
	return $columns;
}

function spb_bundle_column( $column, $post_id ) {
	if ( 'spb_bundle' !== $column ) {
		return;
	}
	if ( ! spb_bundle_flag_raw( $post_id ) && 'product_bundle' !== ( class_exists( 'WC_Product_Factory' ) ? WC_Product_Factory::get_product_type( $post_id ) : '' ) ) {
		echo '<span aria-hidden="true">&mdash;</span>';
		return;
	}
	$mode      = spb_bundle_mode( $post_id );
	$structure = spb_bundle_structure( $post_id );
	$items     = spb_bundle_items( $post_id );
	echo '<strong>' . esc_html( 'auto' === $mode ? __( 'Automatic', 'simple-product-bundles' ) : __( 'Fixed price', 'simple-product-bundles' ) ) . '</strong><br />';
	if ( 'mix' === $structure ) {
		echo esc_html__( 'Mix and match', 'simple-product-bundles' ) . '<br />';
	}
	echo esc_html(
		sprintf(
			/* translators: %d: number of products */
			_n( '%d product', '%d products', count( $items ), 'simple-product-bundles' ),
			count( $items )
		)
	);
	$health = spb_bundle_health( $post_id, $items, $mode, spb_bundle_discount( $post_id ), null, $structure, spb_bundle_min_qty( $post_id ), spb_bundle_max_qty( $post_id ), spb_bundle_discount_type( $post_id ) );
	if ( empty( $health['sellable'] ) ) {
		echo '<br /><span style="color:#b32d2e;font-weight:700;">&#10007; '
			. esc_html__( 'Cannot sell yet', 'simple-product-bundles' ) . '</span>';
	} else {
		echo '<br /><span style="color:#00752c;font-weight:700;">&#10003; '
			. esc_html__( 'Ready', 'simple-product-bundles' ) . '</span>';
	}
}

/* ==========================================================================
 * Admin: WooCommerce > Bundles  and  WooCommerce > Bundle Settings
 * ========================================================================== */

function spb_bundle_admin_menu_hooks() {
	add_action( 'admin_menu', 'spb_bundle_admin_menu', 60 );
	add_action( 'wp_ajax_spb_bundle_health', 'spb_bundle_health_ajax' );
}

function spb_bundle_admin_menu() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	add_submenu_page(
		'woocommerce',
		__( 'Bundles', 'simple-product-bundles' ),
		__( 'Bundles', 'simple-product-bundles' ),
		'manage_woocommerce',
		'spb-bundles',
		'spb_bundle_list_page'
	);
	add_submenu_page(
		'woocommerce',
		__( 'Bundle Settings', 'simple-product-bundles' ),
		__( 'Bundle Settings', 'simple-product-bundles' ),
		'manage_woocommerce',
		'spb-bundle-settings',
		'spb_bundle_settings_page'
	);
}

function spb_bundle_disabled_banner() {
	if ( ! spb_bundle_is_disabled() ) {
		return;
	}
	echo '<div class="notice notice-error"><p><strong>'
		. esc_html__( 'Bundle features are switched OFF.', 'simple-product-bundles' )
		. '</strong> '
		. esc_html__( 'Every bundle is currently behaving like an ordinary product. Turn them back on in Bundle Settings.', 'simple-product-bundles' )
		. '</p></div>';
}

/**
 * All bundle products, published or not. The flag meta is written for every
 * bundle (including migrated ones), so this stays the complete list.
 *
 * @return WP_Post[]
 */
function spb_bundle_all_bundle_posts() {
	$q = new WP_Query(
		array(
			'post_type'      => 'product',
			'post_status'    => array( 'publish', 'draft', 'pending', 'private' ),
			'posts_per_page' => -1,
			'meta_key'       => '_spb_bundle',
			'meta_value'     => 'yes',
			'orderby'        => 'title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		)
	);
	return $q->posts;
}

function spb_bundle_list_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'simple-product-bundles' ) );
	}
	spb_bundle_disabled_banner();
	$posts = spb_bundle_all_bundle_posts();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Bundles', 'simple-product-bundles' ); ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=spb-bundle-settings' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Bundle Settings', 'simple-product-bundles' ); ?></a>
			<a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=product' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Add New Bundle', 'simple-product-bundles' ); ?></a>
		</h1>

		<p class="description"><?php esc_html_e( 'Every product of the Product Bundle type, with a plain-English answer on whether customers can buy it right now.', 'simple-product-bundles' ); ?></p>

		<?php if ( empty( $posts ) ) : ?>
			<p><?php esc_html_e( 'No bundles yet. Open a product, choose "Product Bundle" in the Product Type dropdown, then open the Bundle tab.', 'simple-product-bundles' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Product', 'simple-product-bundles' ); ?></th>
						<th style="width:130px;"><?php esc_html_e( 'Pricing', 'simple-product-bundles' ); ?></th>
						<th style="width:90px;"><?php esc_html_e( 'Contents', 'simple-product-bundles' ); ?></th>
						<th style="width:130px;"><?php esc_html_e( 'Price', 'simple-product-bundles' ); ?></th>
						<th><?php esc_html_e( 'Status', 'simple-product-bundles' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $posts as $p ) : ?>
						<?php
						$pid       = (int) $p->ID;
						$mode      = spb_bundle_mode( $pid );
						$structure = spb_bundle_structure( $pid );
						$items     = spb_bundle_items( $pid );
						$health    = spb_bundle_health( $pid, $items, $mode, spb_bundle_discount( $pid ), null, $structure, spb_bundle_min_qty( $pid ), spb_bundle_max_qty( $pid ), spb_bundle_discount_type( $pid ) );
						$prod      = wc_get_product( $pid );
						?>
						<tr>
							<td>
								<strong><a href="<?php echo esc_url( get_edit_post_link( $pid ) ); ?>"><?php echo esc_html( get_the_title( $pid ) ); ?></a></strong>
								<?php $status_obj = get_post_status_object( $p->post_status ); ?>
								<?php if ( 'publish' !== $p->post_status ) : ?>
									<br /><span class="description"><?php echo esc_html( $status_obj && isset( $status_obj->label ) ? $status_obj->label : $p->post_status ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php echo 'auto' === $mode ? esc_html__( 'Automatic', 'simple-product-bundles' ) : esc_html__( 'Fixed price', 'simple-product-bundles' ); ?>
								<?php if ( 'mix' === $structure ) : ?>
									<br /><span class="description"><?php esc_html_e( 'Mix and match', 'simple-product-bundles' ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( sprintf( _n( '%d product', '%d products', count( $items ), 'simple-product-bundles' ), count( $items ) ) ); ?></td>
							<td><?php echo $prod ? wp_kses_post( $prod->get_price_html() ) : '&mdash;'; ?></td>
							<td>
								<?php if ( empty( $health['sellable'] ) ) : ?>
									<span style="color:#b32d2e;font-weight:700;">&#10007; <?php esc_html_e( 'Customers cannot buy this yet', 'simple-product-bundles' ); ?></span>
									<ul style="margin:4px 0 0 18px;padding:0;">
										<?php foreach ( $health['checks']['bad'] as $msg ) : ?>
											<li><?php echo esc_html( $msg ); ?></li>
										<?php endforeach; ?>
									</ul>
								<?php else : ?>
									<span style="color:#00752c;font-weight:700;">&#10003; <?php esc_html_e( 'Ready to sell', 'simple-product-bundles' ); ?></span>
									<?php if ( ! empty( $health['preview'] ) && isset( $health['preview']['final'] ) ) : ?>
										<br /><span class="description">
											<?php esc_html_e( 'Customer pays', 'simple-product-bundles' ); ?>
											<?php echo wp_kses_post( wc_price( $health['preview']['final'] ) ); ?>
										</span>
									<?php endif; ?>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
	</div>
	<?php
}

function spb_bundle_settings_page() {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( esc_html__( 'You do not have permission to view this page.', 'simple-product-bundles' ) );
	}

	$saved = false;
	if ( isset( $_POST['spb_bundle_settings_save'] ) ) {
		check_admin_referer( 'spb_bundle_settings_save' );

		if ( isset( $_POST['spb_bundle_disabled'] ) ) {
			update_option( 'spb_bundle_disabled', 1 );
		} else {
			delete_option( 'spb_bundle_disabled' );
		}

		$settings                     = spb_bundle_settings();
		$mode                         = isset( $_POST['default_mode'] ) ? sanitize_key( wp_unslash( $_POST['default_mode'] ) ) : 'fixed';
		$settings['default_mode']     = in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';
		$settings['default_discount'] = isset( $_POST['default_discount'] ) ? max( 0, min( 100, (float) wp_unslash( $_POST['default_discount'] ) ) ) : 0;

		$dtype                         = isset( $_POST['default_discount_type'] ) ? sanitize_key( wp_unslash( $_POST['default_discount_type'] ) ) : 'percent';
		$settings['default_discount_type'] = in_array( $dtype, array( 'percent', 'amount' ), true ) ? $dtype : 'percent';

		foreach ( array( 'show_contents', 'show_item_prices', 'warn_unsellable' ) as $key ) {
			$settings[ $key ] = isset( $_POST[ $key ] ) ? 'yes' : 'no';
		}
		update_option( 'spb_bundle_settings', $settings );

		$saved = true;
	}

	$settings = spb_bundle_settings();
	spb_bundle_disabled_banner();
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Bundle Settings', 'simple-product-bundles' ); ?></h1>

		<?php if ( $saved ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'simple-product-bundles' ); ?></p></div>
		<?php endif; ?>

		<p class="description"><?php esc_html_e( 'These are the defaults and switches for the whole shop. Most of the time you will not need to change anything here.', 'simple-product-bundles' ); ?></p>

		<form method="post">
			<?php wp_nonce_field( 'spb_bundle_settings_save' ); ?>

			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="spb_bundle_disabled"><?php esc_html_e( 'Turn bundles off completely', 'simple-product-bundles' ); ?></label></th>
					<td>
						<input type="checkbox" name="spb_bundle_disabled" id="spb_bundle_disabled" value="1" <?php checked( spb_bundle_is_disabled() ); ?> />
						<p class="description"><?php esc_html_e( 'Emergency switch. Every bundle goes back to behaving like an ordinary product. Nothing is deleted, and you can tick it again to restore everything.', 'simple-product-bundles' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_mode"><?php esc_html_e( 'Pricing used for a brand new bundle', 'simple-product-bundles' ); ?></label></th>
					<td>
						<select name="default_mode" id="default_mode">
							<option value="fixed" <?php selected( $settings['default_mode'], 'fixed' ); ?>><?php esc_html_e( 'I set the price myself', 'simple-product-bundles' ); ?></option>
							<option value="auto" <?php selected( $settings['default_mode'], 'auto' ); ?>><?php esc_html_e( 'Work it out from the products inside', 'simple-product-bundles' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Only applies to bundles you have not saved yet. Existing bundles keep the choice they already have.', 'simple-product-bundles' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_discount"><?php esc_html_e( 'Starting bundle discount', 'simple-product-bundles' ); ?></label></th>
					<td>
						<input type="number" step="0.1" min="0" max="100" name="default_discount" id="default_discount" value="<?php echo esc_attr( $settings['default_discount'] ); ?>" />
						<p class="description"><?php esc_html_e( 'Filled in for a brand new bundle that works its price out automatically. 0 means no discount.', 'simple-product-bundles' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_discount_type"><?php esc_html_e( 'Type of starting discount', 'simple-product-bundles' ); ?></label></th>
					<td>
						<select name="default_discount_type" id="default_discount_type">
							<option value="percent" <?php selected( $settings['default_discount_type'], 'percent' ); ?>><?php esc_html_e( 'Percentage off', 'simple-product-bundles' ); ?></option>
							<option value="amount" <?php selected( $settings['default_discount_type'], 'amount' ); ?>><?php esc_html_e( 'Fixed amount off', 'simple-product-bundles' ); ?></option>
						</select>
						<p class="description"><?php esc_html_e( 'Whether the starting discount above is a percentage of the added-up price or a straight amount taken off it.', 'simple-product-bundles' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'On the product page', 'simple-product-bundles' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="show_contents" value="1" <?php checked( $settings['show_contents'], 'yes' ); ?> />
							<?php esc_html_e( 'Show the "In this bundle" box listing the products inside', 'simple-product-bundles' ); ?>
						</label><br />
						<label>
							<input type="checkbox" name="show_item_prices" value="1" <?php checked( $settings['show_item_prices'], 'yes' ); ?> />
							<?php esc_html_e( "Show each product's own price inside that box", 'simple-product-bundles' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'The second option only has an effect when the bundle works its price out automatically.', 'simple-product-bundles' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Warnings for staff', 'simple-product-bundles' ); ?></th>
					<td>
						<label>
							<input type="checkbox" name="warn_unsellable" value="1" <?php checked( $settings['warn_unsellable'], 'yes' ); ?> />
							<?php esc_html_e( 'Warn me after saving if customers still cannot buy the bundle', 'simple-product-bundles' ); ?>
						</label>
						<p class="description"><?php esc_html_e( 'Shows a plain-English list of what is missing, such as no price or a product that is out of stock.', 'simple-product-bundles' ); ?></p>
					</td>
				</tr>
			</table>

			<p class="submit">
				<button type="submit" name="spb_bundle_settings_save" class="button button-primary"><?php esc_html_e( 'Save settings', 'simple-product-bundles' ); ?></button>
			</p>
		</form>

		<hr />

		<h2><?php esc_html_e( 'How to make a bundle', 'simple-product-bundles' ); ?></h2>
		<ol>
			<li><?php esc_html_e( 'Go to Products > Add New (or open a product you already sell).', 'simple-product-bundles' ); ?></li>
			<li><?php esc_html_e( 'Fill in the name, picture and description like any other product.', 'simple-product-bundles' ); ?></li>
			<li><?php esc_html_e( 'In the Product Data box, choose "Product Bundle" in the Product Type dropdown, then open the Bundle tab.', 'simple-product-bundles' ); ?></li>
			<li><?php esc_html_e( 'Press "+ Add another product" and search for each product that goes in the bundle.', 'simple-product-bundles' ); ?></li>
			<li><?php esc_html_e( 'Choose how it is priced - and whether customers get it fixed, can untick optional items, or build their own mix. The green box tells you whether customers can buy it.', 'simple-product-bundles' ); ?></li>
			<li><?php esc_html_e( 'Press Publish.', 'simple-product-bundles' ); ?></li>
		</ol>
		<p>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=spb-bundles' ) ); ?>"><?php esc_html_e( 'See all bundles', 'simple-product-bundles' ); ?></a>
		</p>
	</div>
	<?php
}

/* ==========================================================================
 * Hook registration
 * ========================================================================== */

function spb_bundle_hooks() {
	// Frontend: price / purchasable / stock / availability.
	add_filter( 'woocommerce_product_get_price', 'spb_bundle_get_price', 10, 2 );
	add_filter( 'woocommerce_get_price_html', 'spb_bundle_price_html', 10, 2 );
	add_filter( 'woocommerce_is_purchasable', 'spb_bundle_purchasable', 10, 2 );
	add_filter( 'woocommerce_product_is_in_stock', 'spb_bundle_in_stock', 10, 2 );
	add_filter( 'woocommerce_get_availability', 'spb_bundle_availability', 10, 2 );

	// The custom product type has no core template: render the standard simple
	// add-to-cart form for it (fires inside form.cart, with the quantity input
	// and the add-to-cart button).
	add_action( 'woocommerce_product_bundle_add_to_cart', 'woocommerce_simple_add_to_cart' );

	// Storefront assets (bundle product pages only).
	add_action( 'wp_enqueue_scripts', 'spb_frontend_assets' );

	// Contents block on the single product page (between excerpt and add-to-cart).
	add_action( 'woocommerce_single_product_summary', 'spb_bundle_render_contents', 25 );

	// Bundle identity: tag above the price, total + saving beside the button,
	// a button that says what it buys, and a notice that names the bundle.
	add_action( 'woocommerce_single_product_summary', 'spb_bundle_badge', 9 );
	add_action( 'woocommerce_before_add_to_cart_button', 'spb_bundle_cta_price', 10 );
	add_filter( 'woocommerce_product_single_add_to_cart_text', 'spb_bundle_button_text', 10, 2 );
	add_filter( 'woocommerce_product_add_to_cart_text', 'spb_bundle_button_text', 10, 2 );
	add_filter( 'wc_add_to_cart_message_html', 'spb_bundle_cart_message', 10, 3 );

	// Cart.
	add_filter( 'woocommerce_add_to_cart_validation', 'spb_bundle_validate_add', 10, 3 );
	add_filter( 'woocommerce_add_cart_item_data', 'spb_bundle_add_cart_item_data', 10, 4 );
	add_action( 'woocommerce_before_calculate_totals', 'spb_bundle_apply_cart_price', 10, 1 );
	add_action( 'woocommerce_check_cart_items', 'spb_bundle_check_cart', 20 );
	add_filter( 'woocommerce_get_item_data', 'spb_bundle_item_data', 10, 2 );

	// Coupons: honour the per-bundle exclusion toggle.
	add_filter( 'woocommerce_coupon_get_discount_amount', 'spb_coupon_discount_amount', 10, 5 );

	// Order.
	add_action( 'woocommerce_checkout_create_order_line_item', 'spb_bundle_order_item_meta', 10, 4 );

	// Contents stock (only acts when components manage stock - inert otherwise).
	add_action( 'woocommerce_payment_complete', 'spb_bundle_reduce_stock', 10 );
	add_action( 'woocommerce_order_status_processing', 'spb_bundle_reduce_stock', 10 );
	add_action( 'woocommerce_order_status_completed', 'spb_bundle_reduce_stock', 10 );
	add_action( 'woocommerce_order_status_on-hold', 'spb_bundle_reduce_stock', 10 );
	add_action( 'woocommerce_order_status_cancelled', 'spb_bundle_restore_stock', 10 );
	add_action( 'woocommerce_order_status_pending', 'spb_bundle_restore_stock', 10 );
	add_action( 'woocommerce_order_status_failed', 'spb_bundle_restore_stock', 10 );

	// Admin: the product editor.
	add_filter( 'woocommerce_product_data_tabs', 'spb_bundle_data_tab' );
	add_action( 'woocommerce_product_data_panels', 'spb_bundle_render_panel' );
	add_action( 'woocommerce_process_product_meta', 'spb_bundle_save', 30, 2 );
	add_action( 'admin_notices', 'spb_bundle_admin_notice' );
	add_action( 'admin_enqueue_scripts', 'spb_admin_assets' );

	// Admin: the Bundles list column.
	add_filter( 'manage_product_posts_columns', 'spb_bundle_columns' );
	add_action( 'manage_product_posts_custom_column', 'spb_bundle_column', 10, 2 );
}
