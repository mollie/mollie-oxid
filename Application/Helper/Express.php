<?php

namespace Mollie\Payment\Application\Helper;

use Mollie\Payment\Application\Helper\User as UserHelper;
use Mollie\Payment\Application\Model\ExpressSession;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\Country;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Exception\ArticleInputException;
use OxidEsales\Eshop\Core\Exception\NoArticleException;
use OxidEsales\Eshop\Core\Exception\OutOfStockException;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\UtilsObject;

/**
 * Helper for the Mollie express component (Apple Pay, Google Pay and PayPal buttons on basket and details page)
 */
class Express
{
    /**
     * Mollie accepts at most 10 shipping options
     */
    const MAX_SHIPPING_OPTIONS = 10;

    /**
     * The payment methods of Mollie are kept in the shop session for this time, so the buttons are not delayed by
     * requests to the Mollie API on every page
     */
    const PAYMENT_METHODS_CACHE_SECONDS = 300;

    /**
     * Session variable for the cached payment methods of Mollie
     */
    const PAYMENT_METHODS_CACHE_VARIABLE = 'aMollieExpressPaymentMethods';

    /**
     * @var Express
     */
    protected static $oInstance = null;

    /**
     * Oxid payment ids of the payment methods that can be offered as express button
     *
     * @var array
     */
    protected $aExpressPaymentIds = [
        'mollieapplepay',
        'molliegooglepay',
        'molliepaypal',
    ];

    /**
     * Create singleton instance of express helper
     *
     * @return Express
     */
    public static function getInstance()
    {
        if (self::$oInstance === null) {
            self::$oInstance = oxNew(self::class);
        }
        return self::$oInstance;
    }

    /**
     * Resets singleton class
     * Needed for unit testing
     *
     * @return void
     */
    public static function destroyInstance()
    {
        self::$oInstance = null;
    }

    /**
     * Returns if the express buttons are activated for the given page (basket or details)
     *
     * @param  string $sSource
     * @return bool
     */
    public function isExpressActiveForSource($sSource)
    {
        if ($this->isWithoutBetaFeatures() === true && !Registry::getConfig()->getUser()) {
            // Without the customer details of the wallet only logged in customers can order (address from the account)
            return false;
        }
        if ($sSource === ExpressSession::SOURCE_BASKET) {
            return (bool)Registry::getConfig()->getShopConfVar('blMollieExpressOnBasket');
        }
        if ($sSource === ExpressSession::SOURCE_DETAILS) {
            return (bool)Registry::getConfig()->getShopConfVar('blMollieExpressOnDetails');
        }
        return false;
    }

    /**
     * Returns if the session is created without the beta features requiredCustomerDetails and shipping
     * Only for development as long as these features are not activated for the Mollie account.
     * The buttons are only shown to logged in customers then, the order gets the addresses of the account and
     * the delivery costs of the default delivery set are part of the session. Set in config.inc.php:
     * $this->blMollieExpressWithoutBetaFeatures = true;
     *
     * @return bool
     */
    public function isWithoutBetaFeatures()
    {
        return (bool)Registry::getConfig()->getConfigParam('blMollieExpressWithoutBetaFeatures');
    }

    /**
     * Returns the express wallets that can be offered for the given amount
     * Format: wallet code => Oxid payment id, i.e. ['applepay' => 'mollieapplepay']
     *
     * @param  double $dAmount
     * @param  string $sCurrency
     * @param  bool   $blCheckMollie false: only the settings of the shop are checked, not the payment methods of Mollie
     *                               (used while the page is rendered, the session request checks them before the buttons are shown)
     * @return array
     */
    public function getAvailableWallets($dAmount, $sCurrency, $blCheckMollie = true)
    {
        $aWallets = [];
        if (Payment::getInstance()->getMollieMode() != 'live') { // The Mollie sessions API has no test mode yet
            return $aWallets;
        }
        if ($dAmount <= 0) {
            return $aWallets;
        }

        $aMolliePaymentMethods = null;
        foreach ($this->aExpressPaymentIds as $sPaymentId) {
            if (Payment::getInstance()->isMolliePaymentMethod($sPaymentId) === false) {
                continue;
            }

            $oPayment = oxNew(\OxidEsales\Eshop\Application\Model\Payment::class);
            if ($oPayment->load($sPaymentId) === false || $oPayment->oxpayments__oxactive->value != 1) {
                continue;
            }
            if ($dAmount < $oPayment->oxpayments__oxfromamount->value || $dAmount > $oPayment->oxpayments__oxtoamount->value) {
                continue;
            }
            if ($oPayment->oxpayments__oxaddsum->value != 0) {
                // Payment costs are not supported, the wallet is chosen after the session with the amount was created
                continue;
            }

            $oPaymentModel = Payment::getInstance()->getMolliePaymentModel($sPaymentId);
            if ($oPaymentModel->isExpressButtonActive() === false || $oPaymentModel->isCurrencySupported($sCurrency) === false) {
                continue;
            }
            if ($blCheckMollie === true) {
                if ($aMolliePaymentMethods === null) {
                    $aMolliePaymentMethods = $this->getMolliePaymentMethods($dAmount, $sCurrency);
                }
                if (!in_array($oPaymentModel->getMolliePaymentCode(), $aMolliePaymentMethods)) {
                    continue;
                }
            }

            $aWallets[$oPaymentModel->getExpressWallet()] = $sPaymentId;
        }
        return $aWallets;
    }

    /**
     * Returns the codes of the Mollie payment methods that are active for the given amount
     * Mollie only returns the methods that can be used for the amount, so the amount limits are checked as well.
     * The result is kept in the shop session for a few minutes.
     *
     * @param  double $dAmount
     * @param  string $sCurrency
     * @return array
     */
    protected function getMolliePaymentMethods($dAmount, $sCurrency)
    {
        $oSession = Registry::getSession();
        $sCacheKey = Payment::getInstance()->getMollieMode().'_'.$dAmount.'_'.$sCurrency;

        $aCache = $oSession->getVariable(self::PAYMENT_METHODS_CACHE_VARIABLE);
        if (!is_array($aCache)) {
            $aCache = [];
        }
        if (isset($aCache[$sCacheKey]) && time() - $aCache[$sCacheKey]['time'] <= self::PAYMENT_METHODS_CACHE_SECONDS) {
            return $aCache[$sCacheKey]['methods'];
        }

        $aPaymentInfo = Payment::getInstance()->getMolliePaymentInfo($dAmount, $sCurrency);
        $aMethods = array_keys($aPaymentInfo);
        if (empty($aMethods)) { // request failed, it is tried again on the next page
            return $aMethods;
        }

        foreach ($aCache as $sKey => $aEntry) {
            if (time() - $aEntry['time'] > self::PAYMENT_METHODS_CACHE_SECONDS) {
                unset($aCache[$sKey]);
            }
        }
        $aCache[$sCacheKey] = ['time' => time(), 'methods' => $aMethods];
        $oSession->setVariable(self::PAYMENT_METHODS_CACHE_VARIABLE, $aCache);

        return $aMethods;
    }

    /**
     * Returns the Oxid payment id for a payment created by the express component
     * Apple Pay and Google Pay payments have the method "creditcard" and the wallet in details.wallet
     *
     * @param  \Mollie\Api\Resources\Payment|\stdClass $oMolliePayment
     * @return string|false
     */
    public function getPaymentIdForMolliePayment($oMolliePayment)
    {
        $sWallet = $oMolliePayment->method;
        if (!empty($oMolliePayment->details->wallet)) {
            $sWallet = $oMolliePayment->details->wallet;
        }

        foreach ($this->aExpressPaymentIds as $sPaymentId) {
            if (Payment::getInstance()->isMolliePaymentMethod($sPaymentId) === false) {
                continue;
            }
            if (Payment::getInstance()->getMolliePaymentModel($sPaymentId)->getExpressWallet() === $sWallet) {
                return $sPaymentId;
            }
        }
        return false;
    }

    /**
     * Returns the amount of the basket without delivery and payment costs
     * Delivery costs are added by Mollie through the shipping options, payment costs are not supported for express payments
     * Without the beta features there are no shipping options, so the delivery costs of the basket are included then
     *
     * @param  Basket $oBasket
     * @return double
     */
    public function getExpressAmount(Basket $oBasket)
    {
        $oPrice = $oBasket->getPrice();
        if (!$oPrice) {
            return 0;
        }

        $dAmount = $oPrice->getBruttoPrice();

        $oDeliveryCost = $oBasket->getCosts('oxdelivery');
        if ($oDeliveryCost && $this->isWithoutBetaFeatures() === false) {
            $dAmount -= $oDeliveryCost->getBruttoPrice();
        }

        $oPaymentCost = $oBasket->getCosts('oxpayment');
        if ($oPaymentCost) {
            $dAmount -= $oPaymentCost->getBruttoPrice();
        }

        return round($dAmount, 2);
    }

    /**
     * Creates the snapshot of the basket from which the order is created after the payment
     *
     * @param  Basket $oBasket
     * @return array
     */
    public function createSnapshot(Basket $oBasket)
    {
        $aArticles = [];
        foreach ($oBasket->getContents() as $oBasketItem) {
            if ($oBasketItem->isBundle()) { // bundles are added by the shop automatically
                continue;
            }
            $aArticles[] = [
                'id' => $oBasketItem->getProductId(),
                'amount' => $oBasketItem->getAmount(),
                'sel' => $oBasketItem->getSelList(),
                'persparam' => $oBasketItem->getPersParams(),
                'wrapping' => $oBasketItem->getWrappingId(),
            ];
        }

        $aVouchers = [];
        foreach ($oBasket->getVouchers() as $oVoucher) {
            $aVouchers[] = $oVoucher->sVoucherId;
        }

        return [
            'articles' => $aArticles,
            'vouchers' => $aVouchers,
            'card' => [
                'id' => $oBasket->getCardId(),
                'message' => $oBasket->getCardMessage(),
            ],
        ];
    }

    /**
     * Checks if the order of the express session can still be placed, right before the wallet payment starts
     * Returns an error message for the customer or an empty string if everything is fine
     *
     * @param  ExpressSession $oExpressSession
     * @return string
     */
    public function getSnapshotErrorMessage(ExpressSession $oExpressSession)
    {
        $oLang = Registry::getLang();
        $aSnapshot = $oExpressSession->getSnapshot();

        if ($oExpressSession->mollieexpresssession__source->value === ExpressSession::SOURCE_BASKET) {
            $aCurrentSnapshot = $this->createSnapshot(Registry::getSession()->getBasket());
            if ($aCurrentSnapshot != $aSnapshot) { // basket was changed i.e. in another browser tab
                return $oLang->translateString('MOLLIE_EXPRESS_BASKET_CHANGED');
            }
        }

        $sErrorMessage = $this->getArticleErrorMessage($oExpressSession);
        if ($sErrorMessage !== '') {
            return $sErrorMessage;
        }
        return $this->getOrderErrorMessage($this->getSnapshotBasket($oExpressSession));
    }

    /**
     * Returns the basket of the snapshot for the checks before the payment, in the session of the customer
     *
     * @param  ExpressSession $oExpressSession
     * @return Basket
     */
    protected function getSnapshotBasket(ExpressSession $oExpressSession)
    {
        if ($oExpressSession->mollieexpresssession__source->value === ExpressSession::SOURCE_BASKET) {
            return Registry::getSession()->getBasket(); // same content as the snapshot, checked before
        }

        $oUser = oxNew(User::class);
        $sUserId = $oExpressSession->mollieexpresssession__oxuserid->value;
        if (empty($sUserId) || $oUser->load($sUserId) === false) {
            $oUser = $this->getTemporaryGuestUser($this->getHomeCountryId());
        }
        return $this->createBasketFromSnapshot($oExpressSession, $oUser, null, null, true);
    }

    /**
     * Runs the checks of the Oxid order that are possible before the payment: stock, minimum order value and vouchers
     * The methods of the Oxid order are used, so that modules extending them are applied to express orders as well.
     * Delivery set, payment method and delivery address are chosen in the wallet, they are not known before the payment.
     * Returns an error message for the customer or an empty string if the order can be placed
     *
     * @param  Basket $oBasket
     * @return string
     */
    public function getOrderErrorMessage(Basket $oBasket)
    {
        $oLang = Registry::getLang();
        $oOrder = oxNew(Order::class);

        try {
            $oOrder->validateStock($oBasket);
        } catch (OutOfStockException $oExc) {
            $oArticle = oxNew(Article::class);
            $oArticle->load($oExc->getProductId());
            return sprintf($oLang->translateString('MOLLIE_EXPRESS_OUT_OF_STOCK'), $oArticle->oxarticles__oxtitle->rawValue);
        } catch (NoArticleException $oExc) {
            return $oLang->translateString('ERROR_MESSAGE_ARTICLE_ARTICLE_NOT_BUYABLE');
        } catch (ArticleInputException $oExc) {
            return $oLang->translateString('ERROR_MESSAGE_ARTICLE_ARTICLE_NOT_BUYABLE');
        }

        if ($oOrder->validateBasket($oBasket)) {
            $oCurrency = $oBasket->getBasketCurrency();
            $dMinOrderPrice = Registry::getConfig()->getConfigParam('iMinOrderPrice') * $oCurrency->rate;
            return sprintf($oLang->translateString('MOLLIE_EXPRESS_MIN_ORDER_PRICE'), $oLang->formatCurrency($dMinOrderPrice, $oCurrency).' '.$oCurrency->sign);
        }

        if ($oOrder->validateVouchers($oBasket)) {
            return $oLang->translateString('MOLLIE_EXPRESS_VOUCHER_USED');
        }

        return '';
    }

    /**
     * Returns an error message if an article of the snapshot can not be bought anymore (not buyable or not in stock)
     * Returns an empty string if all articles can be bought. Does not need the session of the customer, so it is used
     * by the shipping callback as well.
     *
     * @param  ExpressSession $oExpressSession
     * @return string
     */
    public function getArticleErrorMessage(ExpressSession $oExpressSession)
    {
        $oLang = Registry::getLang();
        $aSnapshot = $oExpressSession->getSnapshot();

        if (empty($aSnapshot['articles'])) {
            return $oLang->translateString('MOLLIE_EXPRESS_BASKET_CHANGED');
        }

        foreach ($aSnapshot['articles'] as $aArticle) {
            $oArticle = oxNew(Article::class);
            if ($oArticle->load($aArticle['id']) === false || $oArticle->isBuyable() === false) {
                return $oLang->translateString('ERROR_MESSAGE_ARTICLE_ARTICLE_NOT_BUYABLE');
            }
            if ($oArticle->checkForStock($aArticle['amount']) !== true) {
                return sprintf($oLang->translateString('MOLLIE_EXPRESS_OUT_OF_STOCK'), $oArticle->oxarticles__oxtitle->rawValue);
            }
        }
        return '';
    }

    /**
     * Returns if the articles of the express session can be checked in a request without the session of the customer
     * (shipping callback). With basket reservations the articles in the basket of the customer are reserved for him,
     * they are taken from the stock while they are in the basket. Without his session the reserved articles are missing,
     * so the check would fail for the last articles in stock. The articles are checked in the session of the customer
     * before the payment starts (validateSubmit).
     *
     * @param  ExpressSession $oExpressSession
     * @return bool
     */
    public function canCheckArticlesWithoutCustomerSession(ExpressSession $oExpressSession)
    {
        if ($oExpressSession->mollieexpresssession__source->value !== ExpressSession::SOURCE_BASKET) {
            return true; // the article of the details page is not in the basket, so it is not reserved
        }
        return !Registry::getConfig()->getConfigParam('blPsBasketReservationEnabled');
    }

    /**
     * Sets language and currency of the express session
     * Needed for requests from Mollie (shipping callback, webhook) which have no customer session
     *
     * @param  ExpressSession $oExpressSession
     * @return void
     */
    public function setShopContext(ExpressSession $oExpressSession)
    {
        Registry::getLang()->setBaseLanguage((int)$oExpressSession->mollieexpresssession__oxlang->value);

        $oConfig = Registry::getConfig();
        foreach ($oConfig->getCurrencyArray() as $oCurrency) {
            if ($oCurrency->name === $oExpressSession->mollieexpresssession__oxcurrency->value) {
                $oConfig->setActShopCurrency($oCurrency->id);
                break;
            }
        }
    }

    /**
     * Returns the Oxid country id for the iso2 country code if the country is active
     *
     * @param  string $sCountryCode
     * @return string|false
     */
    protected function getActiveCountryId($sCountryCode)
    {
        if (empty($sCountryCode) || !is_string($sCountryCode)) {
            return false;
        }

        $oCountry = oxNew(Country::class);
        $sCountryId = $oCountry->getIdByCode($sCountryCode);
        if (empty($sCountryId) || $oCountry->load($sCountryId) === false || $oCountry->oxcountry__oxactive->value != 1) {
            return false;
        }
        return $sCountryId;
    }

    /**
     * Returns a user with the user groups a new guest customer of the given country gets
     * Payment methods, delivery sets, discounts and prices can depend on the user groups. The user object is never saved.
     *
     * @param  string $sCountryId
     * @return User
     */
    public function getTemporaryGuestUser($sCountryId)
    {
        $oUser = oxNew(User::class);
        $oUser->setId(UtilsObject::getInstance()->generateUId());
        $oUser->oxuser__oxcountryid = new Field($sCountryId);
        $oUser->mollieSetTemporaryGuestGroups();
        return $oUser;
    }

    /**
     * Creates the basket of a guest for the amount of the express session
     * The order of a guest is calculated with the user groups of a new guest customer (see getShippingUser), so the
     * amount has to be calculated with them as well. The country of the wallet address is not known yet, the first
     * home country of the shop is used.
     *
     * @param  array $aSnapshot
     * @return Basket
     */
    public function createGuestBasket($aSnapshot)
    {
        $oExpressSession = oxNew(ExpressSession::class); // only as container of the snapshot, it is not saved
        $oExpressSession->setSnapshot($aSnapshot);
        return $this->createBasketFromSnapshot($oExpressSession, $this->getTemporaryGuestUser($this->getHomeCountryId()));
    }

    /**
     * Returns the first home country of the shop
     *
     * @return string
     */
    protected function getHomeCountryId()
    {
        $aHomeCountries = (array)Registry::getConfig()->getConfigParam('aHomeCountry');
        if (empty($aHomeCountries)) {
            return '';
        }
        return reset($aHomeCountries);
    }

    /**
     * Returns a user with the (partial) shipping address from Mollie for determining the delivery methods
     * The user of the express session is used if there is one, so that user group dependent rules apply
     * The user object is never saved
     *
     * @param  ExpressSession $oExpressSession
     * @param  string $sCountryId
     * @param  array  $aAddress
     * @return User
     */
    public function getShippingUser(ExpressSession $oExpressSession, $sCountryId, $aAddress)
    {
        $oUser = oxNew(User::class);
        $sUserId = $oExpressSession->mollieexpresssession__oxuserid->value;
        if (empty($sUserId) || $oUser->load($sUserId) === false) {
            $oUser = $this->getTemporaryGuestUser($sCountryId);
        } else {
            $oUser->oxuser__oxcountryid = new Field($sCountryId);
        }
        $oUser->oxuser__oxzip = new Field(isset($aAddress['postalCode']) ? (string)$aAddress['postalCode'] : '');
        $oUser->oxuser__oxcity = new Field(isset($aAddress['city']) ? (string)$aAddress['city'] : '');

        $sStateId = false;
        if (!empty($aAddress['region'])) {
            $sStateId = UserHelper::getInstance()->getStateFromAdministrativeArea((string)$aAddress['region']);
        }
        $oUser->oxuser__oxstateid = new Field($sStateId ? $sStateId : '');

        return $oUser;
    }

    /**
     * Creates a basket with the articles, vouchers and gift card of the snapshot
     * The basket is not saved and does not change the basket of the shop session
     *
     * The stock is not checked for this basket by default: The articles are checked separately in the session of the
     * customer (createSession, validateSubmit). The basket is also created in requests without the session of the
     * customer (shipping callback, webhook), which do not see the articles reserved for the basket of the customer.
     * After the payment the order has to be created even if an article is not in stock anymore.
     *
     * @param  ExpressSession $oExpressSession
     * @param  User $oUser
     * @param  string|null $sPaymentId     payment for the order
     * @param  string|null $sShippingSetId delivery set for the order, null = default delivery set of the shop
     * @param  bool        $blCheckStock   true for the checks in the session of the customer before the payment
     * @return Basket
     */
    public function createBasketFromSnapshot(ExpressSession $oExpressSession, User $oUser, $sPaymentId = null, $sShippingSetId = null, $blCheckStock = false)
    {
        $aSnapshot = $oExpressSession->getSnapshot();

        $oBasket = oxNew(Basket::class);
        $oBasket->enableSaveToDataBase(false);
        $oBasket->setBasketUser($oUser);
        if ($sPaymentId !== null) {
            $oBasket->setPayment($sPaymentId);
        }
        if ($sShippingSetId !== null) {
            $oBasket->setShipping($sShippingSetId);
        }

        // Oxid checks the stock when an article is added and also hides or blocks articles without stock (stock flags
        // "offline" and "not orderable" when sold out). Both is skipped while the stock is switched off.
        $oConfig = Registry::getConfig();
        $mUseStock = $oConfig->getConfigParam('blUseStock');
        if ($blCheckStock === false) {
            $oConfig->setConfigParam('blUseStock', false);
        }
        try {
            if (!empty($aSnapshot['articles'])) {
                foreach ($aSnapshot['articles'] as $aArticle) {
                    $aSel = empty($aArticle['sel']) ? null : $aArticle['sel'];
                    $aPersParam = empty($aArticle['persparam']) ? null : $aArticle['persparam'];
                    $oBasketItem = $oBasket->addToBasket($aArticle['id'], $aArticle['amount'], $aSel, $aPersParam);
                    if ($oBasketItem && !empty($aArticle['wrapping'])) {
                        $oBasketItem->setWrapping($aArticle['wrapping']);
                    }
                }
            }
            Registry::getSession()->deleteVariable('blAddedNewItem');

            if (!empty($aSnapshot['vouchers'])) {
                // The vouchers are still reserved by the basket of the customer, so the availability check would drop them.
                // They were checked when they were added to the basket and before the payment (validateSubmit).
                // Without the check the vouchers are loaded by their id.
                $oBasket->setSkipVouchersChecking(true);
                foreach ($aSnapshot['vouchers'] as $sVoucherId) {
                    $oBasket->addVoucher($sVoucherId);
                }
            }

            if (!empty($aSnapshot['card']['id'])) {
                $oBasket->setCardId($aSnapshot['card']['id']);
                $oBasket->setCardMessage($aSnapshot['card']['message']);
            }

            $oBasket->calculateBasket(true);
        } finally {
            $oConfig->setConfigParam('blUseStock', $mUseStock);
        }

        return $oBasket;
    }

    /**
     * Returns the shipping options for the shipping callback of Mollie
     * Format: [['reference' => delivery set id, 'description' => title, 'amount' => ['currency' => .., 'value' => ..]], ...]
     * Returns an empty array if the address can not be delivered
     *
     * @param  ExpressSession $oExpressSession
     * @param  array $aAddress shipping address from Mollie with postalCode, city, region, country
     * @return array
     */
    public function getShippingOptions(ExpressSession $oExpressSession, $aAddress)
    {
        $aOptions = [];

        $sCountryId = $this->getActiveCountryId(isset($aAddress['country']) ? $aAddress['country'] : '');
        if ($sCountryId === false) {
            return $aOptions;
        }

        // The wallet chosen by the customer is not known here, so the delivery sets of all wallets offered for the
        // session are returned (same check as in createSession, without the request to Mollie)
        $aWallets = $this->getAvailableWallets($oExpressSession->mollieexpresssession__amount->value, $oExpressSession->mollieexpresssession__oxcurrency->value, false);
        if (empty($aWallets)) {
            return $aOptions;
        }

        $oUser = $this->getShippingUser($oExpressSession, $sCountryId, $aAddress);
        $oBasket = $this->createBasketFromSnapshot($oExpressSession, $oUser);
        $sCurrency = $oBasket->getBasketCurrency()->name;

        $aDeliveryMethods = DeliverySet::getInstance()->getDeliveryMethods($oUser, $oBasket, $aWallets);
        foreach ($aDeliveryMethods as $aDeliveryMethod) {
            if (count($aOptions) >= self::MAX_SHIPPING_OPTIONS) {
                break;
            }
            $aOptions[] = [
                'reference' => $aDeliveryMethod['identifier'],
                'description' => $aDeliveryMethod['label'],
                'amount' => Api::getInstance()->getAmountArray($aDeliveryMethod['amount'], $sCurrency),
            ];
        }
        return $aOptions;
    }
}
