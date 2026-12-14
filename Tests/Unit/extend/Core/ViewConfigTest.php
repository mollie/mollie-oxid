<?php


namespace Mollie\Payment\Tests\Unit\extend\Core;


use Mollie\Payment\Application\Model\Payment\Banktransfer;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\UtilsObject;
use OxidEsales\TestingLibrary\UnitTestCase;

class ViewConfigTest extends UnitTestCase
{
    public function testMollieShowIcons()
    {
        $expected = true;

        $oConfig = $this->getMockBuilder(\OxidEsales\Eshop\Core\Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn($expected);

        Registry::set(\OxidEsales\Eshop\Core\Config::class, $oConfig);

        $oViewConfig = new \Mollie\Payment\extend\Core\ViewConfig();
        $result = $oViewConfig->mollieShowIcons();

        $this->assertEquals($expected, $result);
    }

    public function testMollieGetCurrentCurrency()
    {
        $expected = "Test";

        $oCurrency = new \stdClass();
        $oCurrency->name = $expected;

        $oConfig = $this->getMockBuilder(\OxidEsales\Eshop\Core\Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getActShopCurrencyObject')->willReturn($oCurrency);

        Registry::set(\OxidEsales\Eshop\Core\Config::class, $oConfig);

        $oViewConfig = new \Mollie\Payment\extend\Core\ViewConfig();
        $result = $oViewConfig->mollieGetCurrentCurrency();

        $this->assertEquals($expected, $result);
    }

    public function testMollieGetShopUrl()
    {
        $expected = "https://www.mollie.com/";

        $oConfig = $this->getMockBuilder(\OxidEsales\Eshop\Core\Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getSslShopUrl')->willReturn("https://www.mollie.com");

        Registry::set(\OxidEsales\Eshop\Core\Config::class, $oConfig);

        $oViewConfig = new \Mollie\Payment\extend\Core\ViewConfig();
        $result = $oViewConfig->mollieGetShopUrl();

        $this->assertEquals($expected, $result);
    }

    public function testMollieGetModuleFileUrl()
    {
        $oViewConfig = $this->getMockBuilder(\Mollie\Payment\extend\Core\ViewConfig::class)->setMethods(['getModuleUrl', 'getModulePath'])->getMock();
        $oViewConfig->method('getModuleUrl')->willReturn('https://shop.test/modules/mollie/molliepayment/out/src/css/mollie.css');
        $oViewConfig->method('getModulePath')->willReturn(__FILE__);

        $this->assertEquals('https://shop.test/modules/mollie/molliepayment/out/src/css/mollie.css?'.filemtime(__FILE__), $oViewConfig->mollieGetModuleFileUrl('out/src/css/mollie.css'));
    }

    public function testMollieCanShowExpressButtonsInactive()
    {
        $oExpress = $this->getMockBuilder(\Mollie\Payment\Application\Helper\Express::class)->setMethods(['isExpressActiveForPage', 'getAvailableWallets'])->getMock();
        $oExpress->method('isExpressActiveForPage')->willReturn(false);
        $oExpress->expects($this->never())->method('getAvailableWallets');
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Helper\Express::class, $oExpress);
        \Mollie\Payment\Application\Helper\Express::destroyInstance();

        $oViewConfig = new \Mollie\Payment\extend\Core\ViewConfig();

        $this->assertFalse($oViewConfig->mollieCanShowExpressButtons('basket', 10));

        \Mollie\Payment\Application\Helper\Express::destroyInstance();
    }

    public function testMollieCanShowExpressButtons()
    {
        $oExpress = $this->getMockBuilder(\Mollie\Payment\Application\Helper\Express::class)->setMethods(['isExpressActiveForPage', 'getAvailableWallets'])->getMock();
        $oExpress->method('isExpressActiveForPage')->willReturn(true);
        $oExpress->method('getAvailableWallets')->with(10, $this->anything(), false)->willReturnOnConsecutiveCalls(['paypal' => 'molliepaypal'], []);
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Helper\Express::class, $oExpress);
        \Mollie\Payment\Application\Helper\Express::destroyInstance();

        $oViewConfig = new \Mollie\Payment\extend\Core\ViewConfig();

        $this->assertTrue($oViewConfig->mollieCanShowExpressButtons('details', 10));
        $this->assertFalse($oViewConfig->mollieCanShowExpressButtons('details', 10));

        \Mollie\Payment\Application\Helper\Express::destroyInstance();
    }

    public function testMollieCanShowExpressButtonsMiniBasket()
    {
        $oExpress = $this->getMockBuilder(\Mollie\Payment\Application\Helper\Express::class)->setMethods(['isExpressActiveForPage', 'getAvailableWallets'])->getMock();
        $oExpress->method('isExpressActiveForPage')->willReturn(true);
        $oExpress->method('getAvailableWallets')->willReturn(['paypal' => 'molliepaypal']);
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Helper\Express::class, $oExpress);
        \Mollie\Payment\Application\Helper\Express::destroyInstance();

        $oViewConfig = $this->getMockBuilder(\Mollie\Payment\extend\Core\ViewConfig::class)->setMethods(['getTopActiveClassName'])->getMock();
        $oViewConfig->method('getTopActiveClassName')->willReturnOnConsecutiveCalls('details', 'basket', 'user', 'order');

        $this->assertTrue($oViewConfig->mollieCanShowExpressButtons('minibasket', 10));
        $this->assertFalse($oViewConfig->mollieCanShowExpressButtons('minibasket', 10)); // basket page has its own buttons
        $this->assertFalse($oViewConfig->mollieCanShowExpressButtons('minibasket', 10)); // login page has its own buttons
        $this->assertFalse($oViewConfig->mollieCanShowExpressButtons('minibasket', 10)); // checkout
        $this->assertTrue($oViewConfig->mollieCanShowExpressButtons('login', 10)); // the check is only for the mini basket

        \Mollie\Payment\Application\Helper\Express::destroyInstance();
    }

    public function testMollieGetExpressTermsHintDisabled()
    {
        $oConfig = $this->getMockBuilder(\OxidEsales\Eshop\Core\Config::class)->disableOriginalConstructor()->setMethods(['getShopConfVar'])->getMock();
        $oConfig->method('getShopConfVar')->willReturn(false);
        Registry::set(\OxidEsales\Eshop\Core\Config::class, $oConfig);

        $oViewConfig = new \Mollie\Payment\extend\Core\ViewConfig();

        $this->assertEquals('', $oViewConfig->mollieGetExpressTermsHint());
    }

    public function testMollieGetExpressTermsHint()
    {
        $oOriginalConfig = Registry::getConfig();
        $oConfig = $this->getMockBuilder(\OxidEsales\Eshop\Core\Config::class)->disableOriginalConstructor()->setMethods(['getShopConfVar'])->getMock();
        $oConfig->method('getShopConfVar')->willReturn(true);
        Registry::set(\OxidEsales\Eshop\Core\Config::class, $oConfig);

        $oContent = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Content::class)->disableOriginalConstructor()->setMethods(['loadByIdent', 'getLink'])->getMock();
        $oContent->method('loadByIdent')->willReturnOnConsecutiveCalls(true, false);
        $oContent->method('getLink')->willReturn('https://shop.test/agb?a=1&b=2');
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Content::class, $oContent);

        $oViewConfig = new \Mollie\Payment\extend\Core\ViewConfig();
        $result = $oViewConfig->mollieGetExpressTermsHint();

        Registry::set(\OxidEsales\Eshop\Core\Config::class, $oOriginalConfig);

        $oLang = Registry::getLang();
        $sTerms = '<a href="https://shop.test/agb?a=1&amp;b=2" target="_blank" rel="noopener">'.htmlspecialchars($oLang->translateString('MOLLIE_EXPRESS_TERMS')).'</a>';
        $sWithdrawal = htmlspecialchars($oLang->translateString('MOLLIE_EXPRESS_WITHDRAWAL'));
        $this->assertEquals(sprintf($oLang->translateString('MOLLIE_EXPRESS_TERMS_HINT'), $sTerms, $sWithdrawal), $result);
    }
}
