<?php

namespace Mollie\Payment\Application\Helper;

use Mollie\Payment\Application\Model\Payment\Base;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\Module\Module;
use OxidEsales\Eshop\Core\ShopVersion;

class Payment
{
    /**
     * Wallets that Mollie only lists as activated method when they are requested explicitly (includeWallets)
     */
    const MOLLIE_WALLETS = 'applepay,googlepay';

    /**
     * @var Payment
     */
    protected static $oInstance = null;

    /**
     * Array with information about all enabled Mollie payment types
     *
     * @var array|null
     */
    protected $aPaymentInfo = null;

    /**
     * List of all available Mollie payment methods
     *
     * @var array
     */
    protected $aPaymentMethods = array(
        'molliebancontact'      => array('title' => 'Bancontact',          'model' => \Mollie\Payment\Application\Model\Payment\Bancontact::class),
        'molliebanktransfer'    => array('title' => 'Banktransfer',        'model' => \Mollie\Payment\Application\Model\Payment\Banktransfer::class),
        'molliebelfius'         => array('title' => 'Belfius',             'model' => \Mollie\Payment\Application\Model\Payment\Belfius::class),
        'molliecreditcard'      => array('title' => 'Credit Card',         'model' => \Mollie\Payment\Application\Model\Payment\Creditcard::class),
        'mollieeps'             => array('title' => 'EPS Österreich',      'model' => \Mollie\Payment\Application\Model\Payment\Eps::class),
        'molliegiftcard'        => array('title' => 'Giftcard',            'model' => \Mollie\Payment\Application\Model\Payment\Giftcard::class),
        'molliegiropay'         => array('title' => 'Giropay',             'model' => \Mollie\Payment\Application\Model\Payment\Giropay::class),
        'mollieideal'           => array('title' => 'iDEAL | Wero',        'model' => \Mollie\Payment\Application\Model\Payment\Ideal::class),
        'molliekbc'             => array('title' => 'KBC',                 'model' => \Mollie\Payment\Application\Model\Payment\Kbc::class),
        'mollieklarna'          => array('title' => 'Bezahlen mit Klarna', 'model' => \Mollie\Payment\Application\Model\Payment\Klarna::class),
        'mollieklarnapaylater'  => array('title' => 'Klarna Pay Later',    'model' => \Mollie\Payment\Application\Model\Payment\KlarnaPayLater::class),
        'mollieklarnapaynow'    => array('title' => 'Klarna Pay Now',      'model' => \Mollie\Payment\Application\Model\Payment\KlarnaPayNow::class),
        'mollieklarnasliceit'   => array('title' => 'Klarna Slice It',     'model' => \Mollie\Payment\Application\Model\Payment\KlarnaSliceIt::class),
        'molliepaypal'          => array('title' => 'PayPal',              'model' => \Mollie\Payment\Application\Model\Payment\PayPal::class),
        'molliepaysafecard'     => array('title' => 'Paysafecard',         'model' => \Mollie\Payment\Application\Model\Payment\Paysafecard::class),
        'mollieapplepay'        => array('title' => 'Apple Pay',           'model' => \Mollie\Payment\Application\Model\Payment\ApplePay::class),
        'molliegooglepay'       => array('title' => 'Google Pay',          'model' => \Mollie\Payment\Application\Model\Payment\GooglePay::class),
        'mollieprzelewy24'      => array('title' => 'Przelewy24',          'model' => \Mollie\Payment\Application\Model\Payment\Przelewy24::class),
        'molliemybank'          => array('title' => 'MyBank',              'model' => \Mollie\Payment\Application\Model\Payment\MyBank::class),
        'molliein3'             => array('title' => 'in3',                 'model' => \Mollie\Payment\Application\Model\Payment\In3::class),
        'molliebillie'          => array('title' => 'Billie',              'model' => \Mollie\Payment\Application\Model\Payment\Billie::class),
        'mollietwint'           => array('title' => 'TWINT',               'model' => \Mollie\Payment\Application\Model\Payment\Twint::class),
        'mollieblik'            => array('title' => 'BLIK',                'model' => \Mollie\Payment\Application\Model\Payment\Blik::class),
        'mollietrustly'         => array('title' => 'Trustly',             'model' => \Mollie\Payment\Application\Model\Payment\Trustly::class),
        'mollieriverty'         => array('title' => 'Riverty',             'model' => \Mollie\Payment\Application\Model\Payment\Riverty::class),
        'molliebancomatpay'     => array('title' => 'BANCOMAT PAY',        'model' => \Mollie\Payment\Application\Model\Payment\BancomatPay::class),
        'molliepaybybank'       => array('title' => 'Pay by Bank',         'model' => \Mollie\Payment\Application\Model\Payment\PayByBank::class),
        'molliesatispay'        => array('title' => 'Satispay',            'model' => \Mollie\Payment\Application\Model\Payment\Satispay::class),
        'mollieswish'           => array('title' => 'Swish',               'model' => \Mollie\Payment\Application\Model\Payment\Swish::class),
        'molliewero'            => array('title' => 'Wero',                'model' => \Mollie\Payment\Application\Model\Payment\Wero::class),
        'molliemobilepay'       => array('title' => 'MobilePay',           'model' => \Mollie\Payment\Application\Model\Payment\MobilePay::class),
        'mollievipps'           => array('title' => 'Vipps',               'model' => \Mollie\Payment\Application\Model\Payment\Vipps::class),
        // Legacy: only for existing orders of the old PayPal Express branch, see Model\Payment\PayPalExpress
        'molliepaypalexpress'   => array('title' => 'PayPal Express',      'model' => \Mollie\Payment\Application\Model\Payment\PayPalExpress::class),
    );

    /**
     * Create singleton instance of payment helper
     *
     * @return Payment
     */
    static function getInstance()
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
     * Return all available Mollie payment methods
     *
     * @return array
     */
    public function getMolliePaymentMethods()
    {
        $aPaymentMethods = array();
        foreach ($this->aPaymentMethods as $sPaymentId => $aPaymentMethodInfo) {
            $aPaymentMethods[$sPaymentId] = $aPaymentMethodInfo['title'];
        }
        return $aPaymentMethods;
    }

    /**
     * Checks if the given config var name is the alternative logo setting of a Mollie payment method
     * Format: sMollie<paymentId>AltLogo
     *
     * @param  string $sConfVar
     * @return bool
     */
    public function isAlternativeLogoConfVar($sConfVar)
    {
        if (!is_string($sConfVar) || $sConfVar === '') {
            return false;
        }
        foreach (array_keys($this->aPaymentMethods) as $sPaymentId) {
            if ($sConfVar === 'sMollie'.$sPaymentId.'AltLogo') {
                return true;
            }
        }
        return false;
    }

    /**
     * Determine if given paymentId is a Mollie payment method
     *
     * @param string $sPaymentId
     * @return bool
     */
    public function isMolliePaymentMethod($sPaymentId)
    {
        if (isset($this->aPaymentMethods[$sPaymentId])) {
            return true;
        }
        return false;
    }

    /**
     * Returns payment model for given paymentId
     *
     * @param string $sPaymentId
     * @return Base
     * @throws \Exception
     */
    public function getMolliePaymentModel($sPaymentId)
    {
        if ($this->isMolliePaymentMethod($sPaymentId) === false || !isset($this->aPaymentMethods[$sPaymentId]['model'])) {
            throw new \Exception('Mollie Payment method unknown - '.$sPaymentId);
        }

        $oPaymentModel = oxNew($this->aPaymentMethods[$sPaymentId]['model']);
        return $oPaymentModel;
    }

    /**
     * Returns configured mode of mollie
     *
     * @return string
     */
    public function getMollieMode()
    {
        return Registry::getConfig()->getShopConfVar('sMollieMode');
    }

    /**
     * Return Mollie token depending on configured mode
     *
     * @param  string|bool $sMode
     * @return string
     */
    public function getMollieToken($sMode = false)
    {
        if ($sMode === false) {
            $sMode = $this->getMollieMode();
        }
        if ($sMode == 'live') {
            return Registry::getConfig()->getShopConfVar('sMollieLiveToken');
        }
        return Registry::getConfig()->getShopConfVar('sMollieTestToken');
    }

    /**
     * Collect information about all activated Mollie payment types
     *
     * @param double|bool $dAmount
     * @param string|bool $sCurrency
     * @param string|bool $sBillingCountryCode
     * @return array
     */
    public function getMolliePaymentInfo($dAmount = false, $sCurrency = false, $sBillingCountryCode = false)
    {
        $sCacheKey = $dAmount.$sCurrency.$sBillingCountryCode;
        if (empty($sCacheKey)) {
            $sCacheKey = 'none';
        }
        if (empty($this->aPaymentInfo[$sCacheKey])) {
            $aParams = ['resource' => 'orders', 'includeWallets' => self::MOLLIE_WALLETS];
            if ($dAmount !== false && $sCurrency !== false) {
                $aParams['amount[value]'] = Api::getInstance()->formatPrice($dAmount);
                $aParams['amount[currency]'] = $sCurrency;
            }
            if ($sBillingCountryCode !== false) {
                $aParams['billingCountry'] = $sBillingCountryCode;
            }
            $aPaymentInfo = [];
            try {
                $aMollieInfo = $this->loadMollieApi()->methods->all($aParams);
                foreach ($aMollieInfo as $oItem) {
                    $aPaymentInfo[$oItem->id] = [
                        'title' => $oItem->description,
                        'pic' => $oItem->image->size2x,
                        'minAmount' => $oItem->minimumAmount,
                        'maxAmount' => $oItem->maximumAmount,
                    ];
                }
            } catch (\Exception $exc) {
                Logger::logMessage($exc->getMessage());
            }
            $this->aPaymentInfo[$sCacheKey] = $aPaymentInfo;
        }
        return $this->aPaymentInfo[$sCacheKey];
    }

    /**
     * Check if connection with token can be established
     *
     * @param  string $sTokenConfVar
     * @return bool
     */
    public function isConnectionWithTokenSuccessful($sTokenConfVar)
    {
        try {
            $sMode = stripos($sTokenConfVar, 'live') !== false ? 'live' : 'test';
            $aMollieInfo = $this->loadMollieApi($sMode)->methods->all(['resource' => 'orders', 'includeWallets' => self::MOLLIE_WALLETS]);
            if (empty($aMollieInfo)) {
                return false;
            }
        } catch (\Exception $exc) {
            return false;
        }
        return true;
    }

    /**
     * Return Mollie module version
     *
     * @return string
     */
    protected function getModuleVersion()
    {
        $module = oxNew(Module::class);
        $module->load('molliepayment');
        return $module->getInfo('version');
    }

    /**
     * Returns oxid shop version
     *
     * @return string
     */
    protected function getShopVersion()
    {
        return Registry::getConfig()->getEdition()."_".ShopVersion::getVersion();
    }

    /**
     * Instantiate MollieApiClient
     *
     * @param  string|bool $sMode
     * @return \Mollie\Api\MollieApiClient
     * @throws \Exception
     */
    public function loadMollieApi($sMode = false)
    {
        try {
            $sMollieToken = $this->getMollieToken($sMode);
            if (!$sMollieToken) {
                throw new \Exception('Mollie API token is not configured');
            }
            if (class_exists('Mollie\Api\MollieApiClient')) {
                $mollieApi = oxNew(\Mollie\Api\MollieApiClient::class);
                $mollieApi->setApiKey($sMollieToken);

                $mollieApi->addVersionString("MollieOxid/".$this->getModuleVersion());
                $mollieApi->addVersionString("Oxid/".$this->getShopVersion());
                return $mollieApi;
            } else {
                throw new \Exception('Class Mollie\Api\MollieApiClient does not exist');
            }
        } catch(\Exception $e) {
            Logger::logMessage($e->getMessage());
            throw $e;
        }
    }

    /**
     * Returns current Mollie profileId
     *
     * @return string
     * @throws \Mollie\Api\Exceptions\ApiException
     */
    public function getProfileId()
    {
        $mollieApi = $this->loadMollieApi();
        return $mollieApi->profiles->getCurrent()->id;
    }

    /**
     * Generates locale string
     * Oxid doesnt have a locale logic, so solving it with by using the language files
     *
     * @return string
     */
    public function getLocale()
    {
        $sLocale = Registry::getLang()->translateString('MOLLIE_LOCALE');
        if (Registry::getLang()->isTranslated() === false) {
            $sLocale = 'en_US'; // default
        }
        return $sLocale;
    }
}
