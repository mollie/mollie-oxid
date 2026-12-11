/**
 * Mollie express component (Apple Pay, Google Pay and PayPal buttons) on the basket and the product details page
 *
 * Flow: createSession (shop) -> Mollie.Checkout(clientAccessToken) -> express component mounted into each container
 * -> submit event -> validateSubmit (shop) -> payment in the wallet -> Mollie redirects to the shop
 * While the express checkout is running, the normal action buttons of the page are disabled (lock/unlock)
 */
(function () {
    if (window.mollieExpressInit) { // file can be loaded again when a widget is reloaded
        window.mollieExpressInit();
        return;
    }

    var MOLLIE_JS_URL = 'https://js.mollie.com/v2/mollie.js';
    var WALLETS = ['applepay', 'googlepay', 'paypal'];
    var SUBMIT_BLOCKS_REFRESH_MS = 5 * 60 * 1000;
    var DETAILS_CHANGE_DELAY_MS = 600;

    /**
     * Normal action buttons of the page (all standard themes), disabled while an express checkout is running
     */
    var NORMAL_BUTTONS = {
        basket: 'button.nextStep', // "Continue to the next step"
        details: '#toBasket' // "Add to cart"
    };
    var DISABLED_ATTRIBUTE = 'data-mollie-express-disabled';
    var LOCK_CHECK_INTERVAL_MS = 500;
    var LOCK_MIN_MS = 1500; // time for the wallet to open its dialog or popup after the click

    var mollieJsPromise = null;
    var groupCounter = 0;

    /**
     * Mollie shows the wallet dialog (i.e. the QR code of Apple Pay) by switching the iframe of the buttons to
     * position: fixed. The buttons are scaled down with a transform in mollie.css, but a transformed element is the
     * frame of fixed elements in it, so the dialog would only cover a scaled area next to the buttons.
     * The container gets a class while the iframe is fixed, the scaling is removed for this time.
     *
     * @param {HTMLElement} container
     * @param {HTMLElement} target element the component is mounted into
     * @param {Function} onOpen called when the wallet dialog was opened
     * @param {Function} onClose called when the wallet dialog was closed
     */
    function watchFullScreen(container, target, onOpen, onClose) {
        var iframe = target.querySelector('iframe');
        if (iframe === null || typeof MutationObserver === 'undefined') {
            return;
        }

        var isFullScreen = false;
        var update = function () {
            var wasFullScreen = isFullScreen;
            isFullScreen = window.getComputedStyle(iframe).position === 'fixed';
            container.classList.toggle('mollie-express-fullscreen', isFullScreen);
            if (wasFullScreen === false && isFullScreen === true) {
                onOpen();
            }
            if (wasFullScreen === true && isFullScreen === false) {
                onClose();
            }
        };
        new MutationObserver(update).observe(iframe, {attributes: true, attributeFilter: ['class', 'style']});
        update();
    }

    /**
     * Loads mollie.js v2 once
     *
     * @return {Promise}
     */
    function loadMollieJs() {
        if (typeof window.Mollie !== 'undefined') {
            return Promise.resolve();
        }
        if (mollieJsPromise === null) {
            mollieJsPromise = new Promise(function (resolve, reject) {
                var script = document.createElement('script');
                script.src = MOLLIE_JS_URL;
                script.onload = resolve;
                script.onerror = function () {
                    mollieJsPromise = null;
                    reject(new Error('mollie.js could not be loaded'));
                };
                document.head.appendChild(script);
            });
        }
        return mollieJsPromise;
    }

    /**
     * Sends a POST request to the express controller of the shop
     *
     * @param {string} shopUrl
     * @param {URLSearchParams} params
     * @return {Promise<Object>}
     */
    function sendRequest(shopUrl, params) {
        return fetch(shopUrl + 'index.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: params.toString()
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('HTTP ' + response.status);
            }
            return response.json();
        });
    }

    /**
     * All containers of one page type (i.e. basket top and bottom) share one session and one checkout
     *
     * @param {string} source basket|details
     * @param {HTMLElement[]} containers
     * @constructor
     */
    function ExpressGroup(source, containers) {
        this.source = source;
        this.containers = containers;
        this.shopUrl = containers[0].getAttribute('data-shop-url');
        this.stoken = containers[0].getAttribute('data-stoken') || ''; // createSession returns a new one if the session was started with it
        this.form = source === 'details' ? containers[0].closest('form') : null;
        this.checkout = null;
        this.components = [];
        this.expressSessionId = null;
        this.productParams = '';
        this.submittedAt = 0;
        this.refreshTimer = null;
        this.changeTimer = null;
        this.startCounter = 0; // only the response of the last start is mounted
        this.submitHandler = this.onSubmit.bind(this);
        this.isDialogOpen = false;
        this.lockedAt = 0;
        this.lockInterval = null;
    }

    /**
     * Disables the normal action buttons of the page ("Add to cart" / "Continue to the next step") while an express
     * checkout is running, so the basket can not be changed or the normal checkout started at the same time.
     * Only buttons that were enabled are disabled, so they are enabled again with unlock.
     * While locked, it is checked regularly if the express checkout is still running (see unlockIfIdle).
     */
    ExpressGroup.prototype.lock = function () {
        var self = this;
        this.lockedAt = Date.now();
        if (this.lockInterval === null) {
            this.lockInterval = setInterval(function () {
                self.unlockIfIdle();
            }, LOCK_CHECK_INTERVAL_MS);
        }

        var buttons = document.querySelectorAll(NORMAL_BUTTONS[this.source]);
        Array.prototype.forEach.call(buttons, function (button) {
            if (button.disabled === false) {
                button.disabled = true;
                button.setAttribute(DISABLED_ATTRIBUTE, '1');
            }
        });
    };

    ExpressGroup.prototype.unlock = function () {
        clearInterval(this.lockInterval);
        this.lockInterval = null;
        var buttons = document.querySelectorAll(NORMAL_BUTTONS[this.source] + '[' + DISABLED_ATTRIBUTE + ']');
        Array.prototype.forEach.call(buttons, function (button) {
            button.disabled = false;
            button.removeAttribute(DISABLED_ATTRIBUTE);
        });
    };

    /**
     * @return {boolean} true while the customer is redirected to the shop after a confirmed payment
     */
    ExpressGroup.prototype.isPaymentStarted = function () {
        return this.submittedAt !== 0 && Date.now() - this.submittedAt < SUBMIT_BLOCKS_REFRESH_MS;
    };

    /**
     * The buttons are unlocked when the express checkout is not running anymore, without a click of the customer
     * (the focus stays in the iframe of the buttons after the wallet was closed):
     * - the wallet dialog in the page (i.e. QR code of Apple Pay) is closed
     * - no wallet popup (i.e. PayPal) has the focus anymore, the browser window of the shop is active again
     * - no payment was confirmed, the customer is redirected to the shop then (unlocked after SUBMIT_BLOCKS_REFRESH_MS
     *   if the redirect does not happen)
     */
    ExpressGroup.prototype.unlockIfIdle = function () {
        if (this.isDialogOpen === true || this.isPaymentStarted() === true) {
            return;
        }
        if (Date.now() - this.lockedAt < LOCK_MIN_MS || document.hasFocus() === false) {
            return;
        }
        this.unlock();
    };

    /**
     * @return {boolean} true if the focus is in the iframe of one of the express components (a wallet button was clicked)
     */
    ExpressGroup.prototype.hasFocus = function () {
        var element = document.activeElement;
        return element !== null && element.tagName === 'IFRAME' && this.containers.some(function (container) {
            return container.contains(element);
        });
    };

    /**
     * Clicks into the cross-origin iframe of the express buttons can not be observed, but the focus moves into it
     */
    ExpressGroup.prototype.watchFocus = function () {
        var self = this;
        window.addEventListener('blur', function () {
            setTimeout(function () { // activeElement is the iframe only after the blur event
                if (self.checkout !== null && self.hasFocus()) {
                    self.lock();
                }
            }, 0);
        });
        window.addEventListener('pageshow', function (event) {
            if (event.persisted !== true || self.submittedAt === 0) {
                return;
            }
            // back from the wallet or the shop with the back button: the page comes from the browser cache,
            // the express session was used already
            self.submittedAt = 0;
            self.isDialogOpen = false;
            self.unlock();
            self.refresh();
        });
    };

    /**
     * Returns the product parameters of the details form (article, amount, selection lists, persistent params)
     *
     * @return {string}
     */
    ExpressGroup.prototype.getProductParams = function () {
        var params = new URLSearchParams();
        if (this.form === null) {
            return params.toString();
        }

        var formData = new FormData(this.form);
        formData.forEach(function (value, name) {
            if (name === 'aid' || name === 'am' || name.indexOf('sel[') === 0 || name.indexOf('persparam[') === 0) {
                params.append(name, value);
            }
        });
        return params.toString();
    };

    /**
     * @param {string} fnc
     * @return {URLSearchParams}
     */
    ExpressGroup.prototype.getRequestParams = function (fnc) {
        var params = new URLSearchParams(fnc === 'createSession' ? this.productParams : '');
        params.set('cl', 'mollieExpress');
        params.set('fnc', fnc);
        params.set('source', this.source);
        params.set('stoken', this.stoken);
        return params;
    };

    /**
     * Sends createSession. On a first visit the shop session is started with this request, the shop returns its token
     * then and the request is sent again with it.
     *
     * @return {Promise<Object>}
     */
    ExpressGroup.prototype.requestSession = function () {
        var self = this;
        return sendRequest(this.shopUrl, this.getRequestParams('createSession'))
            .then(function (response) {
                if (response && response.retry === true && response.stoken && response.stoken !== self.stoken) {
                    self.stoken = response.stoken;
                    return sendRequest(self.shopUrl, self.getRequestParams('createSession'));
                }
                return response;
            });
    };

    /**
     * @return {boolean}
     */
    ExpressGroup.prototype.isInDocument = function () {
        return this.containers.some(function (container) {
            return document.body.contains(container);
        });
    };

    ExpressGroup.prototype.start = function () {
        var self = this;
        var startNumber = ++this.startCounter;
        this.productParams = this.getProductParams();

        return Promise.all([this.requestSession(), loadMollieJs()])
            .then(function (results) {
                if (startNumber !== self.startCounter) {
                    return; // the selection was changed in the meantime, the session of the new start is mounted
                }
                var response = results[0];
                if (!response || response.success !== true) {
                    self.hide();
                    return;
                }
                self.mount(response);
            })
            .catch(function (error) {
                if (startNumber !== self.startCounter) {
                    return;
                }
                console.warn('Mollie express buttons could not be initialized:', error);
                self.hide();
            });
    };

    /**
     * @param {Object} response of createSession
     */
    ExpressGroup.prototype.mount = function (response) {
        var self = this;
        var buttons = {};
        WALLETS.forEach(function (wallet) {
            buttons[wallet] = {visibility: response.wallets.indexOf(wallet) !== -1 ? 'automatic' : 'hidden'};
        });

        this.expressSessionId = response.id;
        this.stoken = response.stoken;
        this.checkout = window.Mollie.Checkout(response.clientAccessToken, {locale: response.locale});
        this.checkout.on('submit', this.submitHandler);

        this.containers.forEach(function (container) {
            container.setAttribute('data-wallets', String(response.wallets.length)); // the width of the buttons depends on their number
            var target = container.querySelector('.mollie-express-buttons');
            target.innerHTML = '';
            try {
                var component = self.checkout.create('express-component', {buttons: buttons});
                self.components.push(component);
                Promise.resolve(component.mount('#' + target.id))
                    .then(function () {
                        container.style.display = '';
                        watchFullScreen(container, target, function () {
                            self.isDialogOpen = true;
                            self.lock();
                        }, function () {
                            self.isDialogOpen = false;
                            self.onDialogClosed();
                        });
                    })
                    .catch(function (error) {
                        console.warn('Mollie express component could not be mounted:', error);
                        container.style.display = 'none';
                    });
            } catch (error) {
                console.warn('Mollie express component could not be created:', error);
                container.style.display = 'none';
            }
        });

        this.scheduleRefresh(response.refreshIn * 1000); // a new session is created before the old one expires
    };

    ExpressGroup.prototype.unmount = function () {
        this.components.forEach(function (component) {
            if (typeof component.unmount === 'function') {
                try {
                    component.unmount();
                } catch (error) {
                    console.warn(error);
                }
            }
        });
        this.components = [];

        if (this.checkout !== null && typeof this.checkout.off === 'function') {
            this.checkout.off('submit', this.submitHandler);
        }
        this.checkout = null;
        this.expressSessionId = null;

        this.containers.forEach(function (container) {
            container.querySelector('.mollie-express-buttons').innerHTML = '';
        });
    };

    ExpressGroup.prototype.hide = function () {
        this.containers.forEach(function (container) {
            container.style.display = 'none';
        });
    };

    ExpressGroup.prototype.refresh = function () {
        clearTimeout(this.refreshTimer);
        this.unmount();
        this.start();
    };

    /**
     * @param {number} delay
     */
    ExpressGroup.prototype.scheduleRefresh = function (delay) {
        var self = this;
        clearTimeout(this.refreshTimer);
        this.refreshTimer = setTimeout(function () {
            if (!self.isInDocument()) {
                self.unmount();
                return;
            }
            if (self.isPaymentStarted() === true) { // wallet sheet may still be open
                self.scheduleRefresh(SUBMIT_BLOCKS_REFRESH_MS);
                return;
            }
            self.refresh();
        }, delay);
    };

    /**
     * Details page: a new session is needed when amount, selection lists or persistent params change
     */
    ExpressGroup.prototype.watchProductForm = function () {
        var self = this;
        if (this.form === null) {
            return;
        }

        var onChange = function () {
            clearTimeout(self.changeTimer);
            self.changeTimer = setTimeout(function () {
                if (self.getProductParams() !== self.productParams && self.isInDocument()) {
                    self.hideError();
                    self.refresh();
                }
            }, DETAILS_CHANGE_DELAY_MS);
        };
        this.form.addEventListener('change', onChange);
        this.form.addEventListener('input', onChange);
        this.form.addEventListener('click', onChange); // amount buttons of some themes change the value without an event
    };

    /**
     * @param {string} message
     */
    ExpressGroup.prototype.showError = function (message) {
        this.containers.forEach(function (container) {
            var error = container.querySelector('.mollie-express-error');
            error.textContent = message || container.getAttribute('data-error-message');
            error.style.display = '';
        });
    };

    ExpressGroup.prototype.hideError = function () {
        this.containers.forEach(function (container) {
            container.querySelector('.mollie-express-error').style.display = 'none';
        });
    };

    /**
     * Submit event of the express component: the shop checks the basket before the wallet payment starts
     *
     * @param {Object} event
     */
    ExpressGroup.prototype.onSubmit = function (event) {
        var self = this;
        event.defer();
        this.lock();
        this.hideError();

        if (this.form !== null && this.getProductParams() !== this.productParams) { // changed without a change event
            event.reject();
            this.showError(this.containers[0].getAttribute('data-selection-changed-message'));
            this.unlock();
            this.refresh();
            return;
        }

        var params = this.getRequestParams('validateSubmit');
        params.set('id', this.expressSessionId);

        sendRequest(this.shopUrl, params)
            .then(function (response) {
                if (response && response.success === true) {
                    self.submittedAt = Date.now();
                    event.resolve();
                    return;
                }
                event.reject();
                self.showError(response ? response.message : '');
            })
            .catch(function (error) {
                console.warn(error);
                event.reject();
                self.showError('');
            });
    };

    /**
     * The wallet dialog was closed: the articles are checked again and a message is shown if one can not be bought.
     * The wallet only shows that the address can not be delivered then, because Mollie calls the shipping callback
     * before the submit event.
     */
    ExpressGroup.prototype.onDialogClosed = function () {
        var self = this;
        if (this.isPaymentStarted() === true) {
            return; // the payment was started, the customer is redirected to the shop
        }

        var params = this.getRequestParams('validateSubmit');
        params.set('id', this.expressSessionId);

        sendRequest(this.shopUrl, params)
            .then(function (response) {
                if (response && response.success === true) {
                    self.hideError();
                } else if (response && response.message) {
                    self.showError(response.message);
                }
            })
            .catch(function (error) {
                console.warn(error);
            });
    };

    /**
     * Initializes all express containers of the page that are not initialized yet
     */
    window.mollieExpressInit = function () {
        var containersBySource = {};
        var containers = document.querySelectorAll('[data-mollie-express]:not([data-mollie-initialized])');
        Array.prototype.forEach.call(containers, function (container) {
            container.setAttribute('data-mollie-initialized', '1');
            var source = container.getAttribute('data-mollie-express');
            if (!containersBySource[source]) {
                containersBySource[source] = [];
            }
            containersBySource[source].push(container);
        });

        Object.keys(containersBySource).forEach(function (source) {
            containersBySource[source].forEach(function (container) {
                var target = container.querySelector('.mollie-express-buttons');
                groupCounter++;
                target.id = target.id + '_' + groupCounter; // ids have to be unique after a widget reload
            });
            var group = new ExpressGroup(source, containersBySource[source]);
            group.watchProductForm();
            group.watchFocus();
            group.start();
        });
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', window.mollieExpressInit);
    } else {
        window.mollieExpressInit();
    }
})();
