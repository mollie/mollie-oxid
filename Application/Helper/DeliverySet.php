<?php

namespace Mollie\Payment\Application\Helper;

use OxidEsales\Eshop\Core\Registry;

class DeliverySet
{
    /**
     * @var DeliverySet
     */
    protected static $oInstance = null;

    /**
     * Create singleton instance of order helper
     *
     * @return DeliverySet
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
     * Calculates the price for a given deliveryset
     *
     * @param  string $sDeliverySetId
     * @param  \OxidEsales\Eshop\Application\Model\User $oUser
     * @param  \OxidEsales\Eshop\Application\Model\Basket $oBasket
     * @return float
     */
    protected function calcDeliveryPrice($sDeliverySetId, $oUser, $oBasket)
    {
        $myConfig = Registry::getConfig();
        $oDeliveryPrice = oxNew(\OxidEsales\Eshop\Core\Price::class);

        if ($myConfig->getConfigParam('blDeliveryVatOnTop')) {
            $oDeliveryPrice->setNettoPriceMode();
        } else {
            $oDeliveryPrice->setBruttoPriceMode();
        }

        $fDelVATPercent = $oBasket->getAdditionalServicesVatPercent();
        $oDeliveryPrice->setVat($fDelVATPercent);

        // list of active delivery costs
        $aDeliveryList = oxNew(\OxidEsales\Eshop\Application\Model\DeliveryList::class)->getDeliveryList(
            $oBasket,
            $oUser,
            $oUser->oxuser__oxcountryid->value,
            $sDeliverySetId
        );

        if (count($aDeliveryList) > 0) {
            foreach ($aDeliveryList as $oDelivery) {
                $oDeliveryPrice->addPrice($oDelivery->getDeliveryPrice($fDelVATPercent));
            }
        }

        return $oDeliveryPrice->getBruttoPrice();
    }

    /**
     * Checks if at least one of the given payment methods is enabled for given deliveryset
     *
     * @param  string $sShipSetId
     * @param  \OxidEsales\Eshop\Application\Model\Basket $oBasket
     * @param  \OxidEsales\Eshop\Application\Model\User $oUser
     * @param  array $aPaymentIds
     * @return bool
     */
    public function isDeliverySetAvailableWithPaymentType($sShipSetId, $oBasket, $oUser, $aPaymentIds)
    {
        $aPaymentList = \OxidEsales\Eshop\Core\Registry::get(\OxidEsales\Eshop\Application\Model\PaymentList::class)->getPaymentList($sShipSetId, $oBasket->getPriceForPayment(), $oUser);
        foreach ($aPaymentIds as $sPaymentId) {
            if (array_key_exists($sPaymentId, $aPaymentList)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Sorts the array to have the current shipping id first
     *
     * @param  array $aDelMethods
     * @param  string $sShippingId
     * @return array
     */
    protected function getSortedDeliveryMethods($aDelMethods, $sShippingId)
    {
        for ($i = 0; $i < count($aDelMethods); $i++) {
            if ($aDelMethods[$i]['identifier'] == $sShippingId) {
                $aSelectedDeliveryMethod = $aDelMethods[$i];
                unset($aDelMethods[$i]);
                $aDelMethods = array_merge([$aSelectedDeliveryMethod], $aDelMethods);
                break;
            }
        }
        return $aDelMethods;
    }

    /**
     * Returns array of all applying delivery methods which can be used with at least one of the given payment methods
     *
     * @param  \OxidEsales\Eshop\Application\Model\User $oUser
     * @param  \OxidEsales\Eshop\Application\Model\Basket $oBasket
     * @param  array $aPaymentIds
     * @return array
     */
    public function getDeliveryMethods($oUser, $oBasket, $aPaymentIds)
    {
        // load sets, active set, and active set payment list
        list($aAllSets, $sActShipSet, $aPaymentList) =
            \OxidEsales\Eshop\Core\Registry::get(\OxidEsales\Eshop\Application\Model\DeliverySetList::class)->getDeliverySetData(null, $oUser, $oBasket);

        $sShippingIdPre = \OxidEsales\Eshop\Core\Registry::getSession()->getVariable('sShipSet');

        $aDelMethods = array();
        foreach ($aAllSets as $oDelSet) {
            if ($this->isDeliverySetAvailableWithPaymentType($oDelSet->oxdeliveryset__oxid->value, $oBasket, $oUser, $aPaymentIds) === true) {
                $aDelMethods[] = array(
                    'label' => $oDelSet->oxdeliveryset__oxtitle->rawValue,
                    'detail' => '',
                    'amount' => $this->calcDeliveryPrice($oDelSet->oxdeliveryset__oxid->value, $oUser, $oBasket),
                    'identifier' => $oDelSet->oxdeliveryset__oxid->value,
                );
            }
        }

        // ShipSet may be changed inside of  OxidCore function getDeliveryList used in calcDeliveryPrice
        // this would change the shipping set of the customer's basket
        \OxidEsales\Eshop\Core\Registry::getSession()->setVariable('sShipSet', $sShippingIdPre);

        if ($oBasket->getShippingId()) {
            $aDelMethods = $this->getSortedDeliveryMethods($aDelMethods, $oBasket->getShippingId());
        }

        return $aDelMethods;
    }
}
