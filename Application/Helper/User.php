<?php

namespace Mollie\Payment\Application\Helper;

use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\EshopCommunity\Application\Model\Country;

class User
{
    /**
     * @var User
     */
    protected static $oInstance = null;

    /**
     * Create singleton instance of order helper
     *
     * @return User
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
     * Splits single line address given by Apple Pay into 2 fields
     *
     * @param  array $aStreet
     * @return array
     */
    public function splitStreet($aStreet)
    {
        $sStreetLine = $aStreet[0];
        preg_match('#^([\pL\pN[:punct:] ]+) ([0-9]{1,5}\s?[\pL\pN[:punct:]\-/]*)$#u', $sStreetLine, $aMatch); // u: umlauts and accents
        unset($aStreet[0]);

        return array(
            'street' => isset($aMatch[1]) ? $aMatch[1] : $sStreetLine,
            'number' => isset($aMatch[2]) ? $aMatch[2] : '',
            'addinfo' => !empty($aStreet) ? implode(' ', $aStreet) : '',
        );
    }

    /**
     * Tries to fetch the state from the database
     * Administrative area is a free text field, so we dont know what we get here
     *
     * @param  string $sAdministrativeArea
     * @return string|false
     */
    public function getStateFromAdministrativeArea($sAdministrativeArea)
    {
        if(empty($sAdministrativeArea)) {
            return false;
        }

        $sQuery = "SELECT 
                       oxid 
                   FROM 
                       oxstates 
                   WHERE 
                       oxtitle = :state OR 
                       oxtitle_1 = :state OR 
                       oxtitle_2 = :state OR 
                       oxtitle_3 = :state OR 
                       oxisoalpha2 = :state
                   LIMIT 1";
        return \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->getOne($sQuery, [
            ':state' => $sAdministrativeArea,
        ]);
    }

    /**
     * Apple Pay does not supply a salutation but the oxid shop needs it for certain tasks
     * Trying to get a salutation by the firstname
     *
     * @param  string $sFirstname
     * @return string|false
     */
    public function getSalByFirstname($sFirstname)
    {
        $sQuery = "SELECT oxsal FROM oxuser WHERE oxfname = ? LIMIT 1";
        return \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->getOne($sQuery, array($sFirstname));
    }

    /**
     * Returns billing country code of current basket
     *
     * @param  Basket $oBasket
     * @return string
     */
    public function getBillingCountry($oBasket)
    {
        $oUser = $oBasket->getBasketUser();

        $oCountry = oxNew(Country::class);
        $oCountry->load($oUser->oxuser__oxcountryid->value);

        return $oCountry->oxcountry__oxisoalpha2->value;
    }

    /**
     * Tries to find the user in the database
     *
     * @param  string $sEmail
     * @return string|false
     * @throws \OxidEsales\Eshop\Core\Exception\DatabaseConnectionException
     */
    protected function getUserIdByEmail($sEmail)
    {
        $sShopId = Registry::getConfig()->getShopId();

        $sQuery = "SELECT oxid FROM oxuser WHERE oxusername = ? AND oxshopid = ? LIMIT 1";
        return \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->getOne($sQuery, [$sEmail, $sShopId]);
    }

    /**
     * Loads the user with the given email
     *
     * @param  string $sEmail
     * @return \OxidEsales\Eshop\Application\Model\User|false
     */
    protected function loadUserByEmail($sEmail)
    {
        $sUserId = $this->getUserIdByEmail($sEmail);
        if (!empty($sUserId)) {
            $oUser = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
            if ($oUser->load($sUserId)) {
                return $oUser;
            }
        }
        return false;
    }

    /**
     * Returns the value of a Mollie address object as string
     *
     * @param  object $oMollieAddress
     * @param  string $sName
     * @return string
     */
    protected function getMollieAddressValue($oMollieAddress, $sName)
    {
        if (isset($oMollieAddress->$sName)) {
            return (string)$oMollieAddress->$sName;
        }
        return '';
    }

    /**
     * Converts an address of the Mollie API (i.e. billingAddress of a payment) to Oxid address fields
     * The keys are the field names without prefix, i.e. "fname" for oxuser__oxfname, oxorder__oxbillfname and oxorder__oxdelfname
     *
     * @param  object $oMollieAddress
     * @return array
     */
    public function getAddressFieldsFromMollieAddress($oMollieAddress)
    {
        $aStreet = $this->splitStreet([$this->getMollieAddressValue($oMollieAddress, 'streetAndNumber')]);

        $sAddInfo = $this->getMollieAddressValue($oMollieAddress, 'streetAdditional');
        if ($sAddInfo === '') {
            $sAddInfo = $aStreet['addinfo'];
        }

        $sFirstname = $this->getMollieAddressValue($oMollieAddress, 'givenName');

        $sCountryId = '';
        $sCountryCode = $this->getMollieAddressValue($oMollieAddress, 'country');
        if ($sCountryCode !== '') {
            $sCountryId = (string)oxNew(Country::class)->getIdByCode($sCountryCode);
        }

        return [
            'company' => $this->getMollieAddressValue($oMollieAddress, 'organizationName'),
            'fname' => $sFirstname,
            'lname' => $this->getMollieAddressValue($oMollieAddress, 'familyName'),
            'street' => $aStreet['street'],
            'streetnr' => $aStreet['number'],
            'addinfo' => $sAddInfo,
            'zip' => $this->getMollieAddressValue($oMollieAddress, 'postalCode'),
            'city' => $this->getMollieAddressValue($oMollieAddress, 'city'),
            'countryid' => $sCountryId,
            'stateid' => (string)$this->getStateFromAdministrativeArea($this->getMollieAddressValue($oMollieAddress, 'region')),
            'fon' => $this->getMollieAddressValue($oMollieAddress, 'phone'),
            'sal' => (string)$this->getSalByFirstname($sFirstname),
        ];
    }

    /**
     * Returns the billing address of a payment of the express component
     * PayPal only returns the email address as billing address, the shipping address is used as billing address then
     * Returns false if the payment has no billing address (without the Mollie feature for customer details)
     *
     * @param  object $oMolliePayment
     * @return object|false
     */
    public function getBillingAddressFromMolliePayment($oMolliePayment)
    {
        if (empty($oMolliePayment->billingAddress)) {
            return false;
        }

        $oBillingAddress = $oMolliePayment->billingAddress;
        if (empty($oBillingAddress->streetAndNumber) && !empty($oMolliePayment->shippingAddress)) {
            $oAddress = clone $oMolliePayment->shippingAddress;
            $oAddress->email = $this->getMollieAddressValue($oBillingAddress, 'email');
            return $oAddress;
        }
        return $oBillingAddress;
    }

    /**
     * Returns the user for the order of an express payment when the customer was not logged in
     * An existing user with the email address from the wallet is used without changing it. The email address comes
     * from the payment at Mollie (not from the browser) and the order confirmation is sent to this address.
     * Otherwise a new guest account is created with the billing address from the wallet.
     *
     * @param  object $oBillingAddress billing address of the Mollie payment, contains the email address
     * @return \OxidEsales\Eshop\Application\Model\User
     */
    public function getExpressOrderUser($oBillingAddress)
    {
        $oUser = $this->loadUserByEmail($oBillingAddress->email);
        if ($oUser !== false) {
            return $oUser;
        }

        $oUser = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
        $oUser->setId(\OxidEsales\Eshop\Core\UtilsObject::getInstance()->generateUID());
        $oUser->oxuser__oxusername = new Field($oBillingAddress->email);
        $oUser->oxuser__oxshopid = new Field(Registry::getConfig()->getShopId());
        foreach ($this->getAddressFieldsFromMollieAddress($oBillingAddress) as $sField => $sValue) {
            $oUser->{'oxuser__ox'.$sField} = new Field($sValue);
        }
        $oUser->save();
        $oUser->mollieSetAutoGroups();

        return $oUser;
    }

    /**
     * Creates Mollie API user and adds customerId to user model
     *
     * @param  object $oUser
     * @return void
     */
    public function createMollieUser(&$oUser)
    {
        $oResponse = Payment::getInstance()->loadMollieApi()->customers->create([
            'name' => $oUser->oxuser__oxfname->value.' '.$oUser->oxuser__oxlname->value,
            'email' => $oUser->oxuser__oxusername->value,
        ]);

        if ($oResponse && !empty($oResponse->id)) {
            $oUser->oxuser__molliecustomerid = new Field($oResponse->id);
            $oUser->save();
        }
    }
}
