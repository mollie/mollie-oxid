<?php

namespace Mollie\Payment\Application\Model;

use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\Logger;
use Mollie\Payment\Application\Helper\User as UserHelper;
use OxidEsales\Eshop\Application\Model\Country;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\PaymentList;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\UtilsObject;

/**
 * Creates the Oxid order for a payment of the express component (Apple Pay, Google Pay or PayPal button)
 * The order is created after the payment from the basket snapshot of the express session,
 * either when the customer returns to the shop or when the webhook arrives - whichever comes first
 */
class ExpressOrderCreator
{
    /**
     * Creates the order for the paid express payment
     * Returns false when no order was created: the order is being created by another request (status processing)
     * or the creation failed (status failed, error is logged in MollieErrors.log and in the express session)
     *
     * @param  ExpressSession $oExpressSession
     * @param  \Mollie\Api\Resources\Payment $oMolliePayment
     * @return Order|false
     */
    public function createOrder(ExpressSession $oExpressSession, $oMolliePayment)
    {
        if ($oExpressSession->getStatus() === ExpressSession::STATUS_COMPLETED) {
            return $this->loadOrder($oExpressSession);
        }

        if ($oExpressSession->claimForProcessing($oMolliePayment->id) === false) {
            return false;
        }

        try {
            $oOrder = $this->finalizeOrder($oExpressSession, $oMolliePayment);
        } catch (\Throwable $oExc) {
            // The customer has paid but there is no order, the payment has to be handled manually
            $sMessage = 'Express order for payment '.$oMolliePayment->id.' could not be created: '.$oExc->getMessage();
            $oExpressSession->updateStatus(ExpressSession::STATUS_FAILED, $sMessage);
            Logger::logMessage($sMessage);
            return false;
        }

        $oExpressSession->setCompleted($oMolliePayment->id, $oOrder->getId());
        return $oOrder;
    }

    /**
     * Handles the webhook of an express payment for which no order exists yet
     * Returns false if Mollie has to send the webhook again, because the order is being created by the return of the customer
     *
     * @param  \Mollie\Api\Resources\Payment $oMolliePayment
     * @return bool
     */
    public function handleWebhookPayment($oMolliePayment)
    {
        $oExpressSession = oxNew(ExpressSession::class);
        if ($oExpressSession->loadByReference($oMolliePayment->metadata->express_ref) === false) {
            Logger::logMessage('Express session for payment '.$oMolliePayment->id.' not found');
            return true;
        }

        if ($oMolliePayment->isPaid() === false && $oMolliePayment->isAuthorized() === false) {
            return true; // failed, canceled or expired payment: there is no order to create, the customer can pay again
        }

        if ($this->createOrder($oExpressSession, $oMolliePayment) !== false) {
            return true;
        }

        $oExpressSession->load($oExpressSession->getId());
        return $oExpressSession->getStatus() !== ExpressSession::STATUS_PROCESSING;
    }

    /**
     * Loads the order of a completed express session
     *
     * @param  ExpressSession $oExpressSession
     * @return Order|false
     */
    protected function loadOrder(ExpressSession $oExpressSession)
    {
        $oOrder = oxNew(Order::class);
        if ($oOrder->load($oExpressSession->mollieexpresssession__oxorderid->value) === true) {
            return $oOrder;
        }
        return false;
    }

    /**
     * Creates the order with the default Oxid process finalizeOrder
     *
     * @param  ExpressSession $oExpressSession
     * @param  \Mollie\Api\Resources\Payment $oMolliePayment
     * @return Order
     * @throws \Exception
     */
    protected function finalizeOrder(ExpressSession $oExpressSession, $oMolliePayment)
    {
        $oExpress = Express::getInstance();
        $oExpress->setShopContext($oExpressSession);

        $sPaymentId = $oExpress->getPaymentIdForMolliePayment($oMolliePayment);
        if ($sPaymentId === false) {
            throw new \Exception('No active express payment method for Mollie method '.$oMolliePayment->method);
        }

        $oBasketUser = $this->getBasketUser($oExpressSession, $oMolliePayment);
        $sShippingSetId = $this->getShippingSetId($oMolliePayment);
        $oBasket = $oExpress->createBasketFromSnapshot($oExpressSession, $oBasketUser, $sPaymentId, $sShippingSetId);
        $oOrderUser = $this->getOrderUser($oExpressSession, $oMolliePayment);

        // finalizeOrder takes the order id and the payment from the session, like in the regular checkout
        $oSession = Registry::getSession();
        $oSession->setVariable('sess_challenge', UtilsObject::getInstance()->generateUId());
        $oSession->setVariable('paymentid', $sPaymentId);

        $oOrder = oxNew(Order::class);
        $oOrder->mollieSetExpressPayment($oMolliePayment);
        $iResult = $oOrder->finalizeOrder($oBasket, $oOrderUser);
        if ($iResult !== Order::ORDER_STATE_OK && $iResult !== Order::ORDER_STATE_MAILINGERROR) {
            throw new \Exception('finalizeOrder returned state '.$iResult);
        }
        if ($this->isAccountOfOtherCustomer($oExpressSession, $oOrderUser) === true) {
            // The email address of the wallet belongs to a customer account, but the customer was not logged in. The
            // email address can be entered freely in the wallet, so the user groups of the account are not changed.
            Logger::logMessage('Express order '.$oOrder->oxorder__oxordernr->value.' was assigned to the existing customer account '.$oOrderUser->oxuser__oxusername->value.' without login');
        } else {
            $oOrderUser->onOrderExecute($oBasket, $iResult); // user groups, same as in the regular checkout
        }

        $oOrder->mollieGetPaymentModel()->getTransactionHandler($oOrder)->processTransaction($oOrder, 'webhook');

        // The order is already paid and can not be rejected anymore, so problems are logged and the order is moved
        // to the problems folder for a manual check
        $blProblem = false;
        if (abs($oMolliePayment->amount->value - $oOrder->oxorder__oxtotalordersum->value) >= 0.01) {
            // The transaction handler does not mark the order as paid then. The customer paid the amount shown in the
            // wallet (i.e. other user group prices of an existing customer account), so the order is marked as paid.
            Logger::logMessage('Express order '.$oOrder->oxorder__oxordernr->value.': paid amount '.$oMolliePayment->amount->value.' differs from order total '.$oOrder->oxorder__oxtotalordersum->value);
            if ($oMolliePayment->isPaid() === true && $oOrder->mollieIsPaid() === false) {
                $oOrder->mollieMarkAsPaid();
            }
            $blProblem = true;
        }
        if ($this->isPaymentAllowed($sPaymentId, $sShippingSetId, $oBasket, $oBasketUser) === false) {
            // The wallet offers the delivery sets of all express payment methods, the payment method chosen in the
            // wallet may not be assigned to the chosen delivery set, the user groups or the country
            Logger::logMessage('Express order '.$oOrder->oxorder__oxordernr->value.': payment method '.$sPaymentId.' is not allowed for delivery set '.$sShippingSetId.' and this customer');
            $blProblem = true;
        }
        if ($blProblem === true) {
            $oOrder->mollieSetFolder('ORDERFOLDER_PROBLEMS');
        }

        return $oOrder;
    }

    /**
     * Returns if the order user is a customer account with password the customer was not logged in with
     * (the account was found by the email address from the wallet)
     *
     * @param  ExpressSession $oExpressSession
     * @param  User $oOrderUser
     * @return bool
     */
    protected function isAccountOfOtherCustomer(ExpressSession $oExpressSession, User $oOrderUser)
    {
        if ($oExpressSession->mollieexpresssession__oxuserid->value === $oOrderUser->getId()) {
            return false;
        }
        return !empty($oOrderUser->oxuser__oxpassword->value);
    }

    /**
     * Returns if the payment method is allowed for the delivery set, the user groups and the country of the user,
     * like in the payment list of the regular checkout
     *
     * @param  string      $sPaymentId
     * @param  string|null $sShippingSetId
     * @param  \OxidEsales\Eshop\Application\Model\Basket $oBasket
     * @param  User        $oUser
     * @return bool
     */
    protected function isPaymentAllowed($sPaymentId, $sShippingSetId, $oBasket, User $oUser)
    {
        if ($sShippingSetId === null) { // no delivery set chosen in the wallet (without the Mollie beta features)
            return true;
        }

        $oPaymentList = oxNew(PaymentList::class);
        $aPayments = $oPaymentList->getPaymentList($sShippingSetId, $oBasket->getPrice()->getBruttoPrice(), $oUser);
        return isset($aPayments[$sPaymentId]);
    }

    /**
     * Returns the shipping address of the payment, the billing address if there is no separate shipping address
     * Returns false if the payment has no address, which is the case without the Mollie beta feature for customer details
     *
     * @param  \Mollie\Api\Resources\Payment $oMolliePayment
     * @return object|false
     */
    protected function getShippingAddress($oMolliePayment)
    {
        if (!empty($oMolliePayment->shippingAddress)) {
            return $oMolliePayment->shippingAddress;
        }
        if (!empty($oMolliePayment->billingAddress)) {
            return $oMolliePayment->billingAddress;
        }
        return false;
    }

    /**
     * Returns the user the basket is calculated with
     * This is the user who was logged in when the session was created, or a temporary guest - same as for the
     * session amount and the shipping options - with the shipping address from the wallet (for VAT and delivery costs)
     *
     * @param  ExpressSession $oExpressSession
     * @param  \Mollie\Api\Resources\Payment $oMolliePayment
     * @return User
     * @throws \Exception
     */
    protected function getBasketUser(ExpressSession $oExpressSession, $oMolliePayment)
    {
        $oAddress = $this->getShippingAddress($oMolliePayment);
        if ($oAddress === false) {
            $oUser = oxNew(User::class);
            if ($oUser->load($oExpressSession->mollieexpresssession__oxuserid->value) === false) {
                throw new \Exception('Payment has no address');
            }
            return $oUser;
        }

        $sCountryId = oxNew(Country::class)->getIdByCode(isset($oAddress->country) ? $oAddress->country : '');
        return Express::getInstance()->getShippingUser($oExpressSession, $sCountryId, (array)$oAddress);
    }

    /**
     * Returns the user the order is assigned to
     * The user who was logged in when the session was created, otherwise a user with the email address from the wallet
     *
     * @param  ExpressSession $oExpressSession
     * @param  \Mollie\Api\Resources\Payment $oMolliePayment
     * @return User
     * @throws \Exception
     */
    protected function getOrderUser(ExpressSession $oExpressSession, $oMolliePayment)
    {
        $sUserId = $oExpressSession->mollieexpresssession__oxuserid->value;
        if (!empty($sUserId)) {
            $oUser = oxNew(User::class);
            if ($oUser->load($sUserId) === true) {
                return $oUser;
            }
        }

        $oBillingAddress = UserHelper::getInstance()->getBillingAddressFromMolliePayment($oMolliePayment);
        if ($oBillingAddress === false || empty($oBillingAddress->email)) {
            throw new \Exception('Payment has no billing address with email address');
        }
        return UserHelper::getInstance()->getExpressOrderUser($oBillingAddress);
    }

    /**
     * Returns the delivery set id of the shipping line of the payment or null if there is no shipping line
     * With the Mollie beta feature for shipping options it is the reference of the option chosen in the wallet,
     * without it is the sku of the shipping line added by the shop (only when there are delivery costs)
     *
     * @param  \Mollie\Api\Resources\Payment $oMolliePayment
     * @return string|null
     */
    protected function getShippingSetId($oMolliePayment)
    {
        if (empty($oMolliePayment->lines)) {
            return null;
        }

        foreach ($oMolliePayment->lines as $oLine) {
            if (!isset($oLine->type) || $oLine->type !== 'shipping_fee') {
                continue;
            }
            if (!empty($oLine->reference)) {
                return $oLine->reference;
            }
            if (!empty($oLine->sku)) {
                return $oLine->sku;
            }
        }
        return null;
    }
}
