/**
 * The cards an owner sees before connecting an account. No jQuery, no request
 * to Queryra: the only calls are to this site's own admin-ajax.php and to the
 * shop page, both on the owner's own server.
 */
(function () {
	'use strict';

	// "Create free account" opens the signup tab and leaves a key field behind;
	// "I already have an API key" shows the same field without the hint.
	document.querySelectorAll('[data-queryra-reveal]').forEach(function (link) {
		link.addEventListener('click', function (e) {
			var box = document.getElementById(link.getAttribute('data-queryra-reveal'));
			var isNew = link.getAttribute('data-queryra-new') === '1';

			if (!box) {
				return;
			}

			box.classList.add('is-open');

			var hint = box.querySelector('.queryra-ob-keyhint');
			if (hint) {
				hint.hidden = !isNew;
			}

			if (!isNew) {
				e.preventDefault();
				var input = box.querySelector('input[type="password"]');
				if (input) {
					input.focus();
				}
			}
		});
	});

	var cfg = window.queryraOnboarding;
	var card = document.getElementById('queryra-ob-live');

	if (!cfg || !card) {
		return;
	}

	var error = document.getElementById('queryra-ob-live-error');
	var nobox = document.getElementById('queryra-ob-nobox');
	var field = document.getElementById('queryra-ob-try');

	/**
	 * Look for a search box on the real shop page.
	 *
	 * Read in the browser because the server cannot tell: a theme header, a
	 * widget and a page builder all print one without WordPress knowing. A box
	 * added by a script after load is still missed, hence "we couldn't find",
	 * and a page that cannot be read says nothing at all.
	 */
	function lookForSearchBox() {
		if (!nobox || !window.fetch || !window.DOMParser) {
			return;
		}

		fetch(cfg.shopUrl, { credentials: 'same-origin' }).then(function (r) {
			return r.ok ? r.text() : null;
		}).then(function (html) {
			if (html === null) {
				return;
			}
			var page = new DOMParser().parseFromString(html, 'text/html');
			var found = Array.prototype.some.call(
				page.querySelectorAll('input[name="s"]:not([type="hidden"]):not([type="submit"]), ' + cfg.live.skipWrappers.join(',')),
				function (el) { return !el.closest('#wpadminbar'); }
			);
			nobox.hidden = found;
		}).catch(function () {});
	}

	function show(on) {
		card.setAttribute('data-on', on ? '1' : '0');
		if (on) {
			lookForSearchBox();
			if (field) {
				field.focus();
			}
		}
	}

	function save(on, button) {
		var body = new URLSearchParams({ action: 'queryra_wizard_set_live_search', nonce: cfg.nonce, on: on ? '1' : '0' });

		button.disabled = true;
		error.hidden = true;

		fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body }).then(function (r) {
			return r.json();
		}).then(function (res) {
			if (!res || !res.success) {
				throw new Error('refused');
			}
			show(on);
		}).catch(function () {
			error.textContent = cfg.failed;
			error.hidden = false;
		}).then(function () {
			button.disabled = false;
		});
	}

	['on', 'off'].forEach(function (state) {
		var button = document.getElementById('queryra-ob-live-' + state);
		if (button) {
			button.addEventListener('click', function () { save(state === 'on', button); });
		}
	});

	var copy = document.getElementById('queryra-ob-copy');
	if (copy) {
		copy.addEventListener('click', function () {
			var was = copy.textContent;
			if (!navigator.clipboard) {
				return;
			}
			navigator.clipboard.writeText(copy.getAttribute('data-copy')).then(function () {
				copy.textContent = cfg.copied;
				setTimeout(function () { copy.textContent = was; }, 1500);
			}, function () {});
		});
	}

	// The same script the shop runs, on the same products. A suggestion opens
	// in a new tab here, so trying it does not lose the setup screen.
	if (field && window.queryraLiveSearch) {
		window.queryraLiveSearch(cfg.live, null);
		document.addEventListener('click', function (e) {
			var link = e.target.closest ? e.target.closest('.queryra-ls a, a.queryra-ls__link') : null;
			if (link) {
				link.target = '_blank';
				link.rel = 'noopener';
			}
		}, true);
	}

	if (card.getAttribute('data-on') === '1') {
		lookForSearchBox();
	}
})();
