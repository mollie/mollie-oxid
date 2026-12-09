<?php

namespace Mollie\Payment\extend\Application\Controller;

use Mollie\Payment\Application\Controller\MollieExpress;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Core\Registry;

class ThankYouController extends ThankYouController_parent
{
    /**
     * Extension: The thankyou page empties the basket of the session. After an express payment on the details page
     * the session basket only contains the bought article, the basket of the customer is restored afterwards.
     *
     * @return void
     */
    public function init()
    {
        $oSession = Registry::getSession();
        $sBasketToRestore = $oSession->getVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE);
        $oSession->deleteVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE);

        parent::init();

        if (!empty($sBasketToRestore)) {
            $oBasket = unserialize($sBasketToRestore);
            if ($oBasket instanceof Basket) {
                $oSession->setBasket($oBasket);
            }
        }
    }
}
