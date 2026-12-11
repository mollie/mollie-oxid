<?php

namespace Mollie\Payment\Application\Model\Payment;

class ApplePay extends Base
{
    /**
     * Payment id in the oxid shop
     *
     * @var string
     */
    protected $sOxidPaymentId = 'mollieapplepay';

    /**
     * Method code used for API request
     *
     * @var string
     */
    protected $sMolliePaymentCode = 'applepay';

    /**
     * Wallet code of the Mollie express component
     *
     * @var string|false
     */
    protected $sExpressWallet = 'applepay';

    /**
     * Determines custom frontend template if existing, otherwise false
     *
     * @var string|bool
     */
    protected $sCustomFrontendTemplate = 'mollieapplepay.tpl';

    /**
     * Determines if the payment method is hidden at first when payment list is displayed
     *
     * @var bool
     */
    protected $blIsMethodHiddenInitially = true;
}
