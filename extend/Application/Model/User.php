<?php


namespace Mollie\Payment\extend\Application\Model;


class User extends User_parent
{
    /**
     * Trigger setting auto groups when user is not logged in yet
     *
     * @return void
     */
    public function mollieSetAutoGroups()
    {
        $this->_setAutoGroups($this->oxuser__oxcountryid->value);
    }

    /**
     * Sets the user groups a new guest customer would get, only in memory and without writing to the database
     * Used for a temporary user, i.e. to determine the delivery methods for the express shipping callback
     *
     * @return void
     */
    public function mollieSetTemporaryGuestGroups()
    {
        $aGroupIds = ['oxidnotyetordered'];

        $aHomeCountries = (array)$this->getConfig()->getConfigParam('aHomeCountry');
        if (in_array($this->oxuser__oxcountryid->value, $aHomeCountries)) {
            $aGroupIds[] = 'oxidnewcustomer';
        } else {
            $aGroupIds[] = 'oxidforeigncustomer';
        }

        $oGroups = oxNew(\OxidEsales\Eshop\Core\Model\ListModel::class);
        $oGroups->init(\OxidEsales\Eshop\Application\Model\Groups::class);
        foreach ($aGroupIds as $sGroupId) {
            $oGroup = oxNew(\OxidEsales\Eshop\Application\Model\Groups::class);
            if ($oGroup->load($sGroupId)) {
                $oGroups->offsetSet($sGroupId, $oGroup);
            }
        }
        $this->_oGroups = $oGroups;
    }
}