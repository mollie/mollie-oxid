<?php

namespace Mollie\Payment\Application\Controller;

use Mollie\Payment\Application\Helper\Payment as PaymentHelper;
use Mollie\Payment\Application\Model\ExpressOrderCreator;
use Mollie\Payment\Application\Model\TransactionHandler;
use OxidEsales\Eshop\Application\Controller\FrontendController;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Registry;

class MollieWebhook extends FrontendController
{
    /**
     * @var string
     */
    protected $_sThisTemplate = 'molliewebhook.tpl';

    /**
     * The render function
     */
    public function render()
    {
        if (Registry::getRequest()->getRequestParameter('testByMollie')) {
            return $this->_sThisTemplate;
        }

        $sTransactionId = Registry::getRequest()->getRequestParameter('id');
        if (!empty($sTransactionId)) {
            $oOrder = oxNew(Order::class);
            $blOrderFound = $oOrder->mollieLoadOrderByTransactionId($sTransactionId);
            if ($blOrderFound === true && $oOrder->mollieOrderIsWebhookReady() === true) {
                $oOrder->mollieGetPaymentModel()->getTransactionHandler($oOrder)->processTransaction($oOrder, 'webhook');
            } elseif ($blOrderFound === false && $this->mollieHandleExpressPayment($sTransactionId) === true) {
                // Payment of the express component: the order was created now or there is nothing to do
            } else {
                // Throw HTTP error when order not found, this will trigger Mollie to retry sending the status
                // For some payment methods the webhook is called before the order exists
                Registry::getUtils()->setHeader("HTTP/1.1 409 Conflict");
                Registry::getUtils()->showMessageAndExit("");
            }
        }

        return $this->_sThisTemplate;
    }

    /**
     * Payments of the express component have no order until the order is created after the payment
     * Returns false if the payment is no express payment or the webhook has to be sent again by Mollie
     *
     * @param  string $sTransactionId
     * @return bool
     */
    protected function mollieHandleExpressPayment($sTransactionId)
    {
        if (strpos($sTransactionId, 'tr_') !== 0) {
            return false;
        }

        try {
            $oMolliePayment = PaymentHelper::getInstance()->loadMollieApi()->payments->get($sTransactionId);
        } catch (\Exception $oExc) {
            return false;
        }

        if (empty($oMolliePayment->metadata->express_ref)) {
            return false;
        }
        return oxNew(ExpressOrderCreator::class)->handleWebhookPayment($oMolliePayment);
    }
}
