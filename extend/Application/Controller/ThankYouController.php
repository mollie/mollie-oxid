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
                $this->mollieRestoreSavedBasket($oBasket);
            }
        }
    }

    /**
     * The thankyou page deleted the saved basket of the user and the stock reservations of the basket as well.
     * Calculating the basket with forced update saves it again, the reservations are made again.
     *
     * @param  Basket $oBasket
     * @return void
     */
    protected function mollieRestoreSavedBasket(Basket $oBasket)
    {
        $oBasket->calculateBasket(true);
        if (Registry::getConfig()->getConfigParam('blPsBasketReservationEnabled')) {
            Registry::getSession()->getBasketReservations()->reserveBasket($oBasket);
        }
    }
}
