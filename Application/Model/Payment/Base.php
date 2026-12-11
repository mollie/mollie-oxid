<?php

namespace Mollie\Payment\Application\Model\Payment;

use Mollie\Payment\Application\Helper\User;
use Mollie\Payment\Application\Model\PaymentConfig;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Application\Model\Order;
use Mollie\Payment\Application\Helper\Payment;

abstract class Base
{
    /**
     * Payment id in the oxid shop
     *
     * @var string
     */
    protected $sOxidPaymentId = null;

    /**
     * Method code used for API request
     *
     * @var string
     */
    protected $sMolliePaymentCode = null;

    /**
     * Loaded payment config
     *
     * @var array
     */
    protected $aPaymentConfig = null;

    /**
     * Determines if the payment methods supports the order expiry mechanism
     *
     * @var bool
     */
    protected $blIsOrderExpirySupported = true;

    /**
     * Determines if the payment methods has to add a redirect url to the request
     *
     * @var bool
     */
    protected $blIsRedirectUrlNeeded = true;

    /**
     * Determines the default API to be used when not configured differently
     *
     * @var string
     */
    protected $sDefaultApi = 'payment';

    /**
     * Determines custom config template if existing, otherwise false
     *
     * @var string|bool
     */
    protected $sCustomConfigTemplate = false;

    /**
     * Determines custom frontend template if existing, otherwise false
     *
     * @var string|bool
     */
    protected $sCustomFrontendTemplate = false;

    /**
     * Determines if the payment method is hidden at first when payment list is displayed
     *
     * @var bool
     */
    protected $blIsMethodHiddenInitially = false;

    /**
     * Array with country-codes the payment method is restricted to
     * If property is set to false it is available to all countries
     *
     * @var array|false
     */
    protected $aBillingCountryRestrictedTo = false;

    /**
     * Determines if the payment method is only available for B2B orders
     * B2B mode is assumed when the company field in the billing address is filled
     *
     * @var bool
     */
    protected $blIsOnlyB2BSupported = false;

    /**
     * If filled, the payment method will only be shown if one of the allowed currencies is active in checkout
     *
     * @var array
     */
    protected $aAllowedCurrencies = [];

    /**
     * Determines if payment has to be captured manually
     *
     * @var bool
     */
    protected $blNeedsManualCapture = false;

    /**
     * Determines if a shipping address has to be sent every time
     *
     * @var bool
     */
    protected $blShippingAddressIsMandatory = false;

    /**
     * Determines if payment method is deprecated.
     * Deprecated methods are disabled, can't be used anymore and will be removed in a future release.
     * They stay in the module to allow finishing old orders where these methods have been used
     *
     * @var bool
     */
    protected $blMethodIsDeprecated = false;

    /**
     * @var bool
     */
    protected $blNeedsExtendedAddress = false;

    /**
     * @var string|false
     */
    protected $sCaptureMethod = false;

    /**
     * @var array|null
     */
    protected $aAvailableCaptureMethods = null;

    /**
     * @var bool
     */
    protected $blIsShippedCaptureSupported = false;

    /**
     * @var array|null
     */
    protected $aSoftRestrictions = null;

    /**
     * @var bool|null
     */
    protected $blHasHardRestrictions = null;

    /**
     * @var bool
     */
    protected $blIsOrderEmailOnWebhookNeeded = false;

    /**
     * true = the payment is completed later, so the status can still be "open" when the customer returns to the shop
     *
     * @var bool
     */
    protected $blIsOpenStatusOnReturnAllowed = false;

    /**
     * true = a declined payment can reach Mollie only shortly after the customer returned to the shop,
     * so an unfinished status is requested again on return (see OrderController::mollieRecheckUnfinishedStatusOnReturn)
     *
     * @var bool
     */
    protected $blIsStatusRecheckOnReturnNeeded = false;

    /**
     * Wallet code of the Mollie express component (applepay, googlepay, paypal) or false if the method has no express button
     *
     * @var string|false
     */
    protected $sExpressWallet = false;

    /**
     * true = the method can only be used with the express buttons and is not shown in the payment list of the checkout
     *
     * @var bool
     */
    protected $blIsExpressOnly = false;

    /**
     * Return Oxid payment id
     *
     * @return string
     */
    public function getOxidPaymentId()
    {
        return $this->sOxidPaymentId;
    }

    /**
     * Return Mollie payment code
     *
     * @return string
     */
    public function getMolliePaymentCode()
    {
        return $this->sMolliePaymentCode;
    }

    /**
     * Returns array of billing country restrictions
     *
     * @return bool
     */
    public function getBillingCountryRestrictedCountries()
    {
        return $this->aBillingCountryRestrictedTo;
    }

    /**
     * Returns if the payment methods supports the order expiry mechanism
     *
     * @return bool
     */
    public function isOrderExpirySupported()
    {
        return $this->blIsOrderExpirySupported;
    }

    /**
     * Returns if the payment method only supports B2B orders
     *
     * @return bool
     */
    public function isOnlyB2BSupported()
    {
        return $this->blIsOnlyB2BSupported;
    }

    /**
     * Returns if the payment methods needs to add the redirect url
     *
     * @param  Order $oOrder
     * @return bool
     */
    public function isRedirectUrlNeeded(Order $oOrder)
    {
        return $this->blIsRedirectUrlNeeded;
    }

    /**
     * Returns custom config template or false if not existing
     *
     * @return bool|string
     */
    public function getCustomConfigTemplate()
    {
        return $this->sCustomConfigTemplate;
    }

    /**
     * Returns custom frontend template or false if not existing
     *
     * @return bool|string
     */
    public function getCustomFrontendTemplate()
    {
        return $this->sCustomFrontendTemplate;
    }

    /**
     * Returns if the payment methods has to be hidden initially
     *
     * @return bool
     */
    public function isMollieMethodHiddenInitially()
    {
        return $this->blIsMethodHiddenInitially;
    }

    /**
     * Returns if order email has to be sent on webhook and not direclty in finalizeOrder
     * Some payment methods might have unusual behaviour and require this
     *
     * @return bool
     */
    public function isOrderEmailOnWebhookNeeded()
    {
        return $this->blIsOrderEmailOnWebhookNeeded;
    }

    /**
     * Returns if the order can be finished while the payment still has the status "open"
     * Only payment methods which are completed later (i.e. bank transfer) allow this
     *
     * @return bool
     */
    public function isOpenStatusOnReturnAllowed()
    {
        return $this->blIsOpenStatusOnReturnAllowed;
    }

    /**
     * Returns if an unfinished status (open, pending) has to be requested again when the customer returns to the shop
     *
     * @return bool
     */
    public function isStatusRecheckOnReturnNeeded()
    {
        return $this->blIsStatusRecheckOnReturnNeeded;
    }

    /**
     * Loads payment config if not loaded, otherwise returns preloaded config
     *
     * @return array
     */
    public function getPaymentConfig()
    {
        if ($this->aPaymentConfig === null) {
            $oPaymentConfig = oxNew(PaymentConfig::class);
            $this->aPaymentConfig = $oPaymentConfig->getPaymentConfig($this->getOxidPaymentId());
        }
        return $this->aPaymentConfig;
    }

    /**
     * Returns order API endpoint
     * Mode and API method can be given as parameter for working with orders already created, since config could be changed
     *
     * @param  string|bool $sMode
     * @param  string|bool $sApiMethod
     * @return \Mollie\Api\Endpoints\EndpointAbstract
     */
    public function getApiEndpoint($sMode = false, $sApiMethod = false)
    {
        if ($sApiMethod === false) {
            $sApiMethod = $this->getApiMethod();
        }
        if ($sApiMethod == 'order') { // FCRM_REMOVE_ORDERS_API
            return Payment::getInstance()->loadMollieApi($sMode)->orders;
        }
        return Payment::getInstance()->loadMollieApi($sMode)->payments;
    }

    /**
     * Returns matching api endpoint the given order was created in
     *
     * @param  Order $oOrder
     * @return \Mollie\Api\Endpoints\EndpointAbstract
     */
    public function getApiEndpointByOrder($oOrder)
    {
        $sMode = $oOrder->oxorder__molliemode->value;
        if (empty($sMode)) {
            $sMode = false;
        }
        $sApi = $oOrder->oxorder__mollieapi->value;
        if (empty($sApi)) {
            $sApi = false;
        }
        return $this->getApiEndpoint($sMode, $sApi);
    }

    /**
     * Return request model based in the configured api method
     *
     * @param  Order $oOrder
     * @return \Mollie\Payment\Application\Model\Request\Base
     */
    public function getApiRequestModel($oOrder = false)
    {
        // FCRM_REMOVE_ORDERS_API
        if ($this->getApiMethod($oOrder) == 'order') {
            return oxNew(\Mollie\Payment\Application\Model\Request\Order::class);
        }
        return oxNew(\Mollie\Payment\Application\Model\Request\Payment::class);
    }

    /**
     * Return request model based in the configured api method
     *
     * @param  Order $oOrder
     * @return \Mollie\Payment\Application\Model\TransactionHandler\Base
     */
    public function getTransactionHandler($oOrder = false)
    {
        // FCRM_REMOVE_ORDERS_API
        if ($this->getApiMethod($oOrder) == 'order') {
            return oxNew(\Mollie\Payment\Application\Model\TransactionHandler\Order::class);
        }
        return oxNew(\Mollie\Payment\Application\Model\TransactionHandler\Payment::class);
    }

    /**
     * Return configured api method or default value if not yet configured
     *
     * @param  Order $oOrder
     * @return string
     */
    public function getApiMethod($oOrder = false)
    {
        if ($oOrder !== false && !empty($oOrder->oxorder__mollieapi->value)) {
            return $oOrder->oxorder__mollieapi->value;
        }

        return 'payment'; // order API was removed in 2025-12
    }

    /**
     * Returns configured expiryDay count or default value if not saved yet
     *
     * @return int
     */
    public function getExpiryDays()
    {
        $iExpiryDays = $this->getConfigParam('expiryDays');
        if (!empty($iExpiryDays)) {
            return $iExpiryDays;
        }
        return 30; // default value
    }

    /**
     * Returns configured expiryDay count or default value if not saved yet
     *
     * @return int
     */
    public function getCaptureDays()
    {
        $iExpiryDays = $this->getConfigParam('captureDays');
        if (!empty($iExpiryDays)) {
            return $iExpiryDays;
        }
        return 7; // default value
    }

    /**
     * Gather issuer info from Mollie API
     *
     * @param array $aDynValue
     * @param string $sInputName
     * @return array
     */
    public function getIssuers($aDynValue, $sInputName)
    {
        $aReturn = [];

        if (!isset($aDynValue[$sInputName]) && $this->getConfigParam('issuer_list_type') == 'dropdown') {
            $aReturn[''] = ['title' => Registry::getLang()->translateString('MOLLIE_PLEASE_SELECT'), 'pic' => ''];
        }

        try {
            $aIssuersList = Payment::getInstance()->loadMollieApi()->methods->get($this->sMolliePaymentCode, ["include" => "issuers"])->issuers;
        } catch (\Exception $exc) { // Mollie API returned an exception like "The payment method is not active in your website profile."
            return [];
        }

        foreach ($aIssuersList as $oIssuer) {
            $aReturn[$oIssuer->id] = ['title' => $oIssuer->name, 'pic' => $oIssuer->image->size2x];
        }
        return $aReturn;
    }

    /**
     * Get dynvalue parameters from session or request
     *
     * @return mixed|null
     */
    protected function getDynValueParameters()
    {
        $aDynvalue = Registry::getSession()->getVariable('dynvalue');
        if (empty($aDynvalue)) {
            $aDynvalue = Registry::getRequest()->getRequestParameter('dynvalue');
        }
        return $aDynvalue;
    }

    /**
     * Return dynvalue parameter
     *
     * @param string $sParam
     * @return string|false
     */
    protected function getDynValueParameter($sParam)
    {
        $aDynValue = $this->getDynValueParameters();
        if (isset($aDynValue[$sParam])) {
            return $aDynValue[$sParam];
        }
        return false;
    }

    /**
     * Determines if payment method is activated for this Mollie account
     *
     * @param string|false $sBillingCountryCode
     * @param double|false $dAmount
     * @param string|false $sCurrency
     * @return bool
     */
    public function isMolliePaymentActive($sBillingCountryCode = false, $dAmount = false, $sCurrency = false)
    {
        $aInfo = Payment::getInstance()->getMolliePaymentInfo($dAmount, $sCurrency, $sBillingCountryCode);
        if (isset($aInfo[$this->sMolliePaymentCode])) {
            return true;
        }
        return false;
    }

    /**
     * Is used to show in backend if payment method can be used in general
     * This method has the purpose to be overloaded by child-classes with specific parameters
     *
     * @return bool
     */
    public function isMolliePaymentActiveInGeneral()
    {
        return $this->isMolliePaymentActive();
    }

    /**
     * Returnes minimum order sum for Mollie payment type to be usable
     *
     * @param string|false $sBillingCountryCode
     * @param double|false $dAmount
     * @param string|false $sCurrency
     * @return object|false
     */
    public function getMollieFromAmount($sBillingCountryCode = false, $dAmount = false, $sCurrency = false)
    {
        $aInfo = Payment::getInstance()->getMolliePaymentInfo($dAmount, $sCurrency, $sBillingCountryCode);
        if (isset($aInfo[$this->sMolliePaymentCode]['minAmount'])) {
            return $aInfo[$this->sMolliePaymentCode]['minAmount'];
        }
        return false;
    }

    /**
     * Returnes maximum order sum for Mollie payment type to be usable
     *
     * @param string|false $sBillingCountryCode
     * @param double|false $dAmount
     * @param string|false $sCurrency
     * @return object|false
     */
    public function getMollieToAmount($sBillingCountryCode = false, $dAmount = false, $sCurrency = false)
    {
        $aInfo = Payment::getInstance()->getMolliePaymentInfo($dAmount, $sCurrency, $sBillingCountryCode);
        if (!empty(isset($aInfo[$this->sMolliePaymentCode]['maxAmount']))) {
            return $aInfo[$this->sMolliePaymentCode]['maxAmount'];
        }
        return false;
    }

    /**
     * Checks if given basket brutto price is withing the payment sum limitations of the current Mollie payment type
     *
     * @param double $dBasketBruttoPrice
     * @return bool
     */
    public function mollieIsBasketSumInLimits($dBasketBruttoPrice, $sBillingCountryCode = false, $sCurrency = false)
    {
        $oFrom = $this->getMollieFromAmount($sBillingCountryCode, $dBasketBruttoPrice, $sCurrency);
        if ($oFrom && $dBasketBruttoPrice < $oFrom->value) {
            return false;
        }

        $oTo = $this->getMollieToAmount($sBillingCountryCode, $dBasketBruttoPrice, $sCurrency);
        if ($oTo && $dBasketBruttoPrice > $oTo->value) {
            return false;
        }
        return true;
    }

    /**
     * Checks if the payment method is available for the current billing country
     *
     * @param  string $sBillingCountryCode
     * @return bool
     */
    public function mollieIsMethodAvailableForCountry($sBillingCountryCode)
    {
        $aCountryRestrictions = $this->getBillingCountryRestrictedCountries();
        if ($aCountryRestrictions === false || in_array($sBillingCountryCode, $aCountryRestrictions) === true) {
            return true;
        }
        return false;
    }

    /**
     * Returns alternative logo url
     *
     * @return string
     */
    public function getAlternativeLogoUrl()
    {
        $sConfVar = "sMollie".$this->getOxidPaymentId().'AltLogo';
        $sAltLogo = Registry::getConfig()->getShopConfVar($sConfVar);
        if (!empty($sAltLogo)) {
            return Registry::getConfig()->getActiveView()->getViewConfig()->getModuleUrl('molliepayment', 'out/img/'.$sAltLogo);
        }
        return false;
    }

    /**
     * Returns URL of the payment method picture
     *
     * @return string|bool
     */
    public function getMolliePaymentMethodPic()
    {
        $sAltLogoUrl = $this->getAlternativeLogoUrl();
        if ($sAltLogoUrl !== false) {
            return $sAltLogoUrl;
        }

        $aInfo = Payment::getInstance()->getMolliePaymentInfo();
        if (isset($aInfo[$this->sMolliePaymentCode])) {
            return $aInfo[$this->sMolliePaymentCode]['pic'];
        }
        return false;
    }

    /**
     * Return parameters specific to the given payment type, if existing
     *
     * @param Order $oOrder
     * @return array
     */
    public function getPaymentSpecificParameters(Order $oOrder)
    {
        $aParams = [];

        $sCaptureMethod = $this->getCaptureMethod();

        if ($sCaptureMethod !== false) {
            $oOrder->mollieSetCaptureMode($sCaptureMethod);
            if ($this->getApiMethod($oOrder) == 'payment') { // Merchant capture only available for Payment API
                $aParams['captureMode'] = $sCaptureMethod;
                if ($sCaptureMethod === 'automatic') {
                    $aParams['captureDelay'] = $this->getCaptureDays() . ' days';
                }
            }
        }

        return $aParams;
    }

    /**
     * Returns config value
     *
     * @param string $sParameterName
     * @return string
     */
    public function getConfigParam($sParameterName)
    {
        $aPaymentConfig = $this->getPaymentConfig();

        if (isset($aPaymentConfig[$sParameterName])) {
            return $aPaymentConfig[$sParameterName];
        }
        return false;
    }

    /**
     * Retrieve the list of allowed currencies.
     *
     * @return array
     */
    public function getAllowedCurrencies()
    {
        return $this->aAllowedCurrencies;
    }

    /**
     * Returns a string representation of allowed currencies, separated by commas.
     *
     * @return string
     */
    public function getCurrencyString()
    {
        return implode(', ', $this->getAllowedCurrencies());
    }


    /**
     * Returns if given currency is allowed for mollie payment method
     *
     * @param  string $sCurrency
     * @return bool
     */
    public function isCurrencySupported($sCurrency)
    {
        $aAllowedCurrencies = $this->getAllowedCurrencies();
        if (!empty($aAllowedCurrencies) && !in_array($sCurrency, $aAllowedCurrencies)) {
            return false;
        }
        return true;
    }

    /**
     * Returns if payment has to be captured manually
     *
     * @param Order $oOrder
     * @return bool
     */
    public function isManualCaptureNeeded(Order $oOrder)
    {
        return $this->blNeedsManualCapture;
    }

    /**
     * Returns if shipping address has to be sent to Mollie
     *
     * @return bool
     */
    public function isShippingAddressMandatory()
    {
        return $this->blShippingAddressIsMandatory;
    }

    /**
     * Returns the wallet code of the Mollie express component or false if the method has no express button
     *
     * @return string|false
     */
    public function getExpressWallet()
    {
        return $this->sExpressWallet;
    }

    /**
     * Returns if the express button of this method is activated in the payment configuration
     *
     * @return bool
     */
    public function isExpressButtonActive()
    {
        return $this->getExpressWallet() !== false && $this->getConfigParam('express_button') == 1;
    }

    /**
     * Returns if this method is deprecated
     *
     * @return bool
     */
    public function isMethodDeprecated()
    {
        return $this->blMethodIsDeprecated;
    }

    /**
     * Returns if payment methods needs extended address info
     *
     * @return bool
     */
    public function isExtendedAddressNeeded()
    {
        return $this->blNeedsExtendedAddress;
    }

    /**
     * Returns the capture method
     *
     * @return string|false
     */
    public function getCaptureMethod()
    {
        return $this->sCaptureMethod;
    }

    /**
     * @return string|false
     */
    public function getConfiguredCaptureMode()
    {
        return $this->getConfigParam('capture_method');
    }

    /**
     * @return array|null
     */
    public function getAvailableCaptureMethods()
    {
        return $this->aAvailableCaptureMethods;
    }

    /**
     * @return bool
     */
    public function isShippedCaptureSupported()
    {
        return $this->blIsShippedCaptureSupported;
    }

    /**
     * Returns if current order is being considered as a B2B order
     *
     * @param  Basket $oBasket
     * @return bool
     */
    protected function isB2BOrder($oBasket)
    {
        $oUser = $oBasket->getBasketUser();
        if (!empty($oUser->oxuser__oxcompany->value)) {
            return true;
        }
        return false;
    }

    /**
     * Determines whether the item should be visible when it is not available.
     *
     * @return bool
     */
    public function isVisibleWhenNotAvailable()
    {
        if ((bool)$this->getConfigParam('show_when_not_available') === true) {
            return true;
        }
        return false;
    }

    /**
     * Checks if the item is not available but still visible, based on certain conditions.
     *
     * @param object $oBasket
     * @return bool
     */
    public function isNotAvailableButVisible($oBasket = null)
    {
        if ($this->isVisibleWhenNotAvailable() === true && $this->hasSoftRestrictions($oBasket) === true) {
            return true;
        }
        return false;
    }

    /**
     * Retrieves a message indicating that a certain functionality is not available,
     * based on the first soft restriction in the defined list.
     *
     * @return string
     */
    public function getNotAvailableMessage()
    {
        $sRestriction = $this->getSoftRestriction();
        if (empty($sRestriction)) {
            return "";
        }

        $sMessage = Registry::getLang()->translateString('MOLLIE_NOT_AVAILABLE_'.strtoupper($sRestriction));

        if ($sRestriction == "currency") {
            $sMessage .= " ".Registry::getLang()->translateString('MOLLIE_SUPPORTED_CURRENCIES').": ".$this->getCurrencyString();
        }

        return $sMessage;
    }

    /**
     * Retrieve the first soft restriction if available
     *
     * @return string|false
     */
    public function getSoftRestriction()
    {
        if (!empty($this->aSoftRestrictions[0])) {
            return $this->aSoftRestrictions[0];
        }
        return false;
    }

    /**
     * Returns if payment method has soft restrictions and can not be used but shown as not available. The limiting factors are:
     *
     * 1. BasketSum is outside of the min-/max-limits of the payment method
     * 2. Payment method has a billing country restriction and customer is not from that country
     * 3. Payment method is only available for B2B orders and current order is not a B2B order
     * 4. Currently selected currency is not supported by payment method
     *
     * @param  object $oBasket
     * @return bool
     */
    protected function hasSoftRestrictions($oBasket = null)
    {
        if ($this->aSoftRestrictions === null) {
            $this->aSoftRestrictions = [];

            if ($oBasket === null) {
                $oBasket = Registry::getSession()->getBasket();
            }
            $sBillingCountryCode = User::getInstance()->getBillingCountry($oBasket);
            $sCurrency = $oBasket->getBasketCurrency()->name;

            if ($this->mollieIsBasketSumInLimits($oBasket->getPrice()->getBruttoPrice(), $sBillingCountryCode, $sCurrency) === false) {
                $this->aSoftRestrictions[] = 'basketSumLimit';
            }

            if ($this->mollieIsMethodAvailableForCountry($sBillingCountryCode) === false) {
                $this->aSoftRestrictions[] = 'country';
            }

            if ($this->isOnlyB2BSupported() === true && $this->isB2BOrder($oBasket) === false) {
                $this->aSoftRestrictions[] = 'b2b';
            }

            if ($this->isCurrencySupported($sCurrency) === false) {
                $this->aSoftRestrictions[] = 'currency';
            }
        }

        if (!empty($this->aSoftRestrictions)) {
            return true;
        }
        return false;
    }

    /**
     * Returns if payment method has hard restrictions and can not be used or shown in any way. The limiting factors are:
     *
     * 1. Payment method is not activated in the Mollie dashboard
     * 2. Payment method is deprecated
     *
     * @return bool
     */
    protected function hasHardRestrictions()
    {
        if ($this->blHasHardRestrictions === null) {
            $this->blHasHardRestrictions = false;

            if ($this->isMolliePaymentActiveInGeneral() === false ||
                $this->isMethodDeprecated() === true
            ) {
                $this->blHasHardRestrictions = true;
            }
        }
        return $this->blHasHardRestrictions;
    }

    /**
     * Returns if the method can only be used with the express buttons (not in the payment list of the checkout)
     *
     * @return bool
     */
    public function isExpressOnly()
    {
        return $this->blIsExpressOnly;
    }

    /**
     * Returns if payment method is available for the current basket situation
     *
     * @param  object $oBasket
     * @return bool
     */
    public function isMethodAvailable($oBasket = null)
    {
        if ($this->hasHardRestrictions() === true ||
            ($this->hasSoftRestrictions($oBasket) === true && $this->isVisibleWhenNotAvailable() === false)
        ) {
            return false;
        }
        return true;
    }
}
