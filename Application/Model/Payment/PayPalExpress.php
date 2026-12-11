<?php

namespace Mollie\Payment\Application\Model\Payment;

/**
 * LEGACY - ONLY FOR EXISTING ORDERS OF THE OLD PAYPAL EXPRESS BRANCH (PIOXD-175_PayPalExpress)
 *
 * In the branch PIOXD-175_PayPalExpress, PayPal Express was an own payment method "molliepaypalexpress".
 * It has been replaced by the express components, where PayPal Express orders use the normal payment method "molliepaypal".
 * This model only exists so that existing orders with "molliepaypalexpress" can still be handled (webhook, refund,
 * capture, finish payment). The payment method is deactivated on module activation (Events::$aDeactivatedPaymentMethods),
 * is not created in shops that never had it and can not be activated again in the admin (deprecated).
 * Do not use it for new functionality.
 */
class PayPalExpress extends Base
{
    /**
     * Payment id in the oxid shop
     *
     * @var string
     */
    protected $sOxidPaymentId = 'molliepaypalexpress';

    /**
     * Method code used for API request
     *
     * @var string
     */
    protected $sMolliePaymentCode = 'paypal';

    /**
     * Determines if payment method is deprecated.
     * Deprecated methods are disabled, can't be used anymore and will be removed in a future release.
     * They stay in the module to allow finishing old orders where these methods have been used
     *
     * @var bool
     */
    protected $blMethodIsDeprecated = true;
}
