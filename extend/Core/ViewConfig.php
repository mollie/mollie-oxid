<?php

namespace Mollie\Payment\extend\Core;

use OxidEsales\Eshop\Application\Model\Content;
use OxidEsales\Eshop\Core\Registry;
use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\Payment;

class ViewConfig extends ViewConfig_parent
{
    /**
     * Controllers of the checkout (basket to thank you page), the mini basket shows no express buttons there
     *
     * @var array
     */
    protected $aMollieCheckoutControllers = [
        'basket',
        'user',
        'payment',
        'order',
        'thankyou',
    ];

    /**
     * Returns if the show icons option was enabled in admin
     *
     * @return bool
     */
    public function mollieShowIcons()
    {
        return (bool)Registry::getConfig()->getShopConfVar('blMollieShowIcons');
    }

    /**
     * Returns current currency
     *
     * @return string
     */
    public function mollieGetCurrentCurrency()
    {
        return Registry::getConfig()->getActShopCurrencyObject()->name;
    }

    /**
     * Returns the url of a file of the module with the modification time as parameter, so browsers load a changed file
     * Used for the files of the express buttons: oxstyle does not work in templates included with oxid_include_dynamic
     * and oxscript adds no modification time to module urls
     *
     * @param  string $sFile path in the module, i.e. out/src/css/mollie.css
     * @return string
     */
    public function mollieGetModuleFileUrl($sFile)
    {
        $sUrl = $this->getModuleUrl('molliepayment', $sFile);

        $sPath = $this->getModulePath('molliepayment', $sFile);
        if (file_exists($sPath)) {
            $sUrl .= '?'.filemtime($sPath);
        }
        return $sUrl;
    }

    /**
     * Returns shop url
     *
     * @return string
     */
    public function mollieGetShopUrl()
    {
        return rtrim(Registry::getConfig()->getSslShopUrl(), '/').'/';
    }

    /**
     * Returns if PayPal Vault button should be active
     *
     * @return bool
     */
    public function molliePaypalVaultIsActive()
    {
        return (bool)Registry::getConfig()->getShopConfVar('blMolliePaypalVaultIsActive');
    }

    /**
     * Determines if the express buttons can be shown on the given page (basket, minibasket, login or details)
     *
     * @param  string $sPage
     * @param  double $dAmount
     * @return bool
     */
    public function mollieCanShowExpressButtons($sPage, $dAmount)
    {
        if (Express::getInstance()->isExpressActiveForPage($sPage) === false) {
            return false;
        }
        // The basket and the login page show their own buttons, in the further checkout steps the order is placed the normal way
        if ($sPage === Express::PAGE_MINIBASKET && in_array($this->getTopActiveClassName(), $this->aMollieCheckoutControllers)) {
            return false;
        }
        // Without a request to Mollie, so the page is not delayed. The buttons are hidden until the session request,
        // which checks the payment methods of Mollie as well, was successful.
        $aWallets = Express::getInstance()->getAvailableWallets($dAmount, $this->mollieGetCurrentCurrency(), false);
        return !empty($aWallets);
    }

    /**
     * Returns the amount of the session basket for the express buttons (without delivery and payment costs)
     *
     * @return double
     */
    public function mollieGetExpressBasketAmount()
    {
        return Express::getInstance()->getExpressAmount(Registry::getSession()->getBasket());
    }

    /**
     * Returns the hint text with links to terms and conditions and right of withdrawal shown below the express buttons
     * Returns an empty string if the hint is deactivated
     *
     * @return string
     */
    public function mollieGetExpressTermsHint()
    {
        if ((bool)Registry::getConfig()->getShopConfVar('blMollieExpressShowTermsHint') === false) {
            return '';
        }

        $oLang = Registry::getLang();
        return sprintf(
            $oLang->translateString('MOLLIE_EXPRESS_TERMS_HINT'),
            $this->mollieGetContentLink('oxagb', $oLang->translateString('MOLLIE_EXPRESS_TERMS')),
            $this->mollieGetContentLink('oxrightofwithdrawal', $oLang->translateString('MOLLIE_EXPRESS_WITHDRAWAL'))
        );
    }

    /**
     * Returns a link to the CMS page with the given ident or only the escaped title if the CMS page does not exist
     *
     * @param  string $sIdent
     * @param  string $sTitle
     * @return string
     */
    protected function mollieGetContentLink($sIdent, $sTitle)
    {
        $sTitle = htmlspecialchars($sTitle, ENT_QUOTES, 'UTF-8');

        $oContent = oxNew(Content::class);
        if ($oContent->loadByIdent($sIdent, true) === false) {
            return $sTitle;
        }
        return '<a href="'.htmlspecialchars($oContent->getLink(), ENT_QUOTES, 'UTF-8').'" target="_blank" rel="noopener">'.$sTitle.'</a>';
    }
}
