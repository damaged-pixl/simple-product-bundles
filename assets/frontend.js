/**
 * Product Bundles - storefront behaviour: live totals and exact savings,
 * inline variation selectors, real-time stock blocking, and mirroring the
 * customer's choices into the add-to-cart form on submit.
 *
 * Vanilla JS, no dependencies. Config comes from the inline `spbBundle` object
 * printed before this file by spb_frontend_assets(). Server-side validation
 * (spb_bundle_validate_add) is authoritative - this file only mirrors what a
 * no-JavaScript submission would send, so the page never claims a price the
 * cart would not charge.
 */
(function () {
	'use strict';

	if (typeof window.spbBundle === 'undefined') {
		return;
	}
	var cfg = window.spbBundle;
	var root = document.getElementById('spb-bundle-contents');
	if (!root || !cfg.items || !cfg.items.length) {
		return;
	}

	var itemsById = {};
	cfg.items.forEach(function (it) {
		itemsById[String(it.id)] = it;
	});

	/* ------------------------------------------------------------------ *
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * WooCommerce's get_woocommerce_currency_symbol() hands out HTML entities
	 * (&pound;, &#36;, &euro;). PHP decodes it in the config, and this
	 * decodes again so both sides can only ever show a real currency
	 * character - written via textContent/innerHTML an entity would surface
	 * to the customer as the literal text "&pound;".
	 */
	function decodeEntities(text) {
		if (!text || text.indexOf('&') === -1) {
			return text;
		}
		// A textarea is RCDATA: markup stays literal, entities decode.
		var area = document.createElement('textarea');
		area.innerHTML = text;
		return area.value;
	}

	var currencySymbol = decodeEntities((cfg.currency && cfg.currency.symbol) || '');
	var thousandSep = decodeEntities((cfg.currency && cfg.currency.thousand) || ',');
	var decimalSep = decodeEntities((cfg.currency && cfg.currency.decimal) || '.');

	function money(value) {
		if (value === null || typeof value === 'undefined' || isNaN(value)) {
			return '';
		}
		var cur = cfg.currency || {};
		var decimals = typeof cur.decimals === 'number' ? cur.decimals : 2;
		var negative = value < 0;
		var fixed = Math.abs(value).toFixed(decimals);
		var parts = fixed.split('.');
		parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousandSep);
		var num = parts.join(decimalSep);
		var symbol = currencySymbol;
		var pos = cur.position || 'left';
		var sign = negative ? '-' : '';
		if (pos === 'right') {
			return sign + num + symbol;
		}
		if (pos === 'left_space') {
			return sign + symbol + '\u00a0' + num;
		}
		if (pos === 'right_space') {
			return sign + num + '\u00a0' + symbol;
		}
		return sign + symbol + num;
	}

	function escapeHtml(text) {
		return String(text)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;');
	}

	function debounce(fn, wait) {
		var timer = null;
		return function () {
			var args = arguments;
			var self = this;
			clearTimeout(timer);
			timer = setTimeout(function () {
				fn.apply(self, args);
			}, wait);
		};
	}

	function translate(key, replacements) {
		var text = (cfg.i18n && cfg.i18n[key]) ? cfg.i18n[key] : key;
		if (replacements) {
			Object.keys(replacements).forEach(function (token) {
				text = text.split(token).join(String(replacements[token]));
			});
		}
		return text;
	}

	function itemNode(id, selector) {
		return root.querySelector(selector.replace('%', String(id)));
	}

	/* ------------------------------------------------------------------ *
	 * Variation resolution
	 * ------------------------------------------------------------------ */

	function selectedAttributes(itemId) {
		var chosen = {};
		var complete = true;
		var selects = root.querySelectorAll('select.spb-var-select[data-item="' + itemId + '"]');
		Array.prototype.forEach.call(selects, function (select) {
			if (!select.value) {
				complete = false;
			}
			chosen[select.getAttribute('data-attr')] = select.value;
		});
		return { attrs: chosen, complete: complete };
	}

	function findVariation(item) {
		if (!item.variable || !item.variations || !item.variations.length) {
			return null;
		}
		var picked = selectedAttributes(item.id);
		if (!picked.complete) {
			return null;
		}
		for (var i = 0; i < item.variations.length; i++) {
			var variation = item.variations[i];
			var match = true;
			var attrs = variation.attrs || {};
			for (var name in attrs) {
				if (!Object.prototype.hasOwnProperty.call(attrs, name)) {
					continue;
				}
				var expected = attrs[name];
				if (expected === '' || expected === null || typeof expected === 'undefined') {
					continue; // "any" attribute on the variation
				}
				if (picked.attrs[name] !== expected) {
					match = false;
					break;
				}
			}
			if (match) {
				return variation;
			}
		}
		return null;
	}

	function syncVariation(itemId) {
		var item = itemsById[String(itemId)];
		if (!item || !item.variable) {
			return null;
		}
		var variation = findVariation(item);
		var hidden = itemNode(itemId, 'input[name="spb_var[%]"]');
		if (hidden) {
			hidden.value = variation ? String(variation.id) : '';
		}

		// Per-item price and stock lines follow the chosen variation.
		var priceNode = itemNode(itemId, '[data-item-price="%"]');
		if (priceNode) {
			var unit = variation ? variation.price : item.price;
			priceNode.textContent = (unit === null || typeof unit === 'undefined') ? '' : money(unit);
		}
		var stockNode = itemNode(itemId, '[data-item-stock="%"]');
		if (stockNode && variation) {
			var stock = variation.stock || {};
			if (stock.status === 'outofstock') {
				stockNode.textContent = translate('outOfStock');
				stockNode.className = 'spb-item-stock spb-stock-out';
			} else if (stock.managing && stock.qty !== null && typeof stock.qty !== 'undefined') {
				stockNode.textContent = String(stock.qty) + ' in stock';
				stockNode.className = 'spb-item-stock spb-stock-in';
			} else {
				stockNode.textContent = 'In stock';
				stockNode.className = 'spb-item-stock spb-stock-in';
			}
		}
		return variation;
	}

	/* ------------------------------------------------------------------ *
	 * Quantities and stock
	 * ------------------------------------------------------------------ */

	function quantityOf(item) {
		if (cfg.structure === 'mix') {
			var input = itemNode(item.id, 'input.spb-mix-input[id="spb-mix-%"]');
			if (!input) {
				return 0;
			}
			var value = parseInt(input.value, 10);
			if (isNaN(value)) {
				value = 0;
			}
			var max = parseInt(input.getAttribute('data-max'), 10) || item.qty;
			return Math.max(0, Math.min(max, value));
		}
		if (item.optional) {
			var checkbox = itemNode(item.id, 'input.spb-opt-input[name="spb_opt[%]"]');
			return (checkbox && checkbox.checked) ? item.qty : 0;
		}
		return item.qty;
	}

	function stockOk(stock, need) {
		if (!stock) {
			return true;
		}
		if (stock.status === 'outofstock') {
			return false;
		}
		if (stock.status === 'onbackorder') {
			return true;
		}
		if (stock.managing && stock.qty !== null && typeof stock.qty !== 'undefined' && stock.qty < need) {
			return false;
		}
		return true;
	}

	function itemState(item) {
		var qty = quantityOf(item);
		var state = {
			qty: qty,
			unit: (item.price === null || typeof item.price === 'undefined') ? 0 : item.price,
			ok: true,
			msg: ''
		};
		if (qty <= 0) {
			return state;
		}
		if (item.variable) {
			var variation = syncVariation(item.id);
			if (!variation) {
				state.ok = false;
				state.msg = translate('chooseOptions', { '%s': item.name });
				return state;
			}
			if (variation.price !== null && typeof variation.price !== 'undefined') {
				state.unit = variation.price;
			}
			if (!stockOk(variation.stock, qty)) {
				state.ok = false;
				state.msg = translate('outOfStock');
			}
			return state;
		}
		if (!stockOk(item.stock, qty)) {
			state.ok = false;
			state.msg = translate('outOfStock');
		}
		return state;
	}

	/* ------------------------------------------------------------------ *
	 * Recalculate everything
	 * ------------------------------------------------------------------ */

	function priceOf(sum) {
		if (cfg.mode === 'auto') {
			if (cfg.discountType === 'amount') {
				return Math.max(0, sum - (cfg.discountValue || 0));
			}
			var pct = Math.min(100, Math.max(0, cfg.discountValue || 0));
			return sum * (1 - pct / 100);
		}
		return (cfg.fixedPrice !== null && typeof cfg.fixedPrice !== 'undefined') ? cfg.fixedPrice : sum;
	}

	function recompute() {
		var sum = 0;
		var units = 0;
		var blocked = null;

		cfg.items.forEach(function (item) {
			var state = itemState(item);
			if (state.qty > 0) {
				sum += state.unit * state.qty;
				units += state.qty;
				if (!state.ok && !blocked) {
					blocked = state.msg;
				}
			}
		});

		if (cfg.structure === 'mix') {
			var min = cfg.min || 1;
			var max = cfg.max || 0;
			if (units < min) {
				blocked = (units > 0)
					? translate('chooseMore', { '%d': min - units })
					: translate('chooseAtLeast', { '%d': min });
			} else if (max > 0 && units > max) {
				blocked = translate('chooseBetween', { '%1$d': min, '%2$d': max });
			}
		}

		var fixedMissing = (cfg.mode === 'fixed'
			&& (cfg.fixedPrice === null || typeof cfg.fixedPrice === 'undefined'));
		var finalPrice = priceOf(sum);
		var saving = fixedMissing ? 0 : Math.max(0, sum - finalPrice);

		// The contents box AND the CTA line beside the button carry these
		// attributes - update every instance so the two can never disagree.
		Array.prototype.forEach.call(document.querySelectorAll('[data-spb-total]'), function (node) {
			node.textContent = fixedMissing ? '\u2014' : money(finalPrice);
		});
		Array.prototype.forEach.call(document.querySelectorAll('[data-spb-worth]'), function (node) {
			node.hidden = !(saving > 0.004);
			node.textContent = saving > 0.004 ? translate('worth', { '%s': money(sum) }) : '';
		});
		Array.prototype.forEach.call(document.querySelectorAll('[data-spb-saving]'), function (node) {
			node.hidden = !(saving > 0.004);
			node.textContent = saving > 0.004 ? translate('save', { '%s': money(saving) }) : '';
		});
		Array.prototype.forEach.call(document.querySelectorAll('[data-spb-saving-sep]'), function (node) {
			node.hidden = !(saving > 0.004);
		});

		var messageNode = document.getElementById('spb-bundle-message');
		if (messageNode) {
			messageNode.textContent = blocked || '';
			messageNode.classList.toggle('spb-has-error', !!blocked);
		}

		var button = document.querySelector('form.cart button[name="add-to-cart"]')
			|| document.querySelector('form.cart .single_add_to_cart_button');
		if (button) {
			button.disabled = !!blocked;
		}

		// Keep the headline price in step with what the cart would charge.
		if (!blocked && finalPrice > 0) {
			var mainPrice = document.querySelector('p.price')
				|| document.querySelector('.summary .price')
				|| document.querySelector('.elementor-widget-woocommerce-product-price .price');
			if (mainPrice && !mainPrice.classList.contains('spb-bundle-total-price')) {
				mainPrice.innerHTML = '<bdi>' + escapeHtml(money(finalPrice)) + '</bdi>';
			}
		}
	}

	var recomputeDebounced = debounce(recompute, 150);

	/* ------------------------------------------------------------------ *
	 * Events
	 * ------------------------------------------------------------------ */

	root.addEventListener('input', function (event) {
		var target = event.target;
		if (target && target.classList && target.classList.contains('spb-mix-input')) {
			var max = parseInt(target.getAttribute('data-max'), 10);
			var value = parseInt(target.value, 10);
			if (isNaN(value)) {
				value = 0;
			}
			if (!isNaN(max)) {
				value = Math.max(0, Math.min(max, value));
			} else {
				value = Math.max(0, value);
			}
			if (String(value) !== target.value && target.value !== '') {
				target.value = String(value);
			}
			recomputeDebounced();
		}
	});

	root.addEventListener('change', function (event) {
		var target = event.target;
		if (!target || !target.classList) {
			return;
		}
		if (target.classList.contains('spb-var-select')) {
			syncVariation(target.getAttribute('data-item'));
			recomputeDebounced();
			return;
		}
		if (target.classList.contains('spb-opt-input') || target.classList.contains('spb-mix-input')) {
			recomputeDebounced();
		}
	});

	/**
	 * Mirror the widget's choices into the add-to-cart form just before it
	 * submits (the widget renders above the form on the classic template).
	 * Sentinels tell the server "a choice was made" vs "no JavaScript ran".
	 */
	document.addEventListener('submit', function (event) {
		var form = event.target;
		if (!form || form.tagName !== 'FORM' || !form.classList.contains('cart')) {
			return;
		}
		var trigger = form.querySelector('[name="add-to-cart"]')
			|| form.querySelector('.single_add_to_cart_button');
		if (!trigger) {
			return;
		}
		if (trigger.value && String(trigger.value) !== String(cfg.productId)) {
			return;
		}

		Array.prototype.forEach.call(form.querySelectorAll('[data-spb-mirror]'), function (node) {
			node.parentNode.removeChild(node);
		});

		function addHidden(name, value) {
			var input = document.createElement('input');
			input.type = 'hidden';
			input.name = name;
			input.value = String(value);
			input.setAttribute('data-spb-mirror', '1');
			form.appendChild(input);
		}

		if (cfg.structure === 'mix') {
			addHidden('spb_mix_present', '1');
			cfg.items.forEach(function (item) {
				var qty = quantityOf(item);
				if (qty > 0) {
					addHidden('spb_mix[' + item.id + ']', qty);
				}
			});
		} else if (cfg.hasOptional) {
			addHidden('spb_opt_present', '1');
			cfg.items.forEach(function (item) {
				if (item.optional && quantityOf(item) > 0) {
					addHidden('spb_opt[' + item.id + ']', '1');
				}
			});
		}

		Array.prototype.forEach.call(root.querySelectorAll('input[name^="spb_var"]'), function (input) {
			if (input.value && parseInt(input.value, 10) > 0) {
				addHidden(input.name, input.value);
			}
		});
	}, true);

	/* ------------------------------------------------------------------ *
	 * Init: resolve default variations and paint the first totals.
	 * ------------------------------------------------------------------ */

	cfg.items.forEach(function (item) {
		if (item.variable) {
			syncVariation(item.id);
		}
	});
	recompute();
})();
