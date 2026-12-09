<?php

namespace Mollie\Payment\Application\Model\Payment;

class GooglePay extends Base
{
    /**
     * Payment id in the oxid shop
     *
     * @var string
     */
    protected $sOxidPaymentId = 'molliegooglepay';

    /**
     * Method code used for API request
     * Mollie does not accept googlepay as method of a payment ("Use creditcard for Google Pay"), the code is only
     * used for the list of the activated methods (includeWallets) and the express component
     *
     * @var string
     */
    protected $sMolliePaymentCode = 'googlepay';

    /**
     * Wallet code of the Mollie express component
     *
     * @var string|false
     */
    protected $sExpressWallet = 'googlepay';

    /**
     * Google Pay can only be used with the express buttons, not in the payment list of the checkout
     *
     * @var bool
     */
    protected $blIsExpressOnly = true;
}
