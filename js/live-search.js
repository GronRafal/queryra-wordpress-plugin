/**
 * Queryra Live Search — instant product suggestions.
 *
 * Loaded on demand by the inline bootstrap, the first time a visitor touches a
 * search field. Everything it asks for comes from the shop's own WooCommerce
 * Store API; it never talks to another domain, and it stores nothing in the
 * browser beyond this one page's memory.
 *
 * Two rules are load-bearing and should not be "simplified" later:
 *
 *  1. No innerHTML, insertAdjacentHTML or outerHTML anywhere. The dropdown
 *     renders the shopper's own text (the last row echoes the query, and the
 *     match is highlighted), so writing markup from a string would be
 *     reflected XSS from a URL anyone can send a shop's customers. Everything
 *     is built with createElement/createTextNode. A test in the PHP suite
 *     enforces this, because there is no JS test runner.
 *  2. Focus never leaves the search field. The panel cancels mousedown so the
 *     field keeps focus; that is what lets a row be an ordinary link (so
 *     middle-click and ctrl-click still work) and what stops the core search
 *     block — which installs its own focusout handler and collapses itself —
 *     from folding the field away before a click lands.
 */
(function () {
	'use strict';

	var instances = typeof WeakMap === 'function' ? new WeakMap() : null;

	/**
	 * Attributes we put on somebody else's field, and therefore have to put
	 * back. autocomplete belongs here too: suppressing the browser's own form
	 * history for the rest of the page's life is not "handing the field back
	 * exactly as it was found".
	 */
	var TOUCHED = ['role', 'aria-expanded', 'aria-controls', 'aria-autocomplete', 'aria-activedescendant', 'autocomplete'];
	var openInstance = null;
	var seq = 0;

	/** Is this element a search field we should serve? */
	function qualifies(el, cfg) {
		if (!el || typeof el.matches !== 'function' || typeof el.closest !== 'function') {
			return false;
		}

		// name="s" is the one attribute every WordPress search field shares:
		// the core search block, the classic get_search_form() in both its
		// variants (the older one is type="text", so type must NOT be part of
		// the test), WooCommerce's product search form, and our shortcode.
		if (!el.matches('input[name="s"]:not([type="hidden"]):not([type="submit"])')) {
			return false;
		}

		var i;
		for (i = 0; i < cfg.skipInputs.length; i++) {
			if (el.matches(cfg.skipInputs[i])) {
				return false;
			}
		}
		for (i = 0; i < cfg.skipWrappers.length; i++) {
			if (el.closest(cfg.skipWrappers[i])) {
				return false;
			}
		}

		if (el.closest('#wpadminbar')) {
			return false;
		}

		var form = el.closest('form');

		if (!form) {
			return false;
		}

		// A search that is not a GET to this site is somebody else's feature.
		if ((form.getAttribute('method') || 'get').toLowerCase() !== 'get') {
			return false;
		}

		var action = form.getAttribute('action');

		if (action) {
			var resolved = document.createElement('a');
			resolved.href = action;
			if (resolved.origin && resolved.origin !== window.location.origin) {
				return false;
			}
		}

		return true;
	}

	/** Price as the shop itself writes it, as text and never as markup. */
	function priceText(product) {
		if (product.price_html) {
			// A DOMParser document is detached and runs nothing, so reading
			// textContent out of it is safe in a way innerHTML is not — and it
			// gives us the store's own formatting: currency position, tax
			// suffix, and the "From: x" range of a variable product.
			try {
				var parsed = new DOMParser().parseFromString(product.price_html, 'text/html');

				// WooCommerce writes a screen-reader sentence into the price
				// markup ("Original price was: …", "Current price is: …") and,
				// on a sale, both the old and the new amount. Reading the whole
				// textContent therefore produced
				// "$20.00 Original price was: $20.00.$18.00Current price is: …"
				// in the dropdown — measured on the test shop. So: drop the
				// screen-reader spans, and when there is an <ins> take that,
				// because it holds the price a shopper would pay now.
				var hidden = parsed.querySelectorAll('.screen-reader-text');

				for (var h = 0; h < hidden.length; h++) {
					if (hidden[h].parentNode) {
						hidden[h].parentNode.removeChild(hidden[h]);
					}
				}

				var current = parsed.querySelector('ins');
				var source = current || parsed.body;
				var text = (source.textContent || '').replace(/\s+/g, ' ').trim();

				if (text) {
					return text;
				}
			} catch (e) {
				// fall through to the amounts below
			}
		}

		var prices = product.prices;

		if (!prices || typeof prices.price !== 'string') {
			return '';
		}

		return formatAmount(prices.price, prices);
	}

	/** Minor units to a readable amount, used only when price_html is absent. */
	function formatAmount(amount, prices) {
		var minor = parseInt(prices.currency_minor_unit, 10);
		var digits = isNaN(minor) ? 2 : minor;
		var value = parseInt(amount, 10);

		if (isNaN(value)) {
			return '';
		}

		var divided = (value / Math.pow(10, digits)).toFixed(digits);
		var parts = divided.split('.');
		var whole = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, prices.currency_thousand_separator || '');
		var out = parts.length > 1 ? whole + (prices.currency_decimal_separator || '.') + parts[1] : whole;

		return (prices.currency_prefix || '') + out + (prices.currency_suffix || '');
	}

	/**
	 * Where the term matches, for ranking and for the highlight.
	 *
	 * Returns -1 when it does not match, or when lowercasing changed the
	 * string's length — in that one case the indices would no longer line up
	 * with the original, and a highlight sliced at the wrong offset mangles
	 * the name. Not highlighting is the better failure.
	 */
	function matchIndex(haystack, needle) {
		var lowerHay = haystack.toLowerCase();
		var lowerNeedle = needle.toLowerCase();

		if (lowerHay.length !== haystack.length) {
			return -1;
		}

		return lowerHay.indexOf(lowerNeedle);
	}

	/**
	 * Lowercased and stripped of diacritics, for comparing only.
	 *
	 * The shop's own database already folds accents - wp-test runs
	 * utf8mb4_unicode_520_ci, where "klicenka" = "Klíčenka" is true - so a
	 * filter here that did not fold would throw away rows the server had just
	 * matched, and a shopper typing "pura" would stop finding "Pūra". The
	 * folded string is NEVER used for slicing the name on screen: NFD changes
	 * its length, so the offsets would not line up.
	 */
	function fold(value) {
		var lower = String(value).toLowerCase();

		if (!String.prototype.normalize) {
			return lower;        // old browser: accent-sensitive, as before
		}

		return lower.normalize('NFD').replace(/[\u0300-\u036f]/g, '');
	}

	/**
	 * The query as separate words.
	 *
	 * Split on whitespace and nothing else. A \W+ split looks tidier and is
	 * wrong here: it would cut "sk-001" into "sk" and "001", and a shopper who
	 * types a code with a dash in it is the one case this dropdown already
	 * handles well. Languages that put no spaces between words - Chinese,
	 * Japanese, Thai - come back as a single word and keep exactly today's
	 * behaviour, which is the right answer for them.
	 */
	function words(term) {
		var parts = String(term).split(/\s+/);
		var out = [];

		for (var i = 0; i < parts.length; i++) {
			if (parts[i] !== '') {
				out.push(parts[i]);
			}
		}

		return out;
	}

	/** The longest word, which is the likeliest to be the selective one. */
	function longestWord(list) {
		var best = list[0];

		for (var i = 1; i < list.length; i++) {
			if (list[i].length > best.length) {
				best = list[i];
			}
		}

		return best;
	}

	/** Does the name or the code carry every one of these words? */
	function hasEveryWord(product, list) {
		var hay = fold(product && product.name) + ' ' + fold(product && product.sku);

		for (var i = 0; i < list.length; i++) {
			if (hay.indexOf(fold(list[i])) === -1) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Name with the matching parts wrapped in <mark>, built as nodes.
	 *
	 * The whole phrase first, so a query that works today highlights exactly as
	 * it does today. Only when the phrase is not in the name - which is the
	 * case for every row the word-by-word fallback brings back - does it fall
	 * to marking each word, and then the ranges are merged before anything is
	 * sliced, because two overlapping marks would cut the name into pieces.
	 */
	function nameNodes(name, term) {
		var fragment = document.createDocumentFragment();
		var ranges = [];
		var at = matchIndex(name, term);

		if (at >= 0) {
			// Derived from the lowercased term, because that is the length the
			// index was found with: "İ" is one code unit and two after
			// toLowerCase(), so the original length would cut the highlight short.
			ranges.push([at, at + term.toLowerCase().length]);
		} else {
			var list = words(term);

			if (list.length > 1) {
				for (var i = 0; i < list.length; i++) {
					var wordAt = matchIndex(name, list[i]);

					if (wordAt >= 0) {
						ranges.push([wordAt, wordAt + list[i].toLowerCase().length]);
					}
				}
			}
		}

		if (!ranges.length) {
			fragment.appendChild(document.createTextNode(name));
			return fragment;
		}

		ranges.sort(function (a, b) { return a[0] - b[0]; });

		var merged = [ranges[0]];
		for (var j = 1; j < ranges.length; j++) {
			var last = merged[merged.length - 1];

			if (ranges[j][0] <= last[1]) {
				last[1] = Math.max(last[1], ranges[j][1]);
			} else {
				merged.push(ranges[j]);
			}
		}

		var cursor = 0;
		for (var k = 0; k < merged.length; k++) {
			var start = merged[k][0];
			var end = merged[k][1];

			if (start > cursor) {
				fragment.appendChild(document.createTextNode(name.slice(cursor, start)));
			}

			var hit = document.createElement('mark');
			hit.appendChild(document.createTextNode(name.slice(start, end)));
			fragment.appendChild(hit);
			cursor = end;
		}

		if (cursor < name.length) {
			fragment.appendChild(document.createTextNode(name.slice(cursor)));
		}

		return fragment;
	}

	/** One dropdown, bound to one field. */
	function Instance(input, cfg) {
		this.input = input;
		this.cfg = cfg;
		this.id = 'queryra-ls-' + (++seq);
		this.form = input.closest('form');
		this.term = '';
		this.rows = [];
		this.active = -1;
		this.timer = null;
		this.controller = null;
		this.memory = {};
		this.build();
	}

	Instance.prototype.build = function () {
		var panel = document.createElement('div');
		panel.className = 'queryra-ls';
		panel.id = this.id;
		panel.hidden = true;

		var list = document.createElement('ul');
		list.className = 'queryra-ls__list';
		list.setAttribute('role', 'listbox');
		list.setAttribute('aria-label', this.cfg.i18n.listLabel);
		list.id = this.id + '-list';

		var status = document.createElement('div');
		status.className = 'queryra-ls__status';
		status.setAttribute('aria-live', 'polite');

		panel.appendChild(list);
		document.body.appendChild(panel);
		// Outside the panel on purpose. The panel is hidden until the first
		// render, a display:none subtree is not in the accessibility tree, and
		// a region that arrives already holding its text announces nothing — so
		// the count would be silent on exactly the first open, which is the one
		// that matters. Out here the region exists and is empty from the start,
		// and every announce() is a real mutation.
		document.body.appendChild(status);

		this.panel = panel;
		this.list = list;
		this.status = status;

		var self = this;

		// Keeping focus in the field is rule 2 in the file header. It also
		// means no focusout fires, so a row click is an ordinary link click.
		panel.addEventListener('mousedown', function (e) {
			e.preventDefault();
		});

		this.onDocumentDown = function (e) {
			if (e.target !== self.input && !panel.contains(e.target)) {
				self.close();
			}
		};
		this.onReflow = function () {
			if (!panel.hidden) {
				self.place();
			}
		};
	};

	Instance.prototype.place = function () {
		// The field can be removed rather than hidden — an Elementor popup or an
		// off-canvas drawer closed by a route change fires no mousedown, so
		// close() never ran. A detached element's rect is all zeros, which would
		// draw the panel at the top-left corner of the page over the content.
		// Explicitly === false: an environment that does not report isConnected
		// at all must not be read as "the field is gone". Treating unknown as
		// detached tears down a panel that is working perfectly.
		if (this.input.isConnected === false) {
			this.close();
			if (this.panel.parentNode) {
				this.panel.parentNode.removeChild(this.panel);
			}
			return;
		}

		var box = this.input.getBoundingClientRect();
		var top = box.bottom + (window.pageYOffset || document.documentElement.scrollTop || 0);
		var left = box.left + (window.pageXOffset || document.documentElement.scrollLeft || 0);

		this.panel.style.top = Math.round(top) + 'px';
		this.panel.style.left = Math.round(left) + 'px';
		this.panel.style.width = Math.round(box.width) + 'px';

		// The on-screen keyboard shrinks the visible area, and innerHeight does
		// not know about it. Without this the panel is drawn behind the
		// keyboard on a phone.
		var viewport = window.visualViewport;
		var available = (viewport ? viewport.height : window.innerHeight) - box.bottom - 12;

		this.panel.style.maxHeight = Math.max(120, Math.round(available)) + 'px';
	};

	Instance.prototype.open = function () {
		if (!this.panel.hidden) {
			this.place();
			return;
		}

		if (openInstance && openInstance !== this) {
			openInstance.close();
		}

		openInstance = this;
		this.panel.hidden = false;
		this.place();

		// Remembered before the first change, so close() can put the field back
		// as it was rather than as we assume it was.
		if (!this.original) {
			this.original = {};
			for (var t = 0; t < TOUCHED.length; t++) {
				this.original[TOUCHED[t]] = this.input.getAttribute(TOUCHED[t]);
			}
		}

		this.input.setAttribute('role', 'combobox');
		this.input.setAttribute('aria-expanded', 'true');
		this.input.setAttribute('aria-controls', this.list.id);
		this.input.setAttribute('aria-autocomplete', 'list');
		this.input.setAttribute('autocomplete', 'off');

		document.addEventListener('mousedown', this.onDocumentDown, true);
		window.addEventListener('scroll', this.onReflow, true);
		window.addEventListener('resize', this.onReflow);
	};

	Instance.prototype.close = function () {
		if (this.panel.hidden) {
			return;
		}

		this.panel.hidden = true;
		this.active = -1;

		// Hand the field back exactly as it was found — including autocomplete,
		// which a theme may have set to something of its own.
		for (var t = 0; t < TOUCHED.length; t++) {
			var had = this.original ? this.original[TOUCHED[t]] : null;

			if (had === null || typeof had === 'undefined') {
				this.input.removeAttribute(TOUCHED[t]);
			} else {
				this.input.setAttribute(TOUCHED[t], had);
			}
		}

		document.removeEventListener('mousedown', this.onDocumentDown, true);
		window.removeEventListener('scroll', this.onReflow, true);
		window.removeEventListener('resize', this.onReflow);

		if (openInstance === this) {
			openInstance = null;
		}
	};

	/** The address the last row leads to: the ordinary results page. */
	Instance.prototype.searchUrl = function (term, fromAiRow) {
		// A form may legally omit action, and then the search page is NOT the
		// site root: on a subdirectory or multisite install that is a different
		// address, so the fallback is the home URL WordPress itself reported.
		var action = this.form ? this.form.getAttribute('action') : '';
		var url = new URL(action || this.cfg.searchUrl || window.location.origin + '/', window.location.href);

		url.searchParams.set('s', term);

		// Carried over only when the field's own form had it, so the dropdown
		// and the results page agree about what was searched. WooCommerce's
		// form has it; the core search block does not.
		if (this.form && this.form.querySelector('input[name="post_type"]')) {
			url.searchParams.set('post_type', this.form.querySelector('input[name="post_type"]').value || 'product');
		}

		if (fromAiRow) {
			// Counted from the web server's own logs. Nothing about the visitor
			// travels with it and the API ignores it.
			url.searchParams.set('source', 'live');
		}

		return url.toString();
	};

	Instance.prototype.render = function (term, products, truncated) {
		var self = this;
		var list = this.list;

		while (list.firstChild) {
			list.removeChild(list.firstChild);
		}

		this.rows = [];
		this.active = -1;
		this.input.removeAttribute('aria-activedescendant');

		var aiRow = this.buildLastRow(term);

		// With nothing matched by name, the last row IS the answer, so it goes
		// to the top as the main action rather than sitting under a message.
		if (!products.length) {
			list.appendChild(aiRow);
			this.rows.push(aiRow);

			// Only when nothing matched AND the server did not say it was
			// holding more. See the note where `truncated` is worked out.
			// And never under a row that offers AI: that search may well find
			// something, so the message would talk the shopper out of it.
			if (!truncated && !this.cfg.ai) {
				var none = document.createElement('li');
				none.className = 'queryra-ls__none';
				none.appendChild(document.createTextNode(this.cfg.i18n.none));
				list.appendChild(none);
			}

			this.announce(0, truncated);
			this.open();
			return;
		}

		products.forEach(function (product, index) {
			list.appendChild(self.buildProductRow(product, term, index));
		});

		list.appendChild(aiRow);
		this.rows.push(aiRow);

		this.announce(products.length);
		this.open();
	};

	/** Only the row that leads to the results page, for when the API failed. */
	Instance.prototype.renderLastRowOnly = function (term) {
		var list = this.list;

		while (list.firstChild) {
			list.removeChild(list.firstChild);
		}

		this.rows = [];
		this.active = -1;
		this.input.removeAttribute('aria-activedescendant');

		var last = this.buildLastRow(term);
		list.appendChild(last);
		this.rows.push(last);

		this.status.textContent = '';
		this.open();
	};

	Instance.prototype.buildProductRow = function (product, term, index) {
		var item = document.createElement('li');
		item.className = 'queryra-ls__item';
		item.id = this.id + '-opt-' + index;
		item.setAttribute('role', 'option');
		item.setAttribute('aria-selected', 'false');

		var link = document.createElement('a');
		link.className = 'queryra-ls__link';
		link.href = product.permalink || '#';
		link.tabIndex = -1;

		var image = product.images && product.images.length ? product.images[0] : null;

		if (image && image.thumbnail) {
			var img = document.createElement('img');
			img.className = 'queryra-ls__thumb';
			img.src = image.thumbnail;
			img.alt = image.alt || '';
			img.loading = 'lazy';
			// The response carries no dimensions at all, so the box is fixed in
			// CSS instead; without that the rows jump as thumbnails arrive.
			link.appendChild(img);
		}

		var text = document.createElement('span');
		text.className = 'queryra-ls__text';

		var name = document.createElement('span');
		name.className = 'queryra-ls__name';
		name.appendChild(nameNodes(String(product.name || ''), term));
		text.appendChild(name);

		var price = priceText(product);

		if (price) {
			var priceNode = document.createElement('span');
			priceNode.className = 'queryra-ls__price';
			priceNode.appendChild(document.createTextNode(price));
			text.appendChild(priceNode);
		}

		link.appendChild(text);
		item.appendChild(link);

		this.rows.push(item);

		return item;
	};

	Instance.prototype.buildLastRow = function (term) {
		var item = document.createElement('li');
		item.className = 'queryra-ls__item queryra-ls__item--all';
		item.id = this.id + '-opt-all';
		item.setAttribute('role', 'option');
		item.setAttribute('aria-selected', 'false');

		var link = document.createElement('a');
		link.className = 'queryra-ls__link queryra-ls__link--all';
		link.href = this.searchUrl(term, this.cfg.ai);
		link.tabIndex = -1;

		// "Search with AI" only when a search really would reach Queryra; the
		// state was decided in PHP while the page rendered.
		var pattern = this.cfg.ai ? this.cfg.i18n.withAi : this.cfg.i18n.plain;
		// The quotation marks used to be added here, which meant a Polish shop
		// got English ones whatever its language pack said, and a shop owner
		// writing their own text could not change them. They are part of the
		// sentence now, so whoever writes the sentence owns them.
		//
		// A function replacement, because the shopper's text IS the
		// replacement: "$&" or "$'" inside it would otherwise be read as a
		// replacement pattern and rewrite the sentence. With a string as the
		// thing searched for, only the FIRST "%s" is substituted - said out
		// loud under the field in the panel, so nobody writes two and wonders.
		var label = pattern.replace('%s', function () { return term; });

		link.appendChild(document.createTextNode(label));
		item.appendChild(link);

		return item;
	};

	Instance.prototype.announce = function (count, truncated) {
		var shown = String(count);

		if (!count && (truncated || this.cfg.ai)) {
			// Nothing to show, but the server reported more matches than it
			// sent, or the AI search in the list has not been tried yet, so
			// "no products matched" would be false. There is no honest
			// sentence here that is not a new string to translate, and silence
			// is not a lie - the row that leads to the results page is still in
			// the list and still reachable.
			this.status.textContent = '';
			return;
		}

		// One pattern with a number in it, never a plural choice: picking
		// between forms here means hard-coding English's two, and Polish has
		// three.
		this.status.textContent = count
			? this.cfg.i18n.count.replace('%s', function () { return shown; })
			: this.cfg.i18n.none;
	};

	Instance.prototype.move = function (delta) {
		if (this.panel.hidden || !this.rows.length) {
			return;
		}

		var next = this.active + delta;

		if (next < -1) {
			next = this.rows.length - 1;
		}
		if (next >= this.rows.length) {
			next = -1;
		}

		if (this.active >= 0 && this.rows[this.active]) {
			this.rows[this.active].setAttribute('aria-selected', 'false');
			this.rows[this.active].classList.remove('is-active');
		}

		this.active = next;

		if (next < 0) {
			this.input.removeAttribute('aria-activedescendant');
			return;
		}

		var row = this.rows[next];
		row.setAttribute('aria-selected', 'true');
		row.classList.add('is-active');
		this.input.setAttribute('aria-activedescendant', row.id);

		if (typeof row.scrollIntoView === 'function') {
			row.scrollIntoView({ block: 'nearest' });
		}
	};

	Instance.prototype.openActive = function () {
		if (this.active < 0 || !this.rows[this.active]) {
			return false;
		}

		var link = this.rows[this.active].querySelector('a');

		if (!link) {
			return false;
		}

		window.location.href = link.href;

		return true;
	};

	Instance.prototype.onKey = function (e) {
		if (e.key === 'ArrowDown') {
			e.preventDefault();
			this.move(1);
			return;
		}
		if (e.key === 'ArrowUp') {
			e.preventDefault();
			this.move(-1);
			return;
		}
		if (e.key === 'Enter') {
			// Nothing selected means the form submits as it always did.
			if (this.openActive()) {
				e.preventDefault();
			}
			return;
		}
		if (e.key === 'Escape') {
			// Outside the guard below on purpose: a dismissal that lands before
			// the panel ever opened — a pasted term still inside the debounce —
			// has to be honoured too.
			this.cancel();

			if (!this.panel.hidden) {
				// Stopped only while our panel is open, so the first Escape
				// dismisses the suggestions and a second one still reaches the
				// core search block, which collapses the field itself.
				e.stopPropagation();
				// And prevented, because a browser clears an
				// <input type="search"> on Escape all by itself: without this
				// the first Escape would dismiss the panel AND wipe what the
				// shopper typed. Measured in Chrome on the test site. The
				// second Escape, with the panel already closed, is not touched
				// — then clearing the field is what the shopper asked for.
				e.preventDefault();
				this.close();
			}
			return;
		}
		if (e.key === 'Tab') {
			this.cancel();
			this.close();
		}
	};

	/**
	 * Drop work the shopper has just dismissed.
	 *
	 * Without this, closing the panel only hid it: the debounce timer still
	 * fired, the answer still arrived, render() still called open() — and the
	 * panel came back under a field the shopper had already left, wearing
	 * role="combobox" and aria-expanded="true" that nothing would take off,
	 * because the next Escape goes to whatever now has focus.
	 *
	 * Deliberately NOT inside close(): the fetch error path closes the panel
	 * too, and aborting from there would kill the newer request that replaced
	 * the aborted one.
	 */
	Instance.prototype.cancel = function () {
		if (this.timer) {
			window.clearTimeout(this.timer);
			this.timer = null;
		}
		if (this.controller) {
			this.controller.abort();
			this.controller = null;
		}
	};

	Instance.prototype.onInput = function () {
		var term = this.input.value.trim();

		if (term === this.term) {
			// Unchanged term, so no request — but if the panel was dismissed with
			// Escape and we still hold the answer, show it again rather than
			// leaving a field that looks dead.
			if (this.panel.hidden && term.length >= this.cfg.min && this.memory[term]) {
				this.render(term, this.memory[term].rows, this.memory[term].truncated);
			}
			return;
		}

		this.term = term;

		if (this.timer) {
			window.clearTimeout(this.timer);
		}

		if (term.length < this.cfg.min) {
			this.close();
			return;
		}

		var self = this;

		this.timer = window.setTimeout(function () {
			self.fetch(term);
		}, this.cfg.debounce);
	};

	/**
	 * One call to the Store API, and what it says about the size of the match.
	 *
	 * Pulled out of fetch() because the word-by-word fallback makes a second
	 * one, and both have to carry the same visibility filter, the same field
	 * list and the same cache-busting parameter - a copy of any of those would
	 * be a hole the first time somebody edited only one of them.
	 *
	 * @param {string}  term   what the shopper typed (for nothing but the cache key)
	 * @param {number}  per    how many rows to ask for
	 * @param {Object}  signal AbortSignal shared by every request for this term
	 * @param {string=} over   search this instead of the whole term
	 */
	Instance.prototype.ask = function (term, per, signal, over) {
		var url = new URL(this.cfg.rest, window.location.href);

		url.searchParams.set('search', over === undefined ? term : over);
		// Without this the route leaks products the shop hides from search:
		// the default is no visibility filtering at all, and the enum value
		// "any" filters nothing either.
		url.searchParams.set('catalog_visibility', 'search');
		url.searchParams.set('per_page', String(per));
		url.searchParams.set('_fields', 'id,name,permalink,sku,prices,price_html,images,is_password_protected');
		// The route sends no Cache-Control and its Vary does not mention
		// Cookie, so a shared cache keyed on the address could hand one
		// customer's role prices to another. A unique address per request is
		// the only part of that we control.
		url.searchParams.set('_t', String(Date.now()));

		return window.fetch(url.toString(), {
			credentials: 'same-origin',
			signal: signal
		}).then(function (response) {
			if (!response.ok) {
				throw new Error('http');
			}

			// Same-origin, so this header is readable without CORS exposure.
			var total = parseInt(response.headers.get('X-WP-Total'), 10);

			return response.json().then(function (products) {
				return {
					products: Array.isArray(products) ? products : [],
					total: isNaN(total) ? 0 : total
				};
			});
		});
	};

	Instance.prototype.fetch = function (term) {
		var self = this;

		var cached = this.memory[term];
		if (cached) {
			this.render(term, cached.rows, cached.truncated);
			return;
		}

		if (this.controller) {
			this.controller.abort();
		}

		var controller = typeof AbortController === 'function' ? new AbortController() : null;
		this.controller = controller;

		// Both requests below share this one signal, so a newer keystroke kills
		// the whole chain and not just whichever half was in flight.
		var signal = controller ? controller.signal : undefined;

		this.ask(term, this.cfg.fetch, signal).then(function (first) {
			// The answer to a term the shopper has already typed past is not an
			// answer any more.
			if (self.input.value.trim() !== term) {
				return null;
			}

			var list = words(term);

			// The phrase found something, or there is only one word and nothing
			// left to relax. Either way this is today's path, at today's cost.
			if (first.products.length || list.length < 2) {
				return { products: first.products, total: first.total };
			}

			// Nothing, and more than one word. The route's `search` is one
			// contiguous LIKE, so "cocolo gel" misses "Cocolo Shower Gel" while
			// the shop's own results page finds it - measured. Ask once more for
			// the longest word, which is the likeliest to be the selective one,
			// and keep only the rows carrying every other word as well.
			var probe = longestWord(list);
			var rest = [];
			for (var i = 0; i < list.length; i++) {
				if (list[i] !== probe) {
					rest.push(list[i]);
				}
			}

			return self.ask(term, self.cfg.fetchWide, signal, probe).then(function (second) {
				if (self.input.value.trim() !== term) {
					return null;
				}

				return {
					products: second.products.filter(function (product) {
						return hasEveryWord(product, rest);
					}),
					total: second.total
				};
			});
		}).then(function (answer) {
			if (answer === null) {
				return;
			}

			var ranked = self.rank(answer.products, term);

			// The route reports the real size of the match in X-WP-Total while
			// sending only per_page rows. With nothing to show AND more matches
			// than we asked for, "No products matched" would be a sentence the
			// server has already contradicted, so the dropdown keeps quiet about
			// it and leaves the row that leads to the full results page.
			var truncated = !ranked.length && answer.total > 0;

			self.memory[term] = { rows: ranked, truncated: truncated };
			self.render(term, ranked, truncated);
		}).catch(function (error) {
			// A newer letter aborted this one, so the request that replaced it
			// owns the panel now: leave what is on screen alone.
			if (error && error.name === 'AbortError') {
				return;
			}

			// An answer for a term the shopper has already typed past must not
			// tear down the panel that is showing the current one.
			if (self.input.value.trim() !== term) {
				return;
			}

			// The Store API is unreachable, but the results page is not: it
			// does not depend on it. So the last row stays and everything else
			// goes, with no message to dismiss.
			self.renderLastRowOnly(term);
		});
	};

	/**
	 * Rank and trim: the route has no relevance ordering and returns by date.
	 *
	 * Password-protected products are dropped here, because the route cannot
	 * exclude them server-side — only report whether they are protected.
	 */
	Instance.prototype.rank = function (products, term) {
		var cfg = this.cfg;
		var wordList = words(term);

		var scored = products.filter(function (product) {
			return product && !product.is_password_protected;
		}).map(function (product, index) {
			var name = String(product.name || '');
			var at = matchIndex(name, term);
			var sku = String(product.sku || '');
			var skuAt = sku ? matchIndex(sku, term) : -1;
			var score;

			// Tiers 0-3 are the whole phrase and are untouched, so nothing that
			// ranks somewhere today can be pushed below something that does not.
			// 4 and 5 are new and sit under all of them: they are the rows the
			// word-by-word fallback brings back, which match every word but not
			// the phrase. Without a tier of their own they all landed in the old
			// "somewhere we cannot see" bucket and came out in date order, so a
			// code match could end up under a name match it should outrank.
			if (at === 0) {
				score = 0;              // the name starts with what was typed
			} else if (at > 0) {
				score = 1;              // the name contains it
			} else if (skuAt === 0) {
				score = 2;              // the code starts with it
			} else if (skuAt > 0) {
				score = 3;              // the code contains it
			} else if (wordList.length > 1 && fold(name).indexOf(fold(wordList[0])) !== -1
				&& hasEveryWord({ name: name, sku: '' }, wordList)) {
				score = 4;              // every word is in the name, in some order
			} else if (wordList.length > 1 && hasEveryWord(product, wordList)) {
				score = 5;              // every word, counting the code too
			} else {
				score = 6;              // matched somewhere we cannot see
			}

			return { product: product, score: score, index: index };
		});

		scored.sort(function (a, b) {
			return a.score === b.score ? a.index - b.index : a.score - b.score;
		});

		return scored.slice(0, cfg.limit).map(function (entry) {
			return entry.product;
		});
	};

	/** Attach to one field, or return the instance it already has. */
	function attach(input, cfg) {
		if (!instances) {
			return null;
		}

		var existing = instances.get(input);

		if (existing) {
			return existing;
		}

		var instance = new Instance(input, cfg);
		instances.set(input, instance);

		return instance;
	}

	/**
	 * Entry point, called by the bootstrap with the field that was touched.
	 *
	 * The listeners are delegated and in the capture phase, so fields that
	 * appear later — an Elementor popup, an off-canvas drawer, a header
	 * rendered by AJAX, a node cloned out of a <template> — are served with no
	 * rescanning and no observer. A WeakMap hit makes double attachment
	 * structurally impossible, which a dataset marker would not: that survives
	 * cloneNode and would make a cloned field look already-handled.
	 */
	window.queryraLiveSearch = function (cfg, pending) {
		if (window.queryraLiveSearchReady) {
			// A second copy of this file would have its own WeakMap, its own
			// counter and its own openInstance, so attaching here would build a
			// second panel carrying the live one's element ids. The copy that is
			// ready saw the very event that loaded this one, so the field is
			// already served.
			return;
		}

		window.queryraLiveSearchReady = true;

		document.addEventListener('focusin', function (e) {
			if (qualifies(e.target, cfg)) {
				attach(e.target, cfg);
			}
		}, true);

		document.addEventListener('input', function (e) {
			if (!qualifies(e.target, cfg)) {
				return;
			}
			var instance = attach(e.target, cfg);
			if (instance) {
				instance.onInput();
			}
		}, true);

		document.addEventListener('keydown', function (e) {
			if (!instances || !qualifies(e.target, cfg)) {
				return;
			}
			var instance = instances.get(e.target);
			if (instance) {
				instance.onKey(e);
			}
		}, true);

		if (pending && qualifies(pending, cfg)) {
			var instance = attach(pending, cfg);
			if (instance && pending.value.trim().length >= cfg.min) {
				instance.onInput();
			}
		}
	};
})();
