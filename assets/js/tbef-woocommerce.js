/* tbef-woocommerce.js - the WooCommerce newsletter checkbox.
 *
 * 1. Cart to checkout. The cart page has no address yet, so its box signs
 *    nobody up: a tick there is kept in this browser for a day and ticks the
 *    box on the checkout, where the buyer still sees it and can untick it.
 *    Unticking either box forgets it. Nothing but "ticked" is stored.
 *
 * 2. Block checkout. The classic checkout is a plain form and tbef-protect.js
 *    looks after it. The block checkout is drawn by WooCommerce's scripts, so
 *    this file watches its data store instead: while the newsletter box is
 *    ticked and an address is typed, the proof of work is solved with
 *    tbef-protect.js and sent with the order as extension data. Pressing
 *    Place order waits for the work (at most a few seconds) and then goes on,
 *    solved or not: the order always goes through.
 */
(function () {
    'use strict';

    var cfg = window.tbefWoo || {};

    var STORAGE = 'tbefNewsletter';
    var DAY     = 24 * 60 * 60 * 1000;
    var WAIT    = 8000;

    function remembered() {
        try {
            var v = JSON.parse(window.localStorage.getItem(STORAGE) || 'null');
            return !!(v && v.on && Date.now() - v.at < DAY);
        } catch (e) {
            return false;
        }
    }

    function remember(on) {
        try {
            if (on) {
                window.localStorage.setItem(STORAGE, JSON.stringify({ on: true, at: Date.now() }));
            } else {
                window.localStorage.removeItem(STORAGE);
            }
        } catch (e) {
            // Storage refused (private mode, policy): the tick is simply not carried.
        }
    }

    function boxes(name) {
        return document.querySelectorAll('input[type="checkbox"][name="' + name + '"]');
    }

    // ------------------------------------------------------------------
    // Cart and classic checkout
    // ------------------------------------------------------------------

    function sync() {
        var on = remembered();

        Array.prototype.forEach.call(boxes(cfg.cart), function (box) { box.checked = on; });

        if (!on) { return; }

        Array.prototype.forEach.call(boxes(cfg.checkbox), function (box) {
            if (box.checked) { return; }
            box.checked = true;
            // tbef-protect.js starts the work on change.
            box.dispatchEvent(new Event('change', { bubbles: true }));
        });
    }

    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t && t.type === 'checkbox' && (t.name === cfg.cart || t.name === cfg.checkbox)) {
            remember(t.checked);
        }
    }, true);

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', sync);
    } else {
        sync();
    }

    // WooCommerce redraws the cart totals and the payment area with jQuery.
    if (window.jQuery) {
        window.jQuery(document.body).on('updated_cart_totals updated_wc_div updated_checkout', sync);
    }

    // ------------------------------------------------------------------
    // Block checkout
    // ------------------------------------------------------------------

    function blockCheckout() {
        var data = window.wp && window.wp.data;
        var api  = window.tbefProtect || {};

        if (!data || typeof api.work !== 'function' || !document.querySelector('.wp-block-woocommerce-checkout')) { return; }

        var checkout;
        var cart;
        try {
            checkout = data.select('wc/store/checkout');
            cart     = data.select('wc/store/cart');
        } catch (e) {
            return;
        }
        if (!checkout || !cart || typeof checkout.getAdditionalFields !== 'function' || typeof cart.getCustomerData !== 'function') { return; }

        function state() {
            var fields   = data.select('wc/store/checkout').getAdditionalFields() || {};
            var customer = data.select('wc/store/cart').getCustomerData() || {};
            var email    = String(((customer.billingAddress || {}).email) || '').trim();
            return { on: fields[cfg.field] === true, email: email };
        }

        function send(result) {
            var actions = data.dispatch('wc/store/checkout');
            var set     = actions.setExtensionData || actions.__internalSetExtensionData;
            if (typeof set === 'function') {
                set(cfg.ns, { salt: result ? result.salt : '', nonce: result ? result.nonce : '' }, true);
            }
        }

        var key     = null; // The address being worked on, '' for none.
        var pending = null;
        var done    = '';   // The address the sent work is for.
        var lastOn  = null;
        var timer   = null;

        function start(email) {
            var p = pending = api.work(cfg.target, email).then(function (result) {
                if (p === pending) {
                    send(result);
                    done = result ? email : '';
                }
                return result;
            });
            return p;
        }

        function update() {
            var s = state();

            if (lastOn !== null && s.on !== lastOn) { remember(s.on); }
            lastOn = s.on;

            var k = s.on && s.email.indexOf('@') > 0 ? s.email : '';
            if (k === key) { return; }
            key = k;
            clearTimeout(timer);

            if (!k) {
                pending = null;
                done    = '';
                send(null);
                return;
            }

            timer = setTimeout(function () { start(k); }, 400);
        }

        data.subscribe(update);
        update();

        if (remembered() && !state().on) {
            var patch = {};
            patch[cfg.field] = true;
            data.dispatch('wc/store/checkout').setAdditionalFields(patch);
        }

        // Runs before WooCommerce's own handler, which listens lower down.
        document.addEventListener('click', function (e) {
            var button = e.target && e.target.closest ? e.target.closest('.wc-block-components-checkout-place-order-button') : null;
            if (!button) { return; }

            if (button.getAttribute('data-tbef-pass') === '1') {
                button.removeAttribute('data-tbef-pass');
                return;
            }

            var s = state();
            if (!s.on || s.email.indexOf('@') < 1 || done === s.email) { return; }

            e.preventDefault();
            e.stopImmediatePropagation();
            clearTimeout(timer);

            if (key !== s.email || !pending) {
                key = s.email;
                start(s.email);
            }

            Promise.race([
                pending,
                new Promise(function (resolve) { setTimeout(resolve, WAIT); })
            ]).then(function () {
                button.setAttribute('data-tbef-pass', '1');
                button.click();
            });
        }, true);
    }

    // The block checkout's own scripts have all run by the load event.
    if (document.readyState === 'complete') {
        blockCheckout();
    } else {
        window.addEventListener('load', blockCheckout);
    }
})();
