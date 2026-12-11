/* tbef-wc-blocks.js - proof of work for the newsletter checkboxes on the
 * WooCommerce Checkout block.
 *
 * The Checkout block is a React app that posts the order to the Store API, so
 * tbef-protect.js cannot add hidden fields to it. Instead, as soon as the
 * customer types an email address, this script solves the puzzle for each
 * checkbox with tbef-protect.js and hands the result to the checkout as
 * extension data ("tbef"), which is posted with the order.
 *
 * The email address is the first field of the Checkout block, so the work is
 * normally done long before the customer places the order. If it is not, the
 * order goes through as usual and only the newsletter signup is refused.
 */
(function () {
    'use strict';

    var config  = window.tbefWooCommerce || {};
    var protect = window.tbefProtect || {};
    var data    = window.wp && window.wp.data;
    var ns      = config.namespace || 'tbef';
    var targets = Array.isArray(config.targets) ? config.targets : [];

    if (!data || typeof data.subscribe !== 'function' || typeof protect.work !== 'function' || !targets.length) {
        return;
    }

    function currentEmail() {
        try {
            var cart     = data.select('wc/store/cart');
            var customer = cart && typeof cart.getCustomerData === 'function' ? cart.getCustomerData() : null;
            var billing  = customer && customer.billingAddress;
            // Trimmed and nothing else: the site relays the address the same way.
            return billing ? String(billing.email || '').trim() : '';
        } catch (e) {
            return '';
        }
    }

    function hand(pow) {
        try {
            var checkout = data.dispatch('wc/store/checkout');
            if (checkout && typeof checkout.setExtensionData === 'function') {
                checkout.setExtensionData(ns, { hp: '', pow: pow });
            }
        } catch (e) {
            // No checkout store on this page: nothing to hand the work to.
        }
    }

    var last  = null;
    var timer = null;

    function run(email) {
        Promise.all(targets.map(function (target) {
            return Promise.resolve(protect.work(target, email)).then(function (result) {
                return result ? { target: target, salt: String(result.salt), nonce: String(result.nonce) } : null;
            }, function () {
                return null;
            });
        })).then(function (results) {
            // Only for the address still in the form.
            if (email !== last) { return; }
            hand(results.filter(Boolean));
        });
    }

    function onChange() {
        var email = currentEmail();
        if (email === last) { return; }
        last = email;

        clearTimeout(timer);
        if (email.indexOf('@') < 1) {
            hand([]);
            return;
        }
        timer = setTimeout(function () { run(email); }, 400);
    }

    data.subscribe(onChange);
    onChange();
})();
