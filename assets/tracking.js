/* Store Tracking for GA4. No libraries, loaded deferred. */
(function () {
	'use strict';

	var D = window.stgData;
	if (!D) {
		return;
	}
	window.dataLayer = window.dataLayer || [];
	var gtag = window.gtag || function () { window.dataLayer.push(arguments); };

	function ecommerce(name, data) {
		gtag('event', name, data);
	}

	function interaction(name, params) {
		var data = {};
		Object.keys(params || {}).forEach(function (key) {
			if (params[key]) {
				data[key] = params[key];
			}
		});
		gtag('event', name, data);
	}

	function copy(item, extra) {
		return Object.assign({}, item, extra);
	}

	function clean(text) {
		return String(text || '').replace(/\s+/g, ' ').replace(/\S+@\S+/g, '[email]').trim().slice(0, 100);
	}

	function cookie(name) {
		var match = document.cookie.match(new RegExp('(?:^|; )' + name + '=([^;]*)'));
		if (!match) {
			return '';
		}
		try {
			return decodeURIComponent(match[1]);
		} catch (e) {
			return '';
		}
	}

	/* ---------- Events prepared by the server ---------- */

	D.events.forEach(function (e) {
		ecommerce(e.event, e.ecommerce);
	});

	/* ---------- Product lists and product clicks ---------- */

	var CARD = 'li.product, li.wc-block-product, .e-loop-item.type-product';

	function cardId(card) {
		var match = card.className.match(/(?:^|\s)post-(\d+)(?:\s|$)/);
		return match ? match[1] : null;
	}

	function listName(card) {
		if (card.closest('.related, [data-collection="woocommerce/product-collection/related"]')) {
			return 'Related products';
		}
		if (card.closest('.up-sells, [data-collection="woocommerce/product-collection/upsells"]')) {
			return 'Upsells';
		}
		if (card.closest('.cross-sells, [data-collection="woocommerce/product-collection/cross-sells"]')) {
			return 'Cross-sells';
		}
		return D.listName;
	}

	function listId(name) {
		return name.toLowerCase().replace(/[^a-z0-9]+/g, '_');
	}

	var lists = {};
	var cards = new Map();
	document.querySelectorAll(CARD).forEach(function (card) {
		var product = D.products[cardId(card)];
		if (!product) {
			return;
		}
		var name = listName(card);
		var items = lists[name] = lists[name] || [];
		var item = copy(product, { item_list_name: name, item_list_id: listId(name), index: items.length, quantity: 1 });
		items.push(item);
		cards.set(card, item);
	});
	Object.keys(lists).forEach(function (name) {
		ecommerce('view_item_list', {
			currency: D.currency,
			item_list_id: listId(name),
			item_list_name: name,
			items: lists[name].slice(0, 50)
		});
	});

	document.addEventListener('click', function (event) {
		var link = event.target.closest('a[href]');
		if (!link || link.matches('.ajax_add_to_cart') || link.href.indexOf('add-to-cart=') > -1) {
			return;
		}
		var item = cards.get(link.closest(CARD));
		if (item) {
			ecommerce('select_item', {
				currency: D.currency,
				item_list_id: item.item_list_id,
				item_list_name: item.item_list_name,
				items: [item]
			});
		}
	}, true);

	/* ---------- Add to cart, remove, coupon, login, sign up ---------- */

	var done = [];
	try {
		done = JSON.parse(sessionStorage.getItem('stg_done') || '[]');
	} catch (e) {}
	var busy = false;
	var failed = false;

	function decodeCoupon(value) {
		try {
			var bytes = atob(value.replace(/-/g, '+').replace(/_/g, '/'));
			return decodeURIComponent(bytes.split('').map(function (c) {
				return '%' + ('0' + c.charCodeAt(0).toString(16)).slice(-2);
			}).join(''));
		} catch (e) {
			return '';
		}
	}

	// One event for all products changed together, for example by a bulk order form.
	function sendCart(name, tokens) {
		var items = [];
		var value = 0;
		var priced = true;
		tokens.forEach(function (token) {
			var product = D.products[token[2]];
			var quantity = parseFloat(token[3]);
			if (!product) {
				return;
			}
			items.push(copy(product, { quantity: quantity }));
			priced = priced && product.price !== undefined;
			value += (product.price || 0) * quantity;
		});
		if (items.length) {
			var data = { currency: D.currency, items: items };
			if (priced) {
				data.value = Math.round(value * 100) / 100;
			}
			ecommerce(name, data);
		}
	}

	function send(token) {
		var type = token[1];
		if (type === 'c') {
			interaction('apply_coupon', { coupon: decodeCoupon(token[2]) });
		} else if (type === 'l') {
			interaction('login', { method: 'website' });
		} else if (type === 's') {
			interaction('sign_up', { method: 'website' });
		}
	}

	// Remove only what was handled; the server may have added more meanwhile.
	function forget(handled) {
		// The token format needs no URL encoding.
		var left = cookie('stg_q').split('|').filter(function (t) {
			return t && handled.indexOf(t.split(':')[0]) < 0;
		}).join('|');
		document.cookie = 'stg_q=' + left +
			'; path=' + D.cookiePath +
			(D.cookieDomain ? '; domain=' + D.cookieDomain : '') +
			'; max-age=' + (left ? 3600 : 0) + '; SameSite=Lax';
	}

	function isNew(token) {
		return token && done.indexOf(token.split(':')[0]) < 0;
	}

	function drain() {
		var raw = cookie('stg_q');
		if (!raw || busy || failed) {
			return;
		}
		busy = true;

		var tokens = raw.split('|').map(function (t) {
			return t.split(':');
		});
		var missing = tokens.filter(function (t) {
			return (t[1] === 'a' || t[1] === 'r') && !D.products[t[2]];
		}).map(function (t) {
			return t[2];
		});

		function finish() {
			var handled = [];
			var fresh = tokens.filter(function (token) {
				handled.push(token[0]);
				return done.indexOf(token[0]) < 0;
			});
			sendCart('add_to_cart', fresh.filter(function (t) {
				return t[1] === 'a';
			}));
			sendCart('remove_from_cart', fresh.filter(function (t) {
				return t[1] === 'r';
			}));
			fresh.forEach(send);
			done = done.concat(handled).slice(-300);
			try {
				sessionStorage.setItem('stg_done', JSON.stringify(done));
			} catch (e) {}
			forget(handled);
			busy = false;
			if (cookie('stg_q').split('|').some(isNew)) {
				setTimeout(drain, 100);
			}
		}

		// Products already on the page need no request.
		if (!missing.length) {
			finish();
			return;
		}
		fetch(D.itemsUrl + '&ids=' + missing.join(','), { credentials: 'same-origin' })
			.then(function (response) {
				return response.json();
			})
			.then(function (products) {
				Object.assign(D.products, products);
				finish();
			})
			.catch(function () {
				busy = false;
				failed = true; // Cookie stays; the next page view tries again.
			});
	}

	drain();
	window.addEventListener('pageshow', drain);

	// Any finished fetch or XHR may have changed the cart. Checking a cookie is nearly free.
	if (window.PerformanceObserver) {
		new PerformanceObserver(function (list) {
			var requested = list.getEntries().some(function (e) {
				// Ignore our own lookup, or a failing one would repeat forever.
				return (e.initiatorType === 'fetch' || e.initiatorType === 'xmlhttprequest') && e.name.indexOf('stg_items') < 0;
			});
			if (requested) {
				setTimeout(drain, 50);
			}
		}).observe({ entryTypes: ['resource'] });
	}

	/* ---------- Checkout: shipping and payment ---------- */

	var SHIPPING = 'input[name^="shipping_method"], .wc-block-components-shipping-rates-control input[type="radio"]';
	var PAYMENT = 'input[name="payment_method"], input[name="radio-control-wc-payment-method-options"]';
	var sent = {};

	function labelOf(input) {
		if (!input) {
			return '';
		}
		var label = (input.labels && input.labels[0]) || input.closest('label');
		// The block checkout keeps the method name apart from its price.
		var name = label && label.querySelector('.wc-block-components-radio-control__label');
		return clean(label ? (name || label).textContent : input.value);
	}

	function checkoutStep(name, key, value) {
		if (!D.cart || sent[name] === value) {
			return;
		}
		sent[name] = value;
		var data = copy(D.cart);
		if (value) {
			data[key] = value;
		}
		ecommerce(name, data);
	}

	if (D.cart) {
		document.addEventListener('change', function (event) {
			if (event.target.matches(SHIPPING)) {
				checkoutStep('add_shipping_info', 'shipping_tier', labelOf(event.target));
			} else if (event.target.matches(PAYMENT)) {
				checkoutStep('add_payment_info', 'payment_type', labelOf(event.target));
			}
		}, true);

		// A customer who keeps the default options only clicks "Place order".
		document.addEventListener('click', function (event) {
			if (!event.target.closest('#place_order, .wc-block-components-checkout-place-order-button')) {
				return;
			}
			var shipping = Array.prototype.filter.call(document.querySelectorAll(SHIPPING), function (input) {
				return input.checked || input.type === 'hidden';
			})[0];
			var payment = Array.prototype.filter.call(document.querySelectorAll(PAYMENT), function (input) {
				return input.checked;
			})[0];
			if (sent.add_shipping_info === undefined) {
				checkoutStep('add_shipping_info', 'shipping_tier', labelOf(shipping));
			}
			if (sent.add_payment_info === undefined) {
				checkoutStep('add_payment_info', 'payment_type', labelOf(payment));
			}
		}, true);
	}

	/* ---------- Button and contact clicks ---------- */

	var CLICKABLE = 'a[href], button, input[type="submit"], input[type="button"], [role="button"], [data-track]';
	var BUTTON_LINK = '.button, .wp-element-button, .wp-block-button__link, .elementor-button, .btn, [role="button"], [data-track]';

	document.addEventListener('click', function (event) {
		var el = event.target.closest(CLICKABLE);
		if (!el || el.closest('#stg-consent')) {
			return;
		}
		var href = el.getAttribute('href') || '';
		var method = /^tel:/i.test(href) ? 'phone' :
			/^mailto:/i.test(href) ? 'email' :
				/(wa\.me|whatsapp\.com)/i.test(href) ? 'whatsapp' : '';

		if (method) {
			interaction('contact_click', { contact_method: method });
			return;
		}
		// Plain text links are not buttons.
		if (el.tagName === 'A' && !el.matches(BUTTON_LINK)) {
			return;
		}
		interaction('button_click', {
			button_text: clean(el.getAttribute('data-track') || (el.tagName === 'INPUT' ? el.value : el.textContent) || el.getAttribute('aria-label')),
			button_id: el.id,
			button_classes: String(el.getAttribute('class') || '').slice(0, 100),
			link_url: href.split(/[?#]/)[0].slice(0, 100)
		});
	}, true);

	/* ---------- Cookie banner ---------- */

	var banner = document.getElementById('stg-consent');
	if (banner) {
		if (!cookie('stg_consent')) {
			banner.hidden = false;
		}
		banner.addEventListener('click', function (event) {
			var button = event.target.closest('[data-consent]');
			if (!button) {
				return;
			}
			var choice = button.getAttribute('data-consent');
			var ads = choice === 'all' ? 'granted' : 'denied';
			document.cookie = 'stg_consent=' + choice + '; path=/; max-age=15552000; SameSite=Lax' +
				(location.protocol === 'https:' ? '; Secure' : '');
			window.gtag('consent', 'update', {
				ad_storage: ads,
				ad_user_data: ads,
				ad_personalization: ads,
				analytics_storage: choice === 'none' ? 'denied' : 'granted'
			});
			banner.hidden = true;
		});
		// Any link to #cookie-settings reopens the banner.
		document.addEventListener('click', function (event) {
			if (event.target.closest('a[href$="#cookie-settings"], .stg-cookie-settings')) {
				event.preventDefault();
				banner.hidden = false;
			}
		});
	}
})();
