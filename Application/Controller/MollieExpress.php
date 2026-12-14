<?php

namespace Mollie\Payment\Application\Controller;

use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\Logger;
use Mollie\Payment\Application\Helper\Payment;
use Mollie\Payment\Application\Model\ExpressSession;
use Mollie\Payment\Application\Model\Request\ExpressSession as ExpressSessionRequest;
use Mollie\Payment\Application\Model\RequestLog;
use OxidEsales\Eshop\Application\Controller\FrontendController;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Core\Exception\ArticleInputException;
use OxidEsales\Eshop\Core\Exception\NoArticleException;
use OxidEsales\Eshop\Core\Exception\OutOfStockException;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\UtilsObject;

/**
 * Controller for the Mollie express component (Apple Pay, Google Pay and PayPal buttons on basket and details page)
 */
class MollieExpress extends FrontendController
{
    /**
     * A created session is reused for the same basket within this time
     */
    const SESSION_REUSE_SECONDS = 600;

    /**
     * The browser creates a new session this time after the session was created at Mollie (sessions expire after 15 minutes)
     */
    const SESSION_REFRESH_SECONDS = 720;

    /**
     * Session variable for the sessions created in the current shop session
     */
    const SESSION_CACHE_VARIABLE = 'mollieExpressSessions';

    /**
     * At most this number of sessions is created at Mollie for one shop session within NEW_SESSIONS_SECONDS
     * Guards against repeated requests from the page, i.e. a loop in the browser. A general limit for requests
     * to the shop has to be set in the web server.
     */
    const MAX_NEW_SESSIONS = 30;

    /**
     * Time span for MAX_NEW_SESSIONS
     */
    const NEW_SESSIONS_SECONDS = 600;

    /**
     * Session variable for the creation times of the sessions created at Mollie in the current shop session
     */
    const NEW_SESSIONS_VARIABLE = 'mollieExpressNewSessions';

    /**
     * Session variable for the basket of the customer, which is restored after the thankyou page (purchase on the details page)
     */
    const SESSION_RESTORE_BASKET_VARIABLE = 'mollieExpressRestoreBasket';

    /**
     * Seconds the return waits for the order, which is usually created by the webhook right before the return
     */
    const RETURN_WAIT_SECONDS = 10;

    /**
     * Sends the JSON response and ends the request
     *
     * @param  array $aResponse
     * @return void
     */
    protected function sendJsonResponse($aResponse)
    {
        Registry::getUtils()->setHeader('Content-Type: application/json; charset=UTF-8');
        Registry::getUtils()->showMessageAndExit(json_encode($aResponse));
    }

    /**
     * Returns if the request is a POST request
     *
     * @return bool
     */
    protected function isPostRequest()
    {
        return isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'POST';
    }

    /**
     * Returns if the request is a POST request with a valid session token
     *
     * @return bool
     */
    protected function isValidAjaxRequest()
    {
        if ($this->isPostRequest() === false) {
            return false;
        }
        return (bool)Registry::getSession()->checkSessionChallenge();
    }

    /**
     * Returns the hash of the current shop session id
     *
     * @return string
     */
    protected function getShopSessionHash()
    {
        return hash('sha256', (string)Registry::getSession()->getId());
    }

    /**
     * Returns the basket for the express session
     * Basket source (basket, mini basket and login page): basket of the shop session
     * Details source: temporary basket with the product only, the basket of the shop session is not changed
     *
     * @param  string $sSource
     * @return Basket
     */
    protected function getExpressBasket($sSource)
    {
        if ($sSource === ExpressSession::SOURCE_BASKET) {
            $oBasket = Registry::getSession()->getBasket();
            $oBasket->calculateBasket(true);
            return $oBasket;
        }

        $oRequest = Registry::getRequest();
        $sProductId = $oRequest->getRequestEscapedParameter('aid');
        if (empty($sProductId) || !is_string($sProductId)) {
            throw new NoArticleException('ERROR_MESSAGE_ARTICLE_ARTICLE_NOT_BUYABLE');
        }

        $dAmount = $oRequest->getRequestEscapedParameter('am');
        if (empty($dAmount)) {
            $dAmount = 1;
        }
        $aSel = $oRequest->getRequestEscapedParameter('sel');
        $aPersParam = $oRequest->getRequestEscapedParameter('persparam');

        $oBasket = oxNew(Basket::class);
        $oBasket->enableSaveToDataBase(false); // must not overwrite the saved basket of a logged in user
        $oUser = $this->getUser();
        if ($oUser) {
            $oBasket->setBasketUser($oUser);
        }
        $oBasket->addToBasket($sProductId, $dAmount, is_array($aSel) ? $aSel : null, is_array($aPersParam) ? $aPersParam : null);
        Registry::getSession()->deleteVariable('blAddedNewItem');
        $oBasket->calculateBasket(true);

        return $oBasket;
    }

    /**
     * Returns the key for reusing a session: same basket, page, amount, currency and user
     *
     * @param  array  $aSnapshot
     * @param  string $sSource
     * @param  double $dAmount
     * @param  string $sCurrency
     * @return string
     */
    protected function getSessionCacheKey($aSnapshot, $sSource, $dAmount, $sCurrency)
    {
        $oUser = $this->getUser();
        return hash('sha256', json_encode([$aSnapshot, $sSource, $dAmount, $sCurrency, $oUser ? $oUser->getId() : '']));
    }

    /**
     * Returns a still usable session of the current shop session for the same basket
     * The session id changes on login, the session variables are kept. validateSubmit and handleReturn only accept
     * sessions of the current session id, so a session created with another session id is not reused.
     *
     * @param  string $sCacheKey
     * @return array|false
     */
    protected function getReusableSession($sCacheKey)
    {
        $aSessions = Registry::getSession()->getVariable(self::SESSION_CACHE_VARIABLE);
        if (!is_array($aSessions) || !isset($aSessions[$sCacheKey])) {
            return false;
        }

        $aSession = $aSessions[$sCacheKey];
        if (time() - $aSession['time'] > self::SESSION_REUSE_SECONDS) {
            return false;
        }

        $oExpressSession = oxNew(ExpressSession::class);
        if ($oExpressSession->load($aSession['id']) === false || $oExpressSession->getStatus() !== ExpressSession::STATUS_OPEN
            || hash_equals($oExpressSession->mollieexpresssession__oxsessionhash->value, $this->getShopSessionHash()) === false
        ) {
            return false;
        }
        return $aSession;
    }

    /**
     * Remembers the created session in the shop session
     * Old entries are removed
     *
     * @param  string $sCacheKey
     * @param  ExpressSession $oExpressSession
     * @param  string $sClientAccessToken
     * @return void
     */
    protected function rememberSession($sCacheKey, ExpressSession $oExpressSession, $sClientAccessToken)
    {
        $aSessions = Registry::getSession()->getVariable(self::SESSION_CACHE_VARIABLE);
        if (!is_array($aSessions)) {
            $aSessions = [];
        }

        foreach ($aSessions as $sHash => $aSession) {
            if (time() - $aSession['time'] > self::SESSION_REUSE_SECONDS) {
                unset($aSessions[$sHash]);
            }
        }

        $aSessions[$sCacheKey] = [
            'id' => $oExpressSession->getId(),
            'token' => $sClientAccessToken,
            'time' => time(),
        ];
        Registry::getSession()->setVariable(self::SESSION_CACHE_VARIABLE, $aSessions);
    }

    /**
     * Removes the session from the sessions of the current shop session, so it is not used for the buttons again
     *
     * @param  ExpressSession $oExpressSession
     * @return void
     */
    protected function forgetSession(ExpressSession $oExpressSession)
    {
        $aSessions = Registry::getSession()->getVariable(self::SESSION_CACHE_VARIABLE);
        if (!is_array($aSessions)) {
            return;
        }

        foreach ($aSessions as $sHash => $aSession) {
            if ($aSession['id'] === $oExpressSession->getId()) {
                unset($aSessions[$sHash]);
            }
        }
        Registry::getSession()->setVariable(self::SESSION_CACHE_VARIABLE, $aSessions);
    }

    /**
     * Returns if the maximum number of sessions created at Mollie for the current shop session is reached
     *
     * @return bool
     */
    protected function isNewSessionLimitReached()
    {
        return count($this->getNewSessionTimes()) >= self::MAX_NEW_SESSIONS;
    }

    /**
     * Remembers a request to create a session at Mollie in the shop session
     *
     * @return void
     */
    protected function rememberNewSession()
    {
        $aTimes = $this->getNewSessionTimes();
        $aTimes[] = time();
        Registry::getSession()->setVariable(self::NEW_SESSIONS_VARIABLE, $aTimes);
    }

    /**
     * Returns the creation times of the sessions created at Mollie within the last NEW_SESSIONS_SECONDS
     *
     * @return array
     */
    protected function getNewSessionTimes()
    {
        $aTimes = Registry::getSession()->getVariable(self::NEW_SESSIONS_VARIABLE);
        if (!is_array($aTimes)) {
            return [];
        }

        $aCurrentTimes = [];
        foreach ($aTimes as $iTime) {
            if (time() - $iTime <= self::NEW_SESSIONS_SECONDS) {
                $aCurrentTimes[] = $iTime;
            }
        }
        return $aCurrentTimes;
    }

    /**
     * Creates the express session in the database and at Mollie
     *
     * @param  Basket $oBasket
     * @param  string $sSource
     * @param  array  $aSnapshot
     * @param  double $dAmount
     * @param  string $sCacheKey
     * @return array with keys id, token and time
     */
    protected function createExpressSession(Basket $oBasket, $sSource, $aSnapshot, $dAmount, $sCacheKey)
    {
        $oUser = $this->getUser();

        $oExpressSession = oxNew(ExpressSession::class);
        $oExpressSession->setId(UtilsObject::getInstance()->generateUId());
        $oExpressSession->mollieexpresssession__oxshopid = new Field(Registry::getConfig()->getShopId());
        $oExpressSession->mollieexpresssession__reference = new Field($oExpressSession->generateReference());
        $oExpressSession->mollieexpresssession__oxsessionhash = new Field($this->getShopSessionHash());
        $oExpressSession->mollieexpresssession__oxuserid = new Field($oUser ? $oUser->getId() : '');
        $oExpressSession->mollieexpresssession__oxlang = new Field(Registry::getLang()->getBaseLanguage());
        $oExpressSession->mollieexpresssession__oxcurrency = new Field($oBasket->getBasketCurrency()->name);
        $oExpressSession->mollieexpresssession__source = new Field($sSource);
        $oExpressSession->setSnapshot($aSnapshot);
        $oExpressSession->mollieexpresssession__amount = new Field($dAmount);
        $oExpressSession->mollieexpresssession__status = new Field(ExpressSession::STATUS_NEW);
        $oExpressSession->mollieexpresssession__errormessage = new Field('');
        $oExpressSession->mollieexpresssession__createdat = new Field(date('Y-m-d H:i:s'));
        $oExpressSession->save();

        try {
            $oRequest = oxNew(ExpressSessionRequest::class);
            $oMollieSession = $oRequest->createSession($oBasket, $oExpressSession, $dAmount);
        } catch (\Exception $oExc) {
            $oExpressSession->updateStatus(ExpressSession::STATUS_FAILED, $oExc->getMessage());
            throw $oExc;
        }

        $oExpressSession->mollieexpresssession__molliesessionid = new Field($oMollieSession->id);
        $oExpressSession->mollieexpresssession__status = new Field(ExpressSession::STATUS_OPEN);
        $oExpressSession->save();

        $this->rememberSession($sCacheKey, $oExpressSession, $oMollieSession->clientAccessToken);

        return [
            'id' => $oExpressSession->getId(),
            'token' => $oMollieSession->clientAccessToken,
            'time' => time(),
        ];
    }

    /**
     * Returns the locale for mollie.js in the format "de-DE"
     *
     * @return string
     */
    protected function getJsLocale()
    {
        return str_replace('_', '-', Payment::getInstance()->getLocale());
    }

    /**
     * Returns the error message for the response
     * Article related messages of the shop are translated, all other errors are written to the log and a general message is returned
     *
     * @param  \Exception $oExc
     * @return string
     */
    protected function getErrorMessage(\Exception $oExc)
    {
        if ($oExc instanceof OutOfStockException || $oExc instanceof ArticleInputException || $oExc instanceof NoArticleException) {
            return Registry::getLang()->translateString($oExc->getMessage());
        }

        Logger::logMessage('Express: '.get_class($oExc).': '.$oExc->getMessage());
        return Registry::getLang()->translateString('MOLLIE_ERROR_SOMETHING_WENT_WRONG');
    }

    /**
     * Ajax controller function: creates a Mollie checkout session for the express component
     * Request parameters: page (basket|minibasket|login|details), for details also aid, am, sel, persparam
     * Response: success, id and stoken (for validateSubmit), clientAccessToken, refreshIn (seconds until the browser
     * creates a new session), locale, wallets (wallet codes that may be shown)
     *
     * @return void
     */
    public function createSession()
    {
        $aResponse = ['success' => false];

        try {
            $sPage = Registry::getRequest()->getRequestEscapedParameter('page');
            if ($this->isPostRequest() === false || Express::getInstance()->isExpressActiveForPage($sPage) === false) {
                $this->sendJsonResponse($aResponse);
                return;
            }

            if ($this->isValidAjaxRequest() === false) {
                // On a first visit the shop session is started with this request, so the token of the page is not valid.
                // The token is returned and the browser sends the request again with it. Without a valid token (i.e.
                // requests without session cookie) nothing is created in the database or at Mollie.
                $aResponse['retry'] = true;
                $aResponse['stoken'] = Registry::getSession()->getSessionChallengeToken();
                $this->sendJsonResponse($aResponse);
                return;
            }

            $sSource = Express::getInstance()->getSourceForPage($sPage);
            $oBasket = $this->getExpressBasket($sSource);
            if ($oBasket->getProductsCount() == 0 || Express::getInstance()->getOrderErrorMessage($oBasket) !== '') {
                // i.e. below the minimum order value: the buttons are not shown, the shop shows its own message in the basket
                $this->sendJsonResponse($aResponse);
                return;
            }

            $aSnapshot = Express::getInstance()->createSnapshot($oBasket);
            if (!$this->getUser()) { // the order of a guest is calculated with the user groups of a new guest customer
                $oBasket = Express::getInstance()->createGuestBasket($aSnapshot);
            }

            $dAmount = Express::getInstance()->getExpressAmount($oBasket);
            $sCurrency = $oBasket->getBasketCurrency()->name;
            $aWallets = Express::getInstance()->getAvailableWallets($dAmount, $sCurrency);
            if (empty($aWallets)) {
                $this->sendJsonResponse($aResponse);
                return;
            }

            $sCacheKey = $this->getSessionCacheKey($aSnapshot, $sSource, $dAmount, $sCurrency);
            $aSession = $this->getReusableSession($sCacheKey);
            if ($aSession === false) {
                if ($this->isNewSessionLimitReached() === true) {
                    $this->sendJsonResponse($aResponse);
                    return;
                }
                $this->rememberNewSession(); // before the request to Mollie, so failed requests count as well
                $aSession = $this->createExpressSession($oBasket, $sSource, $aSnapshot, $dAmount, $sCacheKey);
            }

            $aResponse = [
                'success' => true,
                'id' => $aSession['id'],
                'stoken' => Registry::getSession()->getSessionChallengeToken(),
                'clientAccessToken' => $aSession['token'],
                'refreshIn' => self::SESSION_REFRESH_SECONDS - (time() - $aSession['time']), // a reused session is older
                'locale' => $this->getJsLocale(),
                'wallets' => array_keys($aWallets),
            ];
        } catch (\Exception $oExc) {
            $aResponse['message'] = $this->getErrorMessage($oExc);
        }

        $this->sendJsonResponse($aResponse);
    }

    /**
     * Ajax controller function: called by the submit event of the express component before the wallet payment starts
     * Checks if the order can still be placed (basket unchanged, articles buyable and in stock)
     * Request parameters: id (from createSession)
     * Response: success, message
     *
     * @return void
     */
    public function validateSubmit()
    {
        $aResponse = ['success' => false];

        try {
            if ($this->isValidAjaxRequest() === false) {
                $this->sendJsonResponse($aResponse);
                return;
            }

            $sId = Registry::getRequest()->getRequestEscapedParameter('id');
            $oExpressSession = oxNew(ExpressSession::class);
            if (empty($sId) || !is_string($sId) || $oExpressSession->load($sId) === false
                || hash_equals($oExpressSession->mollieexpresssession__oxsessionhash->value, $this->getShopSessionHash()) === false
                || $oExpressSession->getStatus() !== ExpressSession::STATUS_OPEN
            ) {
                $aResponse['message'] = Registry::getLang()->translateString('MOLLIE_EXPRESS_SESSION_EXPIRED');
                $this->sendJsonResponse($aResponse);
                return;
            }

            $sErrorMessage = Express::getInstance()->getSnapshotErrorMessage($oExpressSession);
            if ($sErrorMessage !== '') {
                $aResponse['message'] = $sErrorMessage;
                $this->sendJsonResponse($aResponse);
                return;
            }

            $aResponse['success'] = true;
        } catch (\Exception $oExc) {
            $aResponse['message'] = $this->getErrorMessage($oExc);
        }

        $this->sendJsonResponse($aResponse);
    }

    /**
     * Returns the raw body of the request
     *
     * @return string
     */
    protected function getRequestBody()
    {
        return (string)file_get_contents('php://input');
    }

    /**
     * Sets the HTTP status code of the response
     *
     * @param  int $iStatusCode
     * @return void
     */
    protected function setResponseCode($iStatusCode)
    {
        http_response_code($iStatusCode);
    }

    /**
     * Returns an error response in the problem format Mollie expects from the shipping callback
     *
     * @param  int    $iStatusCode
     * @param  string $sType
     * @param  string $sDetail
     * @return array
     */
    protected function getProblemResponse($iStatusCode, $sType, $sDetail)
    {
        return [
            'type' => 'https://docs.mollie.com/reference/errors/'.$sType,
            'status' => $iStatusCode,
            'detail' => $sDetail,
        ];
    }

    /**
     * Writes the callback to the API log of the module
     *
     * @param  array  $aRequest
     * @param  array  $aResponse
     * @param  int    $iStatusCode
     * @param  string $sShopId
     * @return void
     */
    protected function logShippingCallback($aRequest, $aResponse, $iStatusCode, $sShopId)
    {
        $oResponse = (object)$aResponse;
        $oResponse->resource = 'shipping-callback';
        $oResponse->status = (string)$iStatusCode;

        $oRequestLog = oxNew(RequestLog::class);
        $oRequestLog->logRequest($aRequest, $oResponse, '', $sShopId);
    }

    /**
     * Shipping callback, called by Mollie whenever the customer selects or changes the shipping address in the wallet
     * Request body (JSON): event, sessionId, shippingAddress (postalCode, city, region, country)
     * Response: options with the Oxid delivery sets and their costs or HTTP 422 if the address can not be delivered
     *
     * @return void
     */
    public function shippingCallback()
    {
        $aRequest = json_decode($this->getRequestBody(), true);
        if (!is_array($aRequest)) {
            $aRequest = [];
        }

        $sReference = Registry::getRequest()->getRequestEscapedParameter('ref');
        $oExpressSession = oxNew(ExpressSession::class);
        if (empty($aRequest['sessionId']) || $oExpressSession->loadByReference($sReference) === false
            || $oExpressSession->getMollieSessionId() !== $aRequest['sessionId']
            || $oExpressSession->getStatus() !== ExpressSession::STATUS_OPEN
        ) {
            $this->setResponseCode(404);
            $this->sendJsonResponse($this->getProblemResponse(404, 'not-found', 'Unknown session'));
            return;
        }

        $aAddress = [];
        if (isset($aRequest['shippingAddress']) && is_array($aRequest['shippingAddress'])) {
            $aAddress = $aRequest['shippingAddress'];
        }

        $iStatusCode = 200;
        try {
            Express::getInstance()->setShopContext($oExpressSession);
            if (Express::getInstance()->canCheckArticlesWithoutCustomerSession($oExpressSession) === true
                && Express::getInstance()->getArticleErrorMessage($oExpressSession) !== ''
            ) {
                // Mollie calls this before the submit event, so the wallet can only show that there is no delivery.
                // The customer gets the message of the shop when the wallet is closed (see mollie-express.js).
                $iStatusCode = 422;
                $aResponse = $this->getProblemResponse($iStatusCode, 'unsupported-address', 'Articles are not available anymore');
            } else {
                $aOptions = Express::getInstance()->getShippingOptions($oExpressSession, $aAddress);
                if (empty($aOptions)) {
                    $iStatusCode = 422;
                    $aResponse = $this->getProblemResponse($iStatusCode, 'unsupported-country', 'No delivery method available for this address');
                } else {
                    $aResponse = ['options' => $aOptions];
                }
            }
        } catch (\Exception $oExc) {
            Logger::logMessage('Express shipping callback: '.get_class($oExc).': '.$oExc->getMessage());
            $iStatusCode = 500;
            $aResponse = $this->getProblemResponse($iStatusCode, 'internal-error', 'Delivery methods could not be determined');
        }

        $this->logShippingCallback($aRequest, $aResponse, $iStatusCode, $oExpressSession->mollieexpresssession__oxshopid->value);

        $this->setResponseCode($iStatusCode);
        $this->sendJsonResponse($aResponse);
    }

    /**
     * Redirects to the basket page and shows the given message there
     *
     * @param  string $sLangIdent
     * @return void
     */
    protected function redirectToBasketWithMessage($sLangIdent)
    {
        Registry::getUtilsView()->addErrorToDisplay($sLangIdent);
        Registry::getUtils()->redirect(Registry::getConfig()->getShopHomeUrl().'cl=basket', false);
    }

    /**
     * Waits a second, extracted for unit tests
     *
     * @return void
     */
    protected function waitASecond()
    {
        sleep(1);
    }

    /**
     * Waits until the order of the express session is created (or the creation failed)
     * The session has no payment id (Sessions API), so the order is created by the webhook. The webhook usually arrives
     * right before the customer returns. Returns the last status of the express session.
     *
     * @param  ExpressSession $oExpressSession
     * @return string
     */
    protected function waitForOrder(ExpressSession $oExpressSession)
    {
        for ($i = 0; $i <= self::RETURN_WAIT_SECONDS; $i++) {
            if ($i > 0) {
                $this->waitASecond();
            }
            $oExpressSession->load($oExpressSession->getId());
            $sStatus = $oExpressSession->getStatus();
            if ($sStatus === ExpressSession::STATUS_COMPLETED || $sStatus === ExpressSession::STATUS_FAILED) {
                return $sStatus;
            }
        }
        return $oExpressSession->getStatus();
    }

    /**
     * Returns if the session is completed at Mollie, which means that the customer has paid
     * If the payment was not completed (i.e. canceled or declined in the wallet), the session stays open at Mollie.
     * If Mollie can not be asked, true is returned, the return then waits for the order as usual.
     *
     * @param  ExpressSession $oExpressSession
     * @return bool
     */
    protected function isMollieSessionCompleted(ExpressSession $oExpressSession)
    {
        try {
            $oMollieSession = Payment::getInstance()->loadMollieApi()->sessions->get($oExpressSession->mollieexpresssession__molliesessionid->value);
        } catch (\Exception $oExc) {
            Logger::logMessage('Express session '.$oExpressSession->getId().' could not be loaded from Mollie: '.$oExc->getMessage());
            return true;
        }
        return $oMollieSession->status === 'completed';
    }

    /**
     * Prepares the session for the thankyou page of the Oxid core
     *
     * @param  ExpressSession $oExpressSession
     * @param  Order $oOrder
     * @return void
     */
    protected function prepareThankyouPage(ExpressSession $oExpressSession, Order $oOrder)
    {
        $oSession = Registry::getSession();
        if ($oExpressSession->mollieexpresssession__source->value === ExpressSession::SOURCE_DETAILS) {
            // The thankyou page empties the basket, but the customer only bought the article of the details page
            $oSession->setVariable(self::SESSION_RESTORE_BASKET_VARIABLE, serialize($oSession->getBasket()));
        }
        $oOrder->mollieSetOrderBasketToSession(); // sets basket, sess_challenge and paymentid for the thankyou page

        $oUser = $this->getUser();
        if (!$oUser || $oUser->getId() !== $oOrder->oxorder__oxuserid->value) {
            // The basket user is the order user, i.e. an existing customer account found by the email address of the
            // wallet. The thankyou page deletes the saved basket of the basket user, so the account must not be used.
            $oSession->getBasket()->setBasketUser($oUser ?: null);
        }
    }

    /**
     * Return URL of the express session (redirectUrl), called after the payment in the wallet
     * Shows the thankyou page when the order was created
     *
     * @return void
     */
    public function handleReturn()
    {
        $oExpressSession = oxNew(ExpressSession::class);
        $sReference = (string)Registry::getRequest()->getRequestEscapedParameter('ref');
        if ($sReference === '' || $oExpressSession->loadByReference($sReference) === false
            || hash_equals($oExpressSession->mollieexpresssession__oxsessionhash->value, $this->getShopSessionHash()) === false) {
            // Unknown session or other browser: the order is created anyway by the webhook, the details are only shown in the same shop session
            $this->redirectToBasketWithMessage('MOLLIE_EXPRESS_ORDER_PENDING');
            return;
        }

        // A reload of the basket page must not show the buttons of this session again: a paid session can not be paid
        // again, and the customer would pay twice if the order is not there yet
        $this->forgetSession($oExpressSession);

        if ($oExpressSession->getStatus() === ExpressSession::STATUS_OPEN && $this->isMollieSessionCompleted($oExpressSession) === false) {
            // Not paid, so there is no need to wait for the webhook
            $this->redirectToBasketWithMessage('MOLLIE_ERROR_ORDER_NOT_COMPLETED');
            return;
        }

        $sStatus = $this->waitForOrder($oExpressSession);
        if ($sStatus === ExpressSession::STATUS_COMPLETED) {
            $oOrder = oxNew(Order::class);
            if ($oOrder->load($oExpressSession->mollieexpresssession__oxorderid->value) === true) {
                $this->prepareThankyouPage($oExpressSession, $oOrder);
                Registry::getUtils()->redirect(Registry::getConfig()->getShopHomeUrl().'cl=thankyou', false);
                return;
            }
        }

        if ($sStatus === ExpressSession::STATUS_FAILED) {
            $this->redirectToBasketWithMessage('MOLLIE_EXPRESS_ORDER_FAILED');
            return;
        }
        $this->redirectToBasketWithMessage('MOLLIE_EXPRESS_ORDER_PENDING');
    }
}
