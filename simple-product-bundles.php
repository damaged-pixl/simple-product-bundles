<?php
/**
 * Plugin Name:       Product Bundles
 * Description:       Sell existing products together as one bundle: fixed or automatic (contents minus bundle discount) pricing, contents shown on the product page, contents availability enforced at every step, contents stock reduced on order. Free, self-contained alternative to the paid WooCommerce Product Bundles extension.
 * Version:           1.1.0
 * Author:            Bradley McLennan
 * Author URI:        mailto:hello@bmclennan.com
 * License:           GPL-2.0-or-later
 * Requires PHP:      8.0
 * Text Domain:       simple-product-bundles
 *
 * @package ProductBundles
 *
 * Design notes (verified against WooCommerce source, do not "simplify" the hooks):
 * - A bundle is a NORMAL simple product flagged with post meta _spb_bundle=yes.
 *   No custom product type is registered, so every existing integration
 *   (feeds, Elementor, snippets, import/export) keeps working unchanged.
 * - woocommerce_product_is_in_stock returning false for a broken bundle makes
 *   CORE's own WC_Cart::check_cart_item_stock() block cart + checkout with an
 *   error notice - no custom checkout blocking is needed or wanted.
 * - woocommerce_add_to_cart_validation gives the friendly add-time message.
 * - Prices: fixed mode uses the stored product price untouched. Auto mode
 *   computes sum(component prices x qty) minus _spb_bundle_discount% in
 *   woocommerce_before_calculate_totals by calling set_price() on the cart
 *   item's product object (the canonical WooCommerce pattern; WC_Cart_Totals
 *   reads $cart_item['data']->get_price() after this action fires).
 * - Nothing here ever writes to a product other than one flagged as a bundle.
 *
 * v1.1.0 - admin ease-of-use release. Frontend behaviour is UNCHANGED; this
 * release only adds admin UI:
 *   - a live "Ready to sell?" panel on the Bundle tab that answers, in plain
 *     English, whether customers can actually buy the bundle and what to fix;
 *   - per-item price + stock columns and a running total in the contents table;
 *   - one-click price presets and a "what the customer pays" preview;
 *   - a WooCommerce > Bundles list of every bundle with its health;
 *   - a WooCommerce > Bundle Settings page (defaults + the on/off switch).
 * The evaluation engine (spb_bundle_evaluate) is now shared by the storefront
 * checks and the admin panel, so the panel cannot disagree with the shop.
 */

defined( 'ABSPATH' ) || exit;

define( 'SPB_VERSION', '1.1.0' );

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
	spb_bundle_hooks();
}

function spb_bundle_wc_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p><strong>Product Bundles</strong> is inactive because WooCommerce is not available.</p></div>';
}

/* ==========================================================================
 * Settings (v1.1.0)
 * ========================================================================== */

function spb_bundle_setting_defaults() {
	return array(
		'default_mode'      => 'fixed',
		'default_discount'  => 0,
		'show_contents'     => 'yes',
		'show_item_prices'  => 'yes',
		'warn_unsellable'   => 'yes',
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
 * array<int,array{id:int,qty:int}> keyed merge, so a product picked twice is
 * merged rather than duplicated. Shared by the save handler and the admin
 * health panel so both see the same bundle.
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
		$id  = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
		$qty = isset( $row['qty'] ) ? max( 1, (int) $row['qty'] ) : 1;
		if ( $id <= 0 ) {
			continue;
		}
		$merged[ $id ] = ( isset( $merged[ $id ] ) ? $merged[ $id ] : 0 ) + $qty;
	}
	$items = array();
	foreach ( $merged as $id => $qty ) {
		$items[] = array(
			'id'  => (int) $id,
			'qty' => (int) $qty,
		);
	}
	return $items;
}

function spb_bundle_items( $post_id ) {
	$raw  = get_post_meta( $post_id, '_spb_bundle_items', true );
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
	return max( 0.0, min( 100.0, $discount ) );
}

/**
 * Is this product a bundle? Memoised per request - called from several
 * filters on every page load.
 */
function spb_is_bundle( $product ) {
	static $memo = array();
	if ( ! ( $product instanceof WC_Product ) ) {
		return false;
	}
	// Bundles are always simple products; a stale flag on another type is inert.
	if ( ! $product->is_type( 'simple' ) ) {
		return false;
	}
	$id = $product->get_id();
	if ( ! array_key_exists( $id, $memo ) ) {
		$memo[ $id ] = spb_bundle_flag_raw( $id );
	}
	return $memo[ $id ];
}

/* ==========================================================================
 * Status - the single source of truth for availability + pricing
 * ========================================================================== */

/**
 * Evaluate a bundle from a plain items list.
 *
 * This is the ONE evaluation used by the storefront (via spb_bundle_status)
 * and by the admin "Ready to sell?" panel, so the panel can never promise
 * something the shop will not do.
 *
 * @param array $items          Normalised items.
 * @param int   $bundle_qty     How many bundles the customer wants.
 * @param int   $context_post_id Product id of the bundle (self-reference check).
 * @param bool  $with_lines     Also return per-item detail (admin display).
 * @return array{ok:bool,priced:bool,sum:float,empty:bool,missing:array,reasons:array,lines:array}
 */
function spb_bundle_evaluate( $items, $bundle_qty = 1, $context_post_id = 0, $with_lines = false ) {
	$bundle_qty = max( 1, (int) $bundle_qty );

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
		$state['empty']    = true;
		$state['reasons'][] = __( 'This bundle has no products in it yet.', 'simple-product-bundles' );
		return $state;
	}

	$ok     = true;
	$priced = true;
	$sum    = 0.0;

	foreach ( $items as $it ) {
		$need = $it['qty'] * $bundle_qty;

		$line = $with_lines ? array(
			'id'          => (int) $it['id'],
			'qty'         => (int) $it['qty'],
			'name'        => '',
			'price_html'  => '',
			'stock_state' => '',
			'stock_text'  => '',
			'line'        => 0.0,
		) : null;

		// A bundle cannot contain itself.
		if ( $context_post_id && (int) $it['id'] === (int) $context_post_id ) {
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

		$comp = wc_get_product( $it['id'] );

		if ( ! $comp || 'trash' === $comp->get_status() ) {
			$ok      = false;
			$priced  = false; // cannot price a bundle with a missing component.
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
		if ( spb_is_bundle( $comp ) ) {
			$ok      = false;
			$priced  = false;
			$state['reasons'][] = sprintf(
				/* translators: %s: product name */
				__( 'Bundle contains "%s", which is itself a bundle.', 'simple-product-bundles' ),
				$comp->get_name()
			);
			if ( $with_lines ) {
				$line['name']        = $comp->get_name();
				$line['stock_state'] = 'bad';
				$line['stock_text']  = __( 'Is a bundle', 'simple-product-bundles' );
				$state['lines'][]    = $line;
			}
			continue;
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
			$sum += (float) $price * $it['qty'];
		}

		if ( $with_lines ) {
			$line['name']        = $comp->get_name();
			$line['price_html']  = $comp->get_price_html();
			$line['stock_state'] = $stock_state;
			$line['stock_text']  = $stock_text;
			$line['line']        = ( '' === $price || null === $price ) ? 0.0 : (float) $price * $it['qty'];
			$state['lines'][]    = $line;
		}
	}

	$state['ok']     = $ok;
	$state['priced'] = $priced;
	$state['sum']    = $sum;

	return $state;
}

/**
 * Evaluate a bundle product from its stored meta (storefront path).
 *
 * @param WC_Product $product    Bundle product.
 * @param int        $bundle_qty How many bundles the customer wants.
 * @return array{ok:bool,priced:bool,sum:float,empty:bool,missing:array,reasons:array,lines:array}
 */
function spb_bundle_status( $product, $bundle_qty = 1 ) {
	static $cache = array();

	$bundle_qty = max( 1, (int) $bundle_qty );
	$cache_key  = $product->get_id() . '|' . $bundle_qty;
	if ( isset( $cache[ $cache_key ] ) ) {
		return $cache[ $cache_key ];
	}

	$items = spb_bundle_items( $product->get_id() );
	$state = spb_bundle_evaluate( $items, $bundle_qty, $product->get_id() );

	return $cache[ $cache_key ] = $state;
}

/**
 * Final per-bundle price in auto mode (raw, tax context matches components).
 *
 * @return float|null Null when any component has no price.
 */
function spb_bundle_final_price( $product ) {
	$st = spb_bundle_status( $product );
	if ( ! $st['priced'] ) {
		return null;
	}
	$discount = spb_bundle_discount( $product->get_id() );
	$final    = $st['sum'] * ( 1 - ( $discount / 100 ) );
	return $final;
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
 * Build the admin health report for a bundle as it currently stands in the
 * edit form (so staff see problems BEFORE saving).
 *
 * @param int         $post_id      Product id (0 for a brand new product).
 * @param array       $items        Normalised items.
 * @param string      $mode         'fixed' | 'auto'.
 * @param float       $discount     Discount percent (auto mode).
 * @param array|null  $form_price   array('regular'=>?string,'sale'=>?string) from the form, or null to read the saved product.
 * @return array{sellable:bool,checks:array,preview:array,items:array,sum:float,discount:float,final:float,saving:float}
 */
function spb_bundle_health( $post_id, $items, $mode, $discount, $form_price = null ) {
	$mode     = in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';
	$discount = max( 0.0, min( 100.0, (float) $discount ) );

	$st   = spb_bundle_evaluate( $items, 1, $post_id, true );
	$ok   = $st['ok'];
	$bad  = array();
	$warn = array();
	$good = array();

	// 1. Contents.
	if ( $st['empty'] ) {
		$bad[] = __( 'No products in the bundle yet. Use "+ Add another product" below.', 'simple-product-bundles' );
	} elseif ( count( $items ) < 2 ) {
		$warn[] = __( 'Only one product in the list. A bundle usually has two or more.', 'simple-product-bundles' );
		$good[] = sprintf(
			/* translators: %d: number of products */
			_n( '%d product in the bundle', '%d products in the bundle', count( $items ), 'simple-product-bundles' ),
			count( $items )
		);
	} else {
		$good[] = sprintf(
			/* translators: %d: number of products */
			_n( '%d product in the bundle', '%d products in the bundle', count( $items ), 'simple-product-bundles' ),
			count( $items )
		);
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

	// 4. Price.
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
			$final   = $sum * ( 1 - ( $discount / 100 ) );
			$saving  = $sum - $final;
			$good[]  = sprintf(
				/* translators: 1: combined price 2: discount percent */
				__( 'The products add up to %1$s, minus a %2$s%% bundle discount.', 'simple-product-bundles' ),
				wp_strip_all_tags( wc_price( $sum ) ),
				wc_format_localized_decimal( $discount )
			);
			$preview = array(
				'kind'    => 'auto',
				'sum'     => $sum,
				'final'   => $final,
				'saving'  => $saving,
				'discount'=> $discount,
			);
		}
	} else {
		if ( null === $regular || $regular <= 0 ) {
			$bad[] = __( 'No price set. Press "Set the price now" below - a bundle cannot be sold without a price.', 'simple-product-bundles' );
		} else {
			$good[] = sprintf(
				/* translators: %s: price */
				__( 'Price set: %s', 'simple-product-bundles' ),
				wp_strip_all_tags( wc_price( $regular ) )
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
		$p = $h['preview'];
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
 * Return the live computed price for view context; '0' when it cannot be
 * computed (such a bundle is never purchasable - see spb_bundle_purchasable).
 * Edit context is untouched (WC_Data only filters 'view'), so the admin price
 * field stays empty and the stored value never lies.
 */
function spb_bundle_get_price( $price, $product ) {
	if ( ! spb_is_bundle( $product ) || 'auto' !== spb_bundle_mode( $product->get_id() ) ) {
		return $price;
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
	$final    = $discount > 0 ? $sum * ( 1 - ( $discount / 100 ) ) : $sum;

	if ( $discount > 0 && $final < $sum ) {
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
 * Frontend: contents block on the product page
 * ========================================================================== */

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

	$items = spb_bundle_items( $product->get_id() );
	$mode  = spb_bundle_mode( $product->get_id() );
	$st    = spb_bundle_status( $product );
	$show_prices = ( 'yes' === spb_bundle_setting( 'show_item_prices' ) );

	static $css_printed = false;
	if ( ! $css_printed ) {
		$css_printed = true;
		echo '<style>'
			. '.spb-bundle-contents{border:1px solid #e3e3e3;border-radius:6px;padding:12px 14px;margin:0 0 18px;background:#fff}'
			. '.spb-bundle-contents h2{font-size:1.05em;margin:0 0 8px;padding:0;border:0}'
			. 'ul.spb-bundle-items{list-style:none;margin:0;padding:0}'
			. '.spb-bundle-items li{display:flex;align-items:center;gap:10px;padding:7px 0;border-top:1px solid #f0f0f0;font-size:.95em}'
			. '.spb-bundle-items li:first-child{border-top:0}'
			. '.spb-bundle-items li img{width:44px;height:44px;object-fit:contain;flex:0 0 auto;background:#fafafa;border-radius:4px}'
			. '.spb-bundle-items li a{flex:1 1 auto}'
			. '.spb-bundle-qty{color:#666;white-space:nowrap}'
			. '.spb-bundle-item-price{margin-left:auto;white-space:nowrap;font-weight:600}'
			. '.spb-bundle-unavailable{color:#b32d2e;font-weight:600;margin:8px 0 0}'
			. '</style>';
	}

	echo '<div class="spb-bundle-contents">';
	echo '<h2>' . esc_html__( 'In this bundle', 'simple-product-bundles' ) . '</h2>';

	if ( empty( $items ) ) {
		echo '<p class="spb-bundle-unavailable">' . esc_html__( 'This bundle is not yet available.', 'simple-product-bundles' ) . '</p>';
		echo '</div>';
		return;
	}

	echo '<ul class="spb-bundle-items">';
	foreach ( $items as $it ) {
		$comp = wc_get_product( $it['id'] );
		if ( ! $comp ) {
			continue;
		}
		echo '<li>';

		$thumb_id = get_post_thumbnail_id( $it['id'] );
		if ( $thumb_id ) {
			$src = wp_get_attachment_image_url( $thumb_id, 'woocommerce_thumbnail' );
			if ( $src ) {
				echo '<img src="' . esc_url( $src ) . '" alt="" loading="lazy" />';
			}
		}

		echo '<a href="' . esc_url( $comp->get_permalink() ) . '">' . esc_html( $comp->get_name() ) . '</a>';

		if ( $it['qty'] > 1 ) {
			echo ' <span class="spb-bundle-qty">&times; ' . (int) $it['qty'] . '</span>';
		}

		if ( $show_prices && 'auto' === $mode && '' !== $comp->get_price() ) {
			// Show each component exactly as it displays on its own page
			// (handles the store's tax display settings and sale prices).
			echo '<span class="spb-bundle-item-price">' . wp_kses_post( $comp->get_price_html() ) . '</span>';
		}

		echo '</li>';
	}
	echo '</ul>';

	$blocked = ! $st['ok'] || ( 'auto' === $mode && ! $st['priced'] );
	if ( $blocked ) {
		$avail = spb_bundle_availability( array( 'availability' => '', 'class' => '' ), $product );
		echo '<p class="spb-bundle-unavailable">' . esc_html( $avail['availability'] ) . '</p>';
	}

	echo '</div>';
}

/* ==========================================================================
 * Frontend: cart / checkout
 * ========================================================================== */

function spb_bundle_validate_add( $passed, $product_id, $quantity ) {
	if ( ! $passed ) {
		return $passed;
	}
	$product = wc_get_product( $product_id );
	if ( ! $product || ! spb_is_bundle( $product ) ) {
		return $passed;
	}
	$st = spb_bundle_status( $product, $quantity );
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
 * Auto pricing in the cart. Canonical pattern: set the price on the cart
 * item's product object before totals run (WC_Cart_Totals reads
 * $cart_item['data']->get_price() after this action).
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
		$final = spb_bundle_final_price( $p );
		if ( null !== $final ) {
			$p->set_price( $final );
		}
	}
}

/**
 * Re-validate every bundle in the cart when the cart is checked (cart page
 * load and again during checkout validation). A bundle whose contents are no
 * longer sellable is removed with a clear notice - the same pattern core uses
 * for deleted products (WC_Cart::check_cart_item_validity).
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
		$qty    = isset( $cart_item['quantity'] ) ? max( 1, (int) $cart_item['quantity'] ) : 1;
		$st     = spb_bundle_status( $p, $qty );
		$mode   = spb_bundle_mode( $p->get_id() );
		$broken = ! $st['ok'] || ( 'auto' === $mode && ! $st['priced'] );
		if ( $broken ) {
			$cart->set_quantity( $cart_item_key, 0 );
			wc_add_notice( spb_bundle_error_text( $p, $st ), 'error' );
		}
	}
}

/**
 * Show the contents under the line item in cart, checkout and (via the
 * checkout hook below) on the order itself.
 */
function spb_bundle_item_data( $data, $cart_item ) {
	if ( empty( $cart_item['data'] ) || ! ( $cart_item['data'] instanceof WC_Product ) ) {
		return $data;
	}
	$p = $cart_item['data'];
	if ( spb_is_bundle( $p ) ) {
		$data[] = array(
			'key'   => __( 'Bundle contents', 'simple-product-bundles' ),
			'value' => spb_bundle_contents_text( $p ),
		);
	}
	return $data;
}

function spb_bundle_order_item_meta( $item, $cart_item_key, $values, $order ) {
	if ( empty( $values['data'] ) || ! ( $values['data'] instanceof WC_Product ) ) {
		return;
	}
	$p = $values['data'];
	if ( spb_is_bundle( $p ) ) {
		$item->add_meta_data( __( 'Bundle contents', 'simple-product-bundles' ), spb_bundle_contents_text( $p ), true );
	}
}

/**
 * Plain-text contents list: "Product A x1, Product B x2".
 */
function spb_bundle_contents_text( $product ) {
	$parts = array();
	foreach ( spb_bundle_items( $product->get_id() ) as $it ) {
		$comp = wc_get_product( $it['id'] );
		if ( ! $comp ) {
			continue;
		}
		$name = $comp->get_name();
		if ( $it['qty'] > 1 ) {
			$name .= ' x' . (int) $it['qty'];
		}
		$parts[] = $name;
	}
	return implode( ', ', $parts );
}

/* ==========================================================================
 * Stock: reduce contents on paid/processing, restore on cancel
 * ========================================================================== */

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
		$amounts    = array();
		foreach ( spb_bundle_items( $product->get_id() ) as $it ) {
			$comp = wc_get_product( $it['id'] );
			if ( ! $comp || ! $comp->managing_stock() ) {
				continue;
			}
			$need = $it['qty'] * $bundle_qty;
			$new  = wc_update_product_stock( $comp, $need, 'decrease' );
			if ( is_wp_error( $new ) || false === $new ) {
				continue;
			}
			$amounts[ $it['id'] ] = ( isset( $amounts[ $it['id'] ] ) ? $amounts[ $it['id'] ] : 0 ) + $need;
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
 * Admin: Product Data tab
 * ========================================================================== */

function spb_bundle_data_tab( $tabs ) {
	$tabs['spb_bundle'] = array(
		'label'    => __( 'Bundle', 'simple-product-bundles' ),
		'target'   => 'spb_bundle_data',
		'class'    => array( 'show_if_simple' ),
		'priority' => 25,
	);
	return $tabs;
}

function spb_bundle_render_row( $idx, $row, $post_id, $template = false, $line = null ) {
	$id   = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
	$qty  = isset( $row['qty'] ) ? max( 1, (int) $row['qty'] ) : 1;
	$price_html = ( $line && isset( $line['price_html'] ) ) ? $line['price_html'] : '';
	$stock_text = ( $line && isset( $line['stock_text'] ) ) ? $line['stock_text'] : '';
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
	$post_id = ( $post instanceof WP_Post ) ? $post->ID : 0;

	$flag     = $post_id ? spb_bundle_flag_raw( $post_id ) : false;
	$mode     = $post_id ? spb_bundle_mode( $post_id ) : spb_bundle_setting( 'default_mode' );
	$discount = $post_id ? spb_bundle_discount( $post_id ) : (float) spb_bundle_setting( 'default_discount' );
	$items    = $post_id ? spb_bundle_items( $post_id ) : array();

	$health = spb_bundle_health(
		$post_id,
		$items,
		$mode,
		$discount,
		null
	);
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

		<div class="options_group">
			<p class="form-field spb-bundle-flag-field">
				<label for="spb_bundle_flag"><?php esc_html_e( 'Bundle product', 'simple-product-bundles' ); ?></label>
				<input type="checkbox" name="spb_bundle_flag" id="spb_bundle_flag" value="1" <?php checked( $flag ); ?> />
				<span class="description"><?php esc_html_e( 'Tick this to sell several products together as one package. The customer adds the whole bundle as a single item in the basket.', 'simple-product-bundles' ); ?></span>
			</p>
		</div>

		<div class="spb-bundle-config"<?php echo $flag ? '' : ' style="display:none"'; ?>>

			<div class="spb-steps">
				<strong><?php esc_html_e( 'How to build a bundle:', 'simple-product-bundles' ); ?></strong>
				<ol>
					<li><?php esc_html_e( 'Tick "Bundle product" above.', 'simple-product-bundles' ); ?></li>
					<li><?php esc_html_e( 'Add the products you want to sell together.', 'simple-product-bundles' ); ?></li>
					<li><?php esc_html_e( 'Pick how it is priced, then press Publish.', 'simple-product-bundles' ); ?></li>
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
					<span class="description"><?php esc_html_e( 'How much less than the added-up price the customer pays. 0 means no discount.', 'simple-product-bundles' ); ?></span>
				</p>
			</div>

			<div class="options_group">
				<p class="form-field"><label><?php esc_html_e( "What's in the bundle", 'simple-product-bundles' ); ?></label></p>

				<table class="widefat striped spb-bundle-items-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Product', 'simple-product-bundles' ); ?></th>
							<th style="width:74px;"><?php esc_html_e( 'How many', 'simple-product-bundles' ); ?></th>
							<th style="width:106px;"><?php esc_html_e( 'Price', 'simple-product-bundles' ); ?></th>
							<th style="width:104px;"><?php esc_html_e( 'In stock', 'simple-product-bundles' ); ?></th>
							<th style="width:46px;"><span class="screen-reader-text"><?php esc_html_e( 'Remove', 'simple-product-bundles' ); ?></span></th>
						</tr>
					</thead>
					<tbody id="spb-bundle-items-rows">
						<?php foreach ( $items as $i => $row ) : ?>
							<?php spb_bundle_render_row( $i, $row, $post_id, false, isset( $lines_by_id[ $row['id'] ] ) ? $lines_by_id[ $row['id'] ] : null ); ?>
						<?php endforeach; ?>
					</tbody>
					<tfoot>
						<tr class="spb-bundle-totals">
							<th colspan="2"><?php esc_html_e( 'Added up:', 'simple-product-bundles' ); ?></th>
							<th class="spb-total-sum"><?php echo $health['sum'] > 0 ? wp_kses_post( wc_price( $health['sum'] ) ) : '&mdash;'; ?></th>
							<th class="spb-total-final" colspan="2"><?php echo $health['sellable'] && $health['final'] > 0 ? wp_kses_post( wc_price( $health['final'] ) ) : '&mdash;'; ?></th>
						</tr>
					</tfoot>
				</table>

				<p style="margin-top:8px;">
					<button type="button" class="button button-primary" id="spb-bundle-add-row">+ <?php esc_html_e( 'Add another product', 'simple-product-bundles' ); ?></button>
				</p>
				<p class="description"><?php esc_html_e( 'Start typing a product name and pick it from the list. Use "How many" if the bundle should contain more than one of the same thing.', 'simple-product-bundles' ); ?></p>

				<script type="text/template" id="spb-bundle-row-tpl"><?php spb_bundle_render_row( '__IDX__', array( 'id' => 0, 'qty' => 1 ), $post_id, true ); ?></script>
			</div>

		</div>
	</div>
	<?php
}

/**
 * Save. Only runs on a genuine classic product-meta save (nonce-verified by
 * us as well as core), so REST writes, quick edits and bulk edits can never
 * touch bundle meta.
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

	if ( empty( $_POST['spb_bundle_flag'] ) ) {
		delete_post_meta( $post_id, '_spb_bundle' );
		delete_post_meta( $post_id, '_spb_bundle_items' );
		delete_post_meta( $post_id, '_spb_bundle_mode' );
		delete_post_meta( $post_id, '_spb_bundle_discount' );
		return;
	}

	$mode = isset( $_POST['spb_bundle_mode'] ) ? sanitize_key( wp_unslash( $_POST['spb_bundle_mode'] ) ) : 'fixed';
	$mode = in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';

	$discount = isset( $_POST['spb_bundle_discount'] ) ? (float) wp_unslash( $_POST['spb_bundle_discount'] ) : 0;
	$discount = max( 0.0, min( 100.0, $discount ) );

	$validated = array();
	$skipped   = array();
	$raw       = isset( $_POST['spb_bundle_items'] ) ? wp_unslash( $_POST['spb_bundle_items'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized

	if ( is_array( $raw ) ) {
		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$id  = isset( $row['id'] ) ? absint( $row['id'] ) : 0;
			$qty = isset( $row['qty'] ) ? max( 1, (int) $row['qty'] ) : 1;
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
				$validated[ $id ] += $qty;
			} else {
				$validated[ $id ] = $qty;
			}
		}
	}

	$items_out = array();
	foreach ( $validated as $id => $qty ) {
		$items_out[] = array(
			'id'  => (int) $id,
			'qty' => (int) $qty,
		);
	}

	update_post_meta( $post_id, '_spb_bundle', 'yes' );
	update_post_meta( $post_id, '_spb_bundle_items', $items_out );
	update_post_meta( $post_id, '_spb_bundle_mode', $mode );
	update_post_meta( $post_id, '_spb_bundle_discount', $discount );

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
		$health = spb_bundle_health( $post_id, spb_bundle_normalise_items( $items_out ), $mode, $discount, null );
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

	if ( ! current_user_can( 'edit_products' ) ) {
		wp_send_json_error( array( 'message' => __( 'Not allowed.', 'simple-product-bundles' ) ) );
	}

	$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
	if ( $post_id && ! current_user_can( 'edit_post', $post_id ) ) {
		wp_send_json_error( array( 'message' => __( 'Not allowed.', 'simple-product-bundles' ) ) );
	}

	$items    = spb_bundle_normalise_items( isset( $_POST['items'] ) ? wp_unslash( $_POST['items'] ) : '[]' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	$mode     = isset( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : 'fixed';
	$discount = isset( $_POST['discount'] ) ? (float) wp_unslash( $_POST['discount'] ) : 0;

	$form_price = null;
	if ( 'fixed' === $mode ) {
		$form_price = array(
			'regular' => isset( $_POST['regular_price'] ) ? sanitize_text_field( wp_unslash( $_POST['regular_price'] ) ) : '',
			'sale'    => isset( $_POST['sale_price'] ) ? sanitize_text_field( wp_unslash( $_POST['sale_price'] ) ) : '',
		);
	}

	$health = spb_bundle_health( $post_id, $items, $mode, $discount, $form_price );

	// Re-render the box so the client never has to interpret the structure.
	wp_send_json_success(
		array(
			'sellable'  => $health['sellable'],
			'html'      => spb_bundle_health_html( $health, $post_id ),
			'checks'    => $health['checks'],
			'preview'   => $health['preview'],
			'items'     => $health['items'],
			'sum'       => $health['sum'],
			'final'     => $health['final'],
			'sum_html'  => $health['sum'] > 0 ? wc_price( $health['sum'] ) : '',
			'final_html'=> ( $health['sellable'] && $health['final'] > 0 ) ? wc_price( $health['final'] ) : '',
		)
	);
}

function spb_bundle_admin_js() {
	$screen = get_current_screen();
	if ( ! $screen || 'product' !== $screen->post_type ) {
		return;
	}
	$post_id = ( isset( $GLOBALS['post'] ) && $GLOBALS['post'] instanceof WP_Post ) ? (int) $GLOBALS['post']->ID : 0;
	?>
	<style>
		.spb-steps{background:#f6f7f7;border:1px solid #dcdcde;border-radius:6px;padding:10px 14px;margin:0 0 14px}
		.spb-steps ol{margin:6px 0 0 18px;padding:0}
		.spb-steps li{margin:3px 0}
		.spb-health{border:1px solid #dcdcde;border-radius:6px;padding:12px 14px;margin:0 0 16px;background:#fff}
		.spb-health-ok{border-left:6px solid #00a32a}
		.spb-health-bad{border-left:6px solid #d63638}
		.spb-health-title{font-size:15px;font-weight:700;margin:0 0 8px}
		.spb-health-ok .spb-health-title{color:#00752c}
		.spb-health-bad .spb-health-title{color:#b32d2e}
		.spb-health-list{list-style:none;margin:0 0 8px;padding:0}
		.spb-health-list li{margin:5px 0;line-height:1.45}
		.spb-health-icon{display:inline-block;width:1.2em;font-weight:700}
		.spb-c-bad{color:#b32d2e}
		.spb-c-warn{color:#8a6d1d}
		.spb-c-good{color:#00752c}
		.spb-health-preview{background:#f6f7f7;border-radius:4px;padding:8px 10px;margin:0 0 8px;font-size:14px}
		.spb-health-saving{color:#00752c;font-size:13px}
		.spb-health-actions{margin:0;display:flex;gap:6px;flex-wrap:wrap}
		.spb-price-display{display:inline-block;margin-right:8px;font-weight:700}
		.spb-price-missing{color:#b32d2e;font-weight:700}
		.spb-presets{display:inline-block;margin-left:8px}
		.spb-presets .button{margin-right:4px}
		.spb-bundle-totals th{font-weight:700}
		.spb-stock-out,.spb-stock-bad{color:#b32d2e;font-weight:600}
		.spb-stock-low{color:#8a6d1d;font-weight:600}
		.spb-stock-in{color:#00752c}
		.spb-health-busy{opacity:.6}
		@keyframes spb-flash{0%{background:#fff5c2}100%{background:#fff}}
		.spb-health.spb-flash{animation:spb-flash 1.2s ease-out 2}
		#spb_bundle_data .spb-bundle-items-table td{vertical-align:middle}
	</style>
	<script>
	(function ($) {
		'use strict';
		if (!$('#spb_bundle_data').length) { return; }

		var seq = 0;
		var timer = null;
		var busy = false;
		var config = {
			postId: <?php echo (int) $post_id; ?>,
			nonce: <?php echo wp_json_encode( wp_create_nonce( 'spb_bundle_health' ) ); ?>,
			ajaxUrl: <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>
		};

		function nextIdx() { seq++; return 'r' + Date.now() + '_' + seq; }

		function isBundle() { return $('#spb_bundle_flag').is(':checked'); }
		function mode() { return $('#spb_bundle_mode').val() === 'auto' ? 'auto' : 'fixed'; }

		function collectItems() {
			var items = [];
			$('#spb-bundle-items-rows tr').each(function () {
				var id = parseInt($(this).find('select').val(), 10) || 0;
				var qty = parseInt($(this).find('.spb-bundle-qty-input').val(), 10) || 1;
				if (id > 0) { items.push({ id: id, qty: qty }); }
			});
			return items;
		}

		function toggleRows() {
			var m = mode();
			$('.spb-bundle-discount-row').toggle(m === 'auto');
			$('.spb-bundle-price-row').toggle(m === 'fixed');
			var help = m === 'auto'
				? 'The price is the products added up, minus a discount. Leave the Price box empty.'
				: 'You type the price yourself in the Price box below. Good for Google Shopping and for anything you want to price as a deal.';
			$('.spb-mode-help').text(help);
		}

		function fillCells(data) {
			var byId = {};
			(data.items || []).forEach(function (it) { byId[it.id] = it; });
			$('#spb-bundle-items-rows tr').each(function () {
				var id = parseInt($(this).attr('data-comp-id'), 10) || 0;
				var $tr = $(this);
				if (!byId[id]) {
					$tr.find('.spb-cell-price').text('');
					$tr.find('.spb-cell-stock').text('').removeClass('spb-stock-in spb-stock-low spb-stock-out spb-stock-bad spb-stock-none');
					return;
				}
				var it = byId[id];
				$tr.find('.spb-cell-price').html(it.price_html || '');
				$tr.find('.spb-cell-stock')
					.text(it.stock_text || '')
					.removeClass('spb-stock-in spb-stock-low spb-stock-out spb-stock-bad spb-stock-none')
					.addClass('spb-stock-' + (it.stock_state || 'none'));
			});
			var sum = (data.sum_html && data.sum > 0) ? data.sum_html : '&mdash;';
			var fin = (data.sellable && data.final_html && data.final > 0) ? data.final_html : '&mdash;';
			$('.spb-total-sum').html(sum);
			$('.spb-total-final').html(fin);
		}

		function refresh() {
			if (!isBundle()) { return; }
			if (timer) { clearTimeout(timer); }
			timer = setTimeout(function () {
				if (busy) { return; }
				busy = true;
				$('#spb-bundle-health').addClass('spb-health-busy');
				$.post(config.ajaxUrl, {
					action: 'spb_bundle_health',
					nonce: config.nonce,
					post_id: config.postId,
					flag: 1,
					mode: mode(),
					discount: parseFloat($('#spb_bundle_discount').val()) || 0,
					items: JSON.stringify(collectItems()),
					regular_price: ($('[name=_regular_price]').val() || ''),
					sale_price: ($('[name=_sale_price]').val() || '')
				}).done(function (res) {
					if (res && res.success && res.data) {
						$('.spb-health-wrap').html(res.data.html);
						fillCells(res.data);
					}
				}).always(function () {
					busy = false;
				});
			}, 350);
		}

		$(document).on('change', '#spb_bundle_flag', function () {
			$('.spb-bundle-config').toggle(this.checked);
			if (this.checked) { refresh(); }
		});
		$(document).on('change', '#spb_bundle_mode', function () { toggleRows(); refresh(); });
		$(document).on('input change', '#spb_bundle_discount, .spb-bundle-qty-input, [name=_regular_price], [name=_sale_price]', refresh);
		$(document).on('change', '#spb-bundle-items-rows select', refresh);

		$(document).on('click', '#spb-bundle-add-row', function () {
			var html = $('#spb-bundle-row-tpl').html().replace(/__IDX__/g, nextIdx());
			$('#spb-bundle-items-rows').append(html);
			$(document.body).trigger('wc-enhanced-select-init');
			refresh();
		});
		$(document).on('click', '.spb-bundle-row-remove', function () {
			$(this).closest('tr').remove();
			refresh();
		});

		$(document).on('click', '.spb-preset', function () {
			$('#spb_bundle_discount').val($(this).data('val')).trigger('change');
		});

		$(document).on('click', '.spb-goto-price', function () {
			var $li = $('ul.wc-tabs li.general_options');
			if ($li.length) { $li.find('a').trigger('click'); }
			var $f = $('[name=_regular_price]');
			if ($f.length) {
				$f.focus();
				if ($f[0].scrollIntoView) { $f[0].scrollIntoView({ block: 'center' }); }
			}
		});

		// "Show me what to fix": pull the answer box into view and flash it.
		$(document).on('click', '.spb-fix-first', function () {
			var $box = $('#spb-bundle-health');
			if (!$box.length) { return; }
			if ($box[0].scrollIntoView) { $box[0].scrollIntoView({ block: 'center' }); }
			$box.removeClass('spb-flash');
			void $box[0].offsetWidth;
			$box.addClass('spb-flash');
		});

		toggleRows();
		refresh();
	})(jQuery);
	</script>
	<?php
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
	if ( ! spb_bundle_flag_raw( $post_id ) ) {
		echo '<span aria-hidden="true">&mdash;</span>';
		return;
	}
	$mode  = spb_bundle_mode( $post_id );
	$items = spb_bundle_items( $post_id );
	echo '<strong>' . esc_html( 'auto' === $mode ? __( 'Automatic', 'simple-product-bundles' ) : __( 'Fixed price', 'simple-product-bundles' ) ) . '</strong><br />';
	echo esc_html(
		sprintf(
			/* translators: %d: number of products */
			_n( '%d product', '%d products', count( $items ), 'simple-product-bundles' ),
			count( $items )
		)
	);
	$health = spb_bundle_health( $post_id, $items, $mode, spb_bundle_discount( $post_id ), null );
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
 * All bundle products, published or not.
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

		<p class="description"><?php esc_html_e( 'Every product that has been ticked as a bundle, with a plain-English answer on whether customers can buy it right now.', 'simple-product-bundles' ); ?></p>

		<?php if ( empty( $posts ) ) : ?>
			<p><?php esc_html_e( 'No bundles yet. Open a product, go to the Bundle tab and tick "Bundle product".', 'simple-product-bundles' ); ?></p>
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
						$pid    = (int) $p->ID;
						$mode   = spb_bundle_mode( $pid );
						$items  = spb_bundle_items( $pid );
						$health = spb_bundle_health( $pid, $items, $mode, spb_bundle_discount( $pid ), null );
						$prod   = wc_get_product( $pid );
						?>
						<tr>
							<td>
								<strong><a href="<?php echo esc_url( get_edit_post_link( $pid ) ); ?>"><?php echo esc_html( get_the_title( $pid ) ); ?></a></strong>
								<?php $status_obj = get_post_status_object( $p->post_status ); ?>
								<?php if ( 'publish' !== $p->post_status ) : ?>
									<br /><span class="description"><?php echo esc_html( $status_obj && isset( $status_obj->label ) ? $status_obj->label : $p->post_status ); ?></span>
								<?php endif; ?>
							</td>
							<td><?php echo 'auto' === $mode ? esc_html__( 'Automatic', 'simple-product-bundles' ) : esc_html__( 'Fixed price', 'simple-product-bundles' ); ?></td>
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

		$settings             = spb_bundle_settings();
		$mode                 = isset( $_POST['default_mode'] ) ? sanitize_key( wp_unslash( $_POST['default_mode'] ) ) : 'fixed';
		$settings['default_mode']     = in_array( $mode, array( 'fixed', 'auto' ), true ) ? $mode : 'fixed';
		$settings['default_discount'] = isset( $_POST['default_discount'] ) ? max( 0, min( 100, (float) wp_unslash( $_POST['default_discount'] ) ) ) : 0;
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
						<p class="description"><?php esc_html_e( 'Percentage filled in for a brand new bundle that works its price out automatically. 0 means no discount.', 'simple-product-bundles' ); ?></p>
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
			<li><?php esc_html_e( 'In the Product Data box, open the Bundle tab and tick "Bundle product".', 'simple-product-bundles' ); ?></li>
			<li><?php esc_html_e( 'Press "+ Add another product" and search for each product that goes in the bundle.', 'simple-product-bundles' ); ?></li>
			<li><?php esc_html_e( 'Choose how it is priced. The green box tells you whether customers can buy it.', 'simple-product-bundles' ); ?></li>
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

	// Contents block on the single product page (between excerpt and add-to-cart).
	add_action( 'woocommerce_single_product_summary', 'spb_bundle_render_contents', 25 );

	// Cart.
	add_filter( 'woocommerce_add_to_cart_validation', 'spb_bundle_validate_add', 10, 3 );
	add_action( 'woocommerce_before_calculate_totals', 'spb_bundle_apply_cart_price', 10, 1 );
	add_action( 'woocommerce_check_cart_items', 'spb_bundle_check_cart', 20 );
	add_filter( 'woocommerce_get_item_data', 'spb_bundle_item_data', 10, 2 );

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
	add_action( 'admin_footer', 'spb_bundle_admin_js' );

	// Admin: the Bundles list column.
	add_filter( 'manage_product_posts_columns', 'spb_bundle_columns' );
	add_action( 'manage_product_posts_custom_column', 'spb_bundle_column', 10, 2 );
}
