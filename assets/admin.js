/**
 * Product Bundles - wp-admin product editor behaviour.
 *
 * Loaded by spb_admin_assets() on product edit screens. Config comes from the
 * inline `spbAdmin` object printed before this file (postId, health-AJAX nonce,
 * ajaxUrl, i18n strings).
 */
(function ($) {
	'use strict';

	if (typeof spbAdmin === 'undefined') {
		return;
	}
	if (!$('#spb_bundle_data').length) {
		return;
	}
	// The Bundle panel renders its builder for every product (v1.2.1) so that
	// choosing "Product Bundle" shows it without a save first. Everything
	// below is therefore wired on every product screen; refresh() stays inert
	// until the Product Type is actually Product Bundle.

	var seq = 0;
	var timer = null;
	var busy = false;
	var config = {
		postId: spbAdmin.postId || 0,
		nonce: spbAdmin.nonce || '',
		ajaxUrl: spbAdmin.ajaxUrl || '',
		i18n: spbAdmin.i18n || {}
	};

	function nextIdx() {
		seq++;
		return 'r' + Date.now() + '_' + seq;
	}

	function mode() {
		return $('#spb_bundle_mode').val() === 'auto' ? 'auto' : 'fixed';
	}

	function structure() {
		return $('#spb_bundle_structure').val() === 'mix' ? 'mix' : 'fixed';
	}

	function discountType() {
		return $('#spb_bundle_discount_type').val() === 'amount' ? 'amount' : 'percent';
	}

	function collectItems() {
		var items = [];
		$('#spb-bundle-items-rows tr').each(function () {
			var id = parseInt($(this).find('select').val(), 10) || 0;
			var qty = parseInt($(this).find('.spb-bundle-qty-input').val(), 10) || 1;
			if (id > 0) {
				items.push({
					id: id,
					qty: qty,
					optional: $(this).find('.spb-bundle-optional').is(':checked')
				});
			}
		});
		return items;
	}

	function toggleRows() {
		var m = mode();
		var s = structure();
		var dt = discountType();

		$('.spb-bundle-discount-row').toggle(m === 'auto');
		$('.spb-discount-type-row').toggle(m === 'auto');
		$('.spb-bundle-price-row').toggle(m === 'fixed');
		$('.spb-mix-fields').toggle(s === 'mix');

		var help = m === 'auto'
			? (config.i18n.modeAuto || 'The price is the products added up, minus a discount. Leave the Price box empty.')
			: (config.i18n.modeFixed || 'You type the price yourself in the Price box below.');
		$('.spb-mode-help').text(help);

		var structureHelp = s === 'mix'
			? 'Customers pick their own combination on the product page, within the limits below.'
			: 'Everyone gets exactly the list below. Tick Optional on a row to let customers untick it.';
		$('.spb-structure-help').text(structureHelp);

		var qtyLabel = s === 'mix'
			? (config.i18n.qtyMix || 'Max each')
			: (config.i18n.qtyFixed || 'How many');
		$('.spb-qty-col').text(qtyLabel);

		$('.spb-bundle-items-table')
			.removeClass('spb-structure-fixed spb-structure-mix')
			.addClass('spb-structure-' + s);

		// Discount input attributes and help follow the discount type.
		var $disc = $('#spb_bundle_discount');
		if (dt === 'amount') {
			$disc.attr({ step: '0.01', min: '0', max: '100000' });
			$('.spb-presets').hide();
			$('.spb-discount-type-help').text(config.i18n.helpAmount || 'A straight amount taken off the added-up price.');
			$('.spb-discount-help').text('How much less than the added-up price the customer pays. 0 means no discount.');
		} else {
			$disc.attr({ step: '0.1', min: '0', max: '100' });
			$('.spb-presets').show();
			$('.spb-discount-type-help').text(config.i18n.helpPercent || 'A percentage of the added-up price.');
			$('.spb-discount-help').text('How much less than the added-up price the customer pays. 0 means no discount.');
		}
	}

	function fillCells(data) {
		var byId = {};
		(data.items || []).forEach(function (it) {
			byId[it.id] = it;
		});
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
		// Only a real bundle is priced and checked. Without this guard the
		// delegated price/qty handlers below would call the health endpoint
		// on every ordinary product edit screen, now that the builder always
		// renders.
		if ($('#product-type').val() !== 'product_bundle') {
			return;
		}
		if (timer) {
			clearTimeout(timer);
		}
		timer = setTimeout(function () {
			if (busy) {
				return;
			}
			busy = true;
			$('#spb-bundle-health').addClass('spb-health-busy');
			$.post(config.ajaxUrl, {
				action: 'spb_bundle_health',
				nonce: config.nonce,
				post_id: config.postId,
				flag: 1,
				mode: mode(),
				structure: structure(),
				discount_type: discountType(),
				min: parseInt($('#spb_bundle_min_qty').val(), 10) || 1,
				max: parseInt($('#spb_bundle_max_qty').val(), 10) || 0,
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
				$('#spb-bundle-health').removeClass('spb-health-busy');
			});
		}, 350);
	}

	$(document).on('change', '#spb_bundle_mode', function () {
		toggleRows();
		refresh();
	});
	$(document).on('change', '#spb_bundle_structure', function () {
		toggleRows();
		refresh();
	});
	$(document).on('change', '#spb_bundle_discount_type', function () {
		toggleRows();
		refresh();
	});
	$(document).on('input change', '#spb_bundle_discount, #spb_bundle_min_qty, #spb_bundle_max_qty, .spb-bundle-qty-input, [name=_regular_price], [name=_sale_price]', refresh);
	$(document).on('change', '#spb-bundle-items-rows select, #spb-bundle-items-rows .spb-bundle-optional', refresh);

	$(document).on('click', '#spb-bundle-add-row', function () {
		var html = $('#spb-bundle-row-tpl').html().replace(/__IDX__/g, nextIdx());
		$('#spb-bundle-items-rows').append(html);
		$(document.body).trigger('wc-enhanced-select-init');
		toggleRows();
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
		if ($li.length) {
			$li.find('a').trigger('click');
		}
		var $f = $('[name=_regular_price]');
		if ($f.length) {
			$f.focus();
			if ($f[0].scrollIntoView) {
				$f[0].scrollIntoView({ block: 'center' });
			}
		}
	});

	// "Show me what to fix": pull the answer box into view and flash it.
	$(document).on('click', '.spb-fix-first', function () {
		var $box = $('#spb-bundle-health');
		if (!$box.length) {
			return;
		}
		if ($box[0].scrollIntoView) {
			$box[0].scrollIntoView({ block: 'center' });
		}
		$box.removeClass('spb-flash');
		void $box[0].offsetWidth;
		$box.addClass('spb-flash');
	});

	// Choosing "Product Bundle" opens the builder straight away - no save in
	// between. WooCommerce fires this event at the END of its own type-change
	// handler, i.e. after it has revealed the Bundle tab and clicked the first
	// visible tab, so clicking the Bundle tab here is what the operator ends
	// up looking at.
	$(document.body).on('woocommerce-product-type-change', function (e, type) {
		if (type !== 'product_bundle') {
			return;
		}
		toggleRows();
		var $li = $('ul.wc-tabs li.show_if_product_bundle');
		if ($li.length && $li.is(':visible')) {
			$li.find('a').trigger('click');
		}
		refresh();
	});

	toggleRows();
	refresh();
})(jQuery);
