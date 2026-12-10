<?php

namespace Mollie\Payment\Tests\Unit\Application\Helper;

use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\Payment;
use Mollie\Payment\Application\Model\ExpressSession;
use Mollie\Payment\Application\Model\Payment\ApplePay;
use Mollie\Payment\Application\Model\Payment\GooglePay;
use Mollie\Payment\Application\Model\Payment\PayPal;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\BasketItem;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Core\Config;
use OxidEsales\Eshop\Core\Exception\NoArticleException;
use OxidEsales\Eshop\Core\Exception\OutOfStockException;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Price;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\UtilsObject;
use OxidEsales\TestingLibrary\UnitTestCase;

class ExpressTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        Payment::destroyInstance();
        $this->setConfigParam('blMollieExpressWithoutBetaFeatures', false); // may be set in config.inc.php of the dev shop
        Registry::getSession()->deleteVariable(Express::PAYMENT_METHODS_CACHE_VARIABLE);
    }

    protected function tearDown(): void
    {
        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        Payment::destroyInstance();

        parent::tearDown();
    }

    /**
     * @param  double $dPrice
     * @return Price
     */
    protected function getPrice($dPrice)
    {
        $oPrice = new Price();
        $oPrice->setBruttoPriceMode();
        $oPrice->setPrice($dPrice, 19);
        return $oPrice;
    }

    public function testIsExpressActiveForSource()
    {
        $oOriginalConfig = Registry::getConfig();

        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->setMethods(['getShopConfVar'])->getMock();
        $oConfig->method('getShopConfVar')->willReturnCallback(function ($sVarName) {
            return $sVarName === 'blMollieExpressOnBasket';
        });
        Registry::set(Config::class, $oConfig);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['isWithoutBetaFeatures'])->getMock();
        $oExpress->method('isWithoutBetaFeatures')->willReturn(false);

        $this->assertTrue($oExpress->isExpressActiveForSource(ExpressSession::SOURCE_BASKET));
        $this->assertFalse($oExpress->isExpressActiveForSource(ExpressSession::SOURCE_DETAILS));
        $this->assertFalse($oExpress->isExpressActiveForSource('unknown'));
        $this->assertFalse($oExpress->isExpressActiveForSource(null));

        Registry::set(Config::class, $oOriginalConfig);
    }

    public function testGetAvailableWalletsTestMode()
    {
        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('test');
        $oPaymentHelper->expects($this->never())->method('getMolliePaymentModel');
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oExpress = new Express();

        $this->assertEquals([], $oExpress->getAvailableWallets(10, 'EUR'));
    }

    public function testGetAvailableWalletsZeroAmount()
    {
        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('live');
        $oPaymentHelper->expects($this->never())->method('getMolliePaymentModel');
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oExpress = new Express();

        $this->assertEquals([], $oExpress->getAvailableWallets(0, 'EUR'));
    }

    public function testGetAvailableWallets()
    {
        $oApplePay = $this->getMockBuilder(ApplePay::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oApplePay->method('isExpressButtonActive')->willReturn(true);

        $oGooglePay = $this->getMockBuilder(GooglePay::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oGooglePay->method('isExpressButtonActive')->willReturn(true);

        $oPayPal = $this->getMockBuilder(PayPal::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oPayPal->method('isExpressButtonActive')->willReturn(false);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->setMethods(['getMollieMode', 'getMolliePaymentModel', 'getMolliePaymentInfo'])->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('live');
        $oPaymentHelper->expects($this->once())->method('getMolliePaymentInfo')->with(10, 'EUR')->willReturn(['applepay' => [], 'googlepay' => [], 'paypal' => []]);
        $oPaymentHelper->method('getMolliePaymentModel')->willReturnMap([
            ['mollieapplepay', $oApplePay],
            ['molliegooglepay', $oGooglePay],
            ['molliepaypal', $oPayPal],
        ]);
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oPayment = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Payment::class)->disableOriginalConstructor()->setMethods(['load'])->getMock();
        $oPayment->method('load')->willReturn(true);
        $oPayment->oxpayments__oxactive = new \OxidEsales\Eshop\Core\Field(1);
        $oPayment->oxpayments__oxfromamount = new \OxidEsales\Eshop\Core\Field(0);
        $oPayment->oxpayments__oxtoamount = new \OxidEsales\Eshop\Core\Field(1000);
        $oPayment->oxpayments__oxaddsum = new \OxidEsales\Eshop\Core\Field(0);
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Payment::class, $oPayment);

        $oExpress = new Express();

        $this->assertEquals(['applepay' => 'mollieapplepay', 'googlepay' => 'molliegooglepay'], $oExpress->getAvailableWallets(10, 'EUR'));
    }

    public function testGetAvailableWalletsWithPaymentCosts()
    {
        $oApplePay = $this->getMockBuilder(ApplePay::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oApplePay->method('isExpressButtonActive')->willReturn(true);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->setMethods(['getMollieMode', 'getMolliePaymentModel', 'getMolliePaymentInfo'])->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('live');
        $oPaymentHelper->expects($this->never())->method('getMolliePaymentInfo');
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oApplePay);
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oPayment = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Payment::class)->disableOriginalConstructor()->setMethods(['load'])->getMock();
        $oPayment->method('load')->willReturn(true);
        $oPayment->oxpayments__oxactive = new \OxidEsales\Eshop\Core\Field(1);
        $oPayment->oxpayments__oxfromamount = new \OxidEsales\Eshop\Core\Field(0);
        $oPayment->oxpayments__oxtoamount = new \OxidEsales\Eshop\Core\Field(1000);
        $oPayment->oxpayments__oxaddsum = new \OxidEsales\Eshop\Core\Field(1.5);
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Payment::class, $oPayment);

        $oExpress = new Express();

        $this->assertEquals([], $oExpress->getAvailableWallets(10, 'EUR'));
    }

    /**
     * @return \OxidEsales\Eshop\Application\Model\Payment
     */
    protected function getActivePaymentMock()
    {
        $oPayment = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Payment::class)->disableOriginalConstructor()->setMethods(['load'])->getMock();
        $oPayment->method('load')->willReturn(true);
        $oPayment->oxpayments__oxactive = new \OxidEsales\Eshop\Core\Field(1);
        $oPayment->oxpayments__oxfromamount = new \OxidEsales\Eshop\Core\Field(0);
        $oPayment->oxpayments__oxtoamount = new \OxidEsales\Eshop\Core\Field(1000);
        $oPayment->oxpayments__oxaddsum = new \OxidEsales\Eshop\Core\Field(0);
        return $oPayment;
    }

    public function testGetAvailableWalletsNotActiveAtMollie()
    {
        $oApplePay = $this->getMockBuilder(ApplePay::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oApplePay->method('isExpressButtonActive')->willReturn(true);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->setMethods(['getMollieMode', 'getMolliePaymentModel', 'getMolliePaymentInfo'])->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('live');
        $oPaymentHelper->method('getMolliePaymentInfo')->willReturn(['paypal' => []]); // i.e. amount not in the limits of Apple Pay
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oApplePay);
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Payment::class, $this->getActivePaymentMock());

        $oExpress = new Express();

        $this->assertEquals([], $oExpress->getAvailableWallets(10, 'EUR'));
    }

    public function testGetAvailableWalletsPaymentMethodsAreCached()
    {
        $oApplePay = $this->getMockBuilder(ApplePay::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oApplePay->method('isExpressButtonActive')->willReturn(true);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->setMethods(['getMollieMode', 'getMolliePaymentModel', 'getMolliePaymentInfo'])->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('live');
        $oPaymentHelper->expects($this->exactly(2))->method('getMolliePaymentInfo')->willReturn(['applepay' => []]);
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oApplePay);
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        foreach ([10, 10, 20] as $dAmount) { // the second request uses the cache, another amount needs a new request
            UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Payment::class, $this->getActivePaymentMock());
            $oExpress = new Express();
            $this->assertNotEmpty($oExpress->getAvailableWallets($dAmount, 'EUR'));
        }
    }

    public function testGetAvailableWalletsWithoutMollieCheck()
    {
        $oApplePay = $this->getMockBuilder(ApplePay::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oApplePay->method('isExpressButtonActive')->willReturn(true);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->setMethods(['getMollieMode', 'getMolliePaymentModel', 'getMolliePaymentInfo'])->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('live');
        $oPaymentHelper->expects($this->never())->method('getMolliePaymentInfo');
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oApplePay);
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Payment::class, $this->getActivePaymentMock());

        $oExpress = new Express();

        $this->assertNotEmpty($oExpress->getAvailableWallets(10, 'EUR', false));
    }

    public function testGetAvailableWalletsFailedRequestIsNotCached()
    {
        $oApplePay = $this->getMockBuilder(ApplePay::class)->setMethods(['isExpressButtonActive'])->getMock();
        $oApplePay->method('isExpressButtonActive')->willReturn(true);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->setMethods(['getMollieMode', 'getMolliePaymentModel', 'getMolliePaymentInfo'])->getMock();
        $oPaymentHelper->method('getMollieMode')->willReturn('live');
        $oPaymentHelper->expects($this->exactly(2))->method('getMolliePaymentInfo')->willReturn([]);
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oApplePay);
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        for ($i = 0; $i < 2; $i++) {
            UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Payment::class, $this->getActivePaymentMock());
            $oExpress = new Express();
            $this->assertEquals([], $oExpress->getAvailableWallets(10, 'EUR'));
        }
    }

    public function testGetPaymentIdForMolliePayment()
    {
        $oExpress = new Express();

        $oApplePayPayment = new \stdClass();
        $oApplePayPayment->method = 'creditcard';
        $oApplePayPayment->details = new \stdClass();
        $oApplePayPayment->details->wallet = 'applepay';
        $this->assertEquals('mollieapplepay', $oExpress->getPaymentIdForMolliePayment($oApplePayPayment));

        $oGooglePayPayment = new \stdClass();
        $oGooglePayPayment->method = 'creditcard';
        $oGooglePayPayment->details = new \stdClass();
        $oGooglePayPayment->details->wallet = 'googlepay';
        $this->assertEquals('molliegooglepay', $oExpress->getPaymentIdForMolliePayment($oGooglePayPayment));

        $oPayPalPayment = new \stdClass();
        $oPayPalPayment->method = 'paypal';
        $oPayPalPayment->details = new \stdClass();
        $oPayPalPayment->details->paypalReference = 'ABC';
        $this->assertEquals('molliepaypal', $oExpress->getPaymentIdForMolliePayment($oPayPalPayment));

        $oCreditcardPayment = new \stdClass();
        $oCreditcardPayment->method = 'creditcard';
        $this->assertFalse($oExpress->getPaymentIdForMolliePayment($oCreditcardPayment));
    }

    public function testGetExpressAmount()
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->setMethods(['getPrice', 'getCosts'])->getMock();
        $oBasket->method('getPrice')->willReturn($this->getPrice(15.89));
        $oBasket->method('getCosts')->willReturnMap([
            ['oxdelivery', $this->getPrice(4.90)],
            ['oxpayment', $this->getPrice(0.99)],
        ]);

        $oExpress = new Express();

        $this->assertEquals(10.00, $oExpress->getExpressAmount($oBasket));
    }

    public function testGetExpressAmountWithoutBetaFeaturesContainsDeliveryCosts()
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->setMethods(['getPrice', 'getCosts'])->getMock();
        $oBasket->method('getPrice')->willReturn($this->getPrice(15.89));
        $oBasket->method('getCosts')->willReturnMap([
            ['oxdelivery', $this->getPrice(4.90)],
            ['oxpayment', $this->getPrice(0.99)],
        ]);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['isWithoutBetaFeatures'])->getMock();
        $oExpress->method('isWithoutBetaFeatures')->willReturn(true);

        $this->assertEquals(14.90, $oExpress->getExpressAmount($oBasket));
    }

    public function testIsExpressActiveForSourceWithoutBetaFeatures()
    {
        $oOriginalConfig = Registry::getConfig();

        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->setMethods(['getShopConfVar', 'getUser'])->getMock();
        $oConfig->method('getShopConfVar')->willReturn(true);
        $oConfig->method('getUser')->willReturnOnConsecutiveCalls(false, oxNew(\OxidEsales\Eshop\Application\Model\User::class));
        Registry::set(Config::class, $oConfig);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['isWithoutBetaFeatures'])->getMock();
        $oExpress->method('isWithoutBetaFeatures')->willReturn(true);

        $this->assertFalse($oExpress->isExpressActiveForSource(ExpressSession::SOURCE_BASKET)); // guest
        $this->assertTrue($oExpress->isExpressActiveForSource(ExpressSession::SOURCE_BASKET)); // logged in

        Registry::set(Config::class, $oOriginalConfig);
    }

    public function testGetExpressAmountWithoutCosts()
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->setMethods(['getPrice', 'getCosts'])->getMock();
        $oBasket->method('getPrice')->willReturn($this->getPrice(12.34));
        $oBasket->method('getCosts')->willReturn(null);

        $oExpress = new Express();

        $this->assertEquals(12.34, $oExpress->getExpressAmount($oBasket));
    }

    public function testCreateSnapshot()
    {
        $oItem = $this->getMockBuilder(BasketItem::class)->disableOriginalConstructor()->getMock();
        $oItem->method('isBundle')->willReturn(false);
        $oItem->method('getProductId')->willReturn('art1');
        $oItem->method('getAmount')->willReturn(2);
        $oItem->method('getSelList')->willReturn([0 => '1']);
        $oItem->method('getPersParams')->willReturn(['details' => 'Text']);
        $oItem->method('getWrappingId')->willReturn('wrap1');

        $oBundle = $this->getMockBuilder(BasketItem::class)->disableOriginalConstructor()->getMock();
        $oBundle->method('isBundle')->willReturn(true);

        $oVoucher = new \stdClass();
        $oVoucher->sVoucherId = 'voucherid';
        $oVoucher->sVoucherNr = 'SAVE10';

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->setMethods(['getContents', 'getVouchers', 'getCardId', 'getCardMessage'])->getMock();
        $oBasket->method('getContents')->willReturn(['key1' => $oItem, 'key2' => $oBundle]);
        $oBasket->method('getVouchers')->willReturn(['voucherid' => $oVoucher]);
        $oBasket->method('getCardId')->willReturn('card1');
        $oBasket->method('getCardMessage')->willReturn('Happy birthday');

        $oExpress = new Express();

        $aExpected = [
            'articles' => [
                ['id' => 'art1', 'amount' => 2, 'sel' => [0 => '1'], 'persparam' => ['details' => 'Text'], 'wrapping' => 'wrap1'],
            ],
            'vouchers' => ['voucherid'],
            'card' => ['id' => 'card1', 'message' => 'Happy birthday'],
        ];
        $this->assertEquals($aExpected, $oExpress->createSnapshot($oBasket));
    }

    /**
     * @param  string $sSource
     * @return ExpressSession
     */
    protected function getExpressSession($sSource)
    {
        $oExpressSession = new ExpressSession();
        $oExpressSession->mollieexpresssession__source = new Field($sSource);
        $oExpressSession->setSnapshot(['articles' => [['id' => 'art1', 'amount' => 2, 'sel' => null, 'persparam' => null, 'wrapping' => null]], 'vouchers' => [], 'card' => ['id' => null, 'message' => null]]);
        return $oExpressSession;
    }

    /**
     * @param  bool $blLoaded
     * @param  bool $blBuyable
     * @param  mixed $mStock
     * @return void
     */
    protected function mockArticle($blLoaded, $blBuyable, $mStock)
    {
        $oArticle = $this->getMockBuilder(Article::class)->disableOriginalConstructor()->setMethods(['load', 'isBuyable', 'checkForStock'])->getMock();
        $oArticle->method('load')->willReturn($blLoaded);
        $oArticle->method('isBuyable')->willReturn($blBuyable);
        $oArticle->method('checkForStock')->willReturn($mStock);
        $oArticle->oxarticles__oxtitle = new Field('Shirt');
        UtilsObject::setClassInstance(Article::class, $oArticle);
    }

    /**
     * @param  string $sOrderErrorMessage
     * @return Express
     */
    protected function getExpressWithOrderCheck($sOrderErrorMessage)
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['getSnapshotBasket', 'getOrderErrorMessage'])->getMock();
        $oExpress->method('getSnapshotBasket')->willReturn($oBasket);
        $oExpress->method('getOrderErrorMessage')->with($oBasket)->willReturn($sOrderErrorMessage);
        return $oExpress;
    }

    public function testGetSnapshotErrorMessage()
    {
        $this->mockArticle(true, true, true);

        $oExpress = $this->getExpressWithOrderCheck('');

        $this->assertEquals('', $oExpress->getSnapshotErrorMessage($this->getExpressSession(ExpressSession::SOURCE_DETAILS)));
    }

    public function testGetSnapshotErrorMessageOrderCanNotBePlaced()
    {
        $this->mockArticle(true, true, true);

        $oExpress = $this->getExpressWithOrderCheck('The minimum order value has not been reached');

        $this->assertEquals('The minimum order value has not been reached', $oExpress->getSnapshotErrorMessage($this->getExpressSession(ExpressSession::SOURCE_DETAILS)));
    }

    /**
     * @param  mixed $mStockResult exception thrown by validateStock or null
     * @param  mixed $mBasketResult
     * @param  mixed $mVoucherResult
     * @return void
     */
    protected function mockOrderChecks($mStockResult, $mBasketResult, $mVoucherResult)
    {
        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['validateStock', 'validateBasket', 'validateVouchers'])->getMock();
        if ($mStockResult instanceof \Exception) {
            $oOrder->method('validateStock')->willThrowException($mStockResult);
        }
        $oOrder->method('validateBasket')->willReturn($mBasketResult);
        $oOrder->method('validateVouchers')->willReturn($mVoucherResult);
        UtilsObject::setClassInstance(Order::class, $oOrder);
    }

    /**
     * @return Basket
     */
    protected function getBasketWithCurrency()
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->setMethods(['getBasketCurrency'])->getMock();
        $oBasket->method('getBasketCurrency')->willReturn(Registry::getConfig()->getActShopCurrencyObject());
        return $oBasket;
    }

    public function testGetOrderErrorMessage()
    {
        $this->mockOrderChecks(null, null, null);

        $this->assertEquals('', (new Express())->getOrderErrorMessage($this->getBasketWithCurrency()));
    }

    public function testGetOrderErrorMessageOutOfStock()
    {
        $this->mockArticle(true, true, true);
        $oException = new OutOfStockException('ERROR_MESSAGE_OUTOFSTOCK_OUTOFSTOCK');
        $oException->setProductId('art1');
        $this->mockOrderChecks($oException, null, null);

        $sExpected = sprintf(Registry::getLang()->translateString('MOLLIE_EXPRESS_OUT_OF_STOCK'), 'Shirt');
        $this->assertEquals($sExpected, (new Express())->getOrderErrorMessage($this->getBasketWithCurrency()));
    }

    public function testGetOrderErrorMessageArticleNotAvailable()
    {
        $this->mockOrderChecks(new NoArticleException('ERROR_MESSAGE_ARTICLE_ARTICLE_DOES_NOT_EXIST'), null, null);

        $sExpected = Registry::getLang()->translateString('ERROR_MESSAGE_ARTICLE_ARTICLE_NOT_BUYABLE');
        $this->assertEquals($sExpected, (new Express())->getOrderErrorMessage($this->getBasketWithCurrency()));
    }

    public function testGetOrderErrorMessageBelowMinOrderPrice()
    {
        $this->setConfigParam('iMinOrderPrice', 20);
        $this->mockOrderChecks(null, Order::ORDER_STATE_BELOWMINPRICE, null);

        $oLang = Registry::getLang();
        $oCurrency = Registry::getConfig()->getActShopCurrencyObject();
        $sExpected = sprintf($oLang->translateString('MOLLIE_EXPRESS_MIN_ORDER_PRICE'), $oLang->formatCurrency(20 * $oCurrency->rate, $oCurrency).' '.$oCurrency->sign);
        $this->assertEquals($sExpected, (new Express())->getOrderErrorMessage($this->getBasketWithCurrency()));
        $this->assertStringContainsString('20', $sExpected);
    }

    public function testGetOrderErrorMessageVoucherUsed()
    {
        $this->mockOrderChecks(null, null, Order::ORDER_STATE_VOUCHERERROR);

        $sExpected = Registry::getLang()->translateString('MOLLIE_EXPRESS_VOUCHER_USED');
        $this->assertEquals($sExpected, (new Express())->getOrderErrorMessage($this->getBasketWithCurrency()));
    }

    public function testGetSnapshotErrorMessageNotBuyable()
    {
        $this->mockArticle(true, false, true);

        $oExpress = new Express();

        $sExpected = Registry::getLang()->translateString('ERROR_MESSAGE_ARTICLE_ARTICLE_NOT_BUYABLE');
        $this->assertEquals($sExpected, $oExpress->getSnapshotErrorMessage($this->getExpressSession(ExpressSession::SOURCE_DETAILS)));
    }

    public function testGetSnapshotErrorMessageOutOfStock()
    {
        $this->mockArticle(true, true, 1);

        $oExpress = new Express();

        $sExpected = sprintf(Registry::getLang()->translateString('MOLLIE_EXPRESS_OUT_OF_STOCK'), 'Shirt');
        $this->assertEquals($sExpected, $oExpress->getSnapshotErrorMessage($this->getExpressSession(ExpressSession::SOURCE_DETAILS)));
    }

    public function testGetArticleErrorMessage()
    {
        $this->mockArticle(true, true, 1);

        $oExpress = new Express();

        $sExpected = sprintf(Registry::getLang()->translateString('MOLLIE_EXPRESS_OUT_OF_STOCK'), 'Shirt');
        $this->assertEquals($sExpected, $oExpress->getArticleErrorMessage($this->getExpressSession(ExpressSession::SOURCE_BASKET)));
    }

    public function testGetArticleErrorMessageNoArticles()
    {
        $oExpressSession = $this->getExpressSession(ExpressSession::SOURCE_DETAILS);
        $oExpressSession->setSnapshot(['articles' => [], 'vouchers' => [], 'card' => ['id' => null, 'message' => null]]);

        $oExpress = new Express();

        $sExpected = Registry::getLang()->translateString('MOLLIE_EXPRESS_BASKET_CHANGED');
        $this->assertEquals($sExpected, $oExpress->getArticleErrorMessage($oExpressSession));
    }

    public function testGetSnapshotErrorMessageBasketChanged()
    {
        $this->mockArticle(true, true, true);

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->setMethods(['getContents', 'getVouchers', 'getCardId', 'getCardMessage'])->getMock();
        $oBasket->method('getContents')->willReturn([]);
        $oBasket->method('getVouchers')->willReturn([]);
        $oSession = Registry::getSession();
        $oSession->setBasket($oBasket);

        $oExpress = new Express();

        $sExpected = Registry::getLang()->translateString('MOLLIE_EXPRESS_BASKET_CHANGED');
        $this->assertEquals($sExpected, $oExpress->getSnapshotErrorMessage($this->getExpressSession(ExpressSession::SOURCE_BASKET)));

        $oSession->setBasket(null);
    }

    public function testSetShopContext()
    {
        $oExpressSession = new ExpressSession();
        $oExpressSession->mollieexpresssession__oxlang = new Field(1);
        $oExpressSession->mollieexpresssession__oxcurrency = new Field('GBP');

        $oExpress = new Express();
        $oExpress->setShopContext($oExpressSession);

        $iLang = Registry::getLang()->getBaseLanguage();
        $sCurrency = Registry::getConfig()->getActShopCurrencyObject()->name;

        Registry::getLang()->setBaseLanguage(0);
        Registry::getConfig()->setActShopCurrency(0);

        $this->assertEquals(1, $iLang);
        $this->assertEquals('GBP', $sCurrency);
    }

    public function testCanCheckArticlesWithoutCustomerSession()
    {
        $oExpress = new Express();

        $this->setConfigParam('blPsBasketReservationEnabled', false);
        $this->assertTrue($oExpress->canCheckArticlesWithoutCustomerSession($this->getExpressSession(ExpressSession::SOURCE_BASKET)));
        $this->assertTrue($oExpress->canCheckArticlesWithoutCustomerSession($this->getExpressSession(ExpressSession::SOURCE_DETAILS)));

        $this->setConfigParam('blPsBasketReservationEnabled', true);
        $this->assertFalse($oExpress->canCheckArticlesWithoutCustomerSession($this->getExpressSession(ExpressSession::SOURCE_BASKET)));
        $this->assertTrue($oExpress->canCheckArticlesWithoutCustomerSession($this->getExpressSession(ExpressSession::SOURCE_DETAILS)));
    }

    public function testCreateBasketFromSnapshot()
    {
        $this->setConfigParam('blUseStock', true);
        $oUser = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\User::class)->disableOriginalConstructor()->getMock();

        $oBasketItem = $this->getMockBuilder(BasketItem::class)->disableOriginalConstructor()->getMock();
        $oBasketItem->expects($this->once())->method('setWrapping')->with('wrap1');

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->expects($this->once())->method('enableSaveToDataBase')->with(false);
        $oBasket->expects($this->once())->method('setBasketUser')->with($oUser);
        $oBasket->expects($this->exactly(2))->method('addToBasket')->withConsecutive(
            ['art1', 2, [0 => '1'], ['details' => 'Text']],
            ['art2', 1, null, null]
        )->willReturn($oBasketItem);
        $oBasket->expects($this->once())->method('setSkipVouchersChecking')->with(true);
        $oBasket->expects($this->once())->method('addVoucher')->with('voucherid');
        $oBasket->expects($this->once())->method('setCardId')->with('card1');
        $oBasket->expects($this->once())->method('setCardMessage')->with('Happy birthday');
        $mUseStockInCalculation = null;
        $oBasket->expects($this->once())->method('calculateBasket')->with(true)->willReturnCallback(function () use (&$mUseStockInCalculation) {
            $mUseStockInCalculation = Registry::getConfig()->getConfigParam('blUseStock');
        });
        UtilsObject::setClassInstance(Basket::class, $oBasket);

        $oExpressSession = new ExpressSession();
        $oExpressSession->setSnapshot([
            'articles' => [
                ['id' => 'art1', 'amount' => 2, 'sel' => [0 => '1'], 'persparam' => ['details' => 'Text'], 'wrapping' => 'wrap1'],
                ['id' => 'art2', 'amount' => 1, 'sel' => null, 'persparam' => null, 'wrapping' => null],
            ],
            'vouchers' => ['voucherid'],
            'card' => ['id' => 'card1', 'message' => 'Happy birthday'],
        ]);

        $oExpress = new Express();

        $this->assertSame($oBasket, $oExpress->createBasketFromSnapshot($oExpressSession, $oUser));
        $this->assertFalse($mUseStockInCalculation); // no stock check for the snapshot basket
        $this->assertTrue(Registry::getConfig()->getConfigParam('blUseStock'));
    }

    public function testCreateBasketFromSnapshotWithStockCheck()
    {
        $this->setConfigParam('blUseStock', true);
        $oUser = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\User::class)->disableOriginalConstructor()->getMock();

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $mUseStockInCalculation = null;
        $oBasket->method('calculateBasket')->willReturnCallback(function () use (&$mUseStockInCalculation) {
            $mUseStockInCalculation = Registry::getConfig()->getConfigParam('blUseStock');
        });
        UtilsObject::setClassInstance(Basket::class, $oBasket);

        (new Express())->createBasketFromSnapshot($this->getExpressSession(ExpressSession::SOURCE_DETAILS), $oUser, null, null, true);

        $this->assertTrue($mUseStockInCalculation);
    }

    public function testCreateBasketFromSnapshotExceptionRestoresStockUsage()
    {
        $this->setConfigParam('blUseStock', true);
        $oUser = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\User::class)->disableOriginalConstructor()->getMock();

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->method('addToBasket')->willThrowException(new \OxidEsales\Eshop\Core\Exception\NoArticleException('Article not found'));
        UtilsObject::setClassInstance(Basket::class, $oBasket);

        $oExpress = new Express();

        try {
            $oExpress->createBasketFromSnapshot($this->getExpressSession(ExpressSession::SOURCE_BASKET), $oUser);
            $this->fail('Exception expected');
        } catch (\OxidEsales\Eshop\Core\Exception\NoArticleException $oExc) {
            $this->assertTrue(Registry::getConfig()->getConfigParam('blUseStock'));
        }
    }

    public function testCreateBasketFromSnapshotWithPaymentAndShipping()
    {
        $oUser = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\User::class)->disableOriginalConstructor()->getMock();

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->expects($this->once())->method('setPayment')->with('mollieapplepay');
        $oBasket->expects($this->once())->method('setShipping')->with('oxidstandard');
        $oBasket->expects($this->once())->method('calculateBasket')->with(true);
        UtilsObject::setClassInstance(Basket::class, $oBasket);

        $oExpressSession = new ExpressSession();
        $oExpressSession->setSnapshot(['articles' => []]);

        $oExpress = new Express();

        $this->assertSame($oBasket, $oExpress->createBasketFromSnapshot($oExpressSession, $oUser, 'mollieapplepay', 'oxidstandard'));
    }

    public function testGetShippingOptionsUnknownCountry()
    {
        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['createBasketFromSnapshot'])->getMock();
        $oExpress->expects($this->never())->method('createBasketFromSnapshot');

        $oExpressSession = $this->getExpressSession(ExpressSession::SOURCE_BASKET);

        $this->assertEquals([], $oExpress->getShippingOptions($oExpressSession, ['country' => 'XX', 'postalCode' => '12345']));
        $this->assertEquals([], $oExpress->getShippingOptions($oExpressSession, []));
    }

    public function testGetShippingOptionsNoExpressButtons()
    {
        $oDeliverySet = $this->getMockBuilder(\Mollie\Payment\Application\Helper\DeliverySet::class)->disableOriginalConstructor()->getMock();
        $oDeliverySet->expects($this->never())->method('getDeliveryMethods');
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Helper\DeliverySet::class, $oDeliverySet);
        \Mollie\Payment\Application\Helper\DeliverySet::destroyInstance();

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['createBasketFromSnapshot', 'getAvailableWallets'])->getMock();
        $oExpress->method('getAvailableWallets')->willReturn([]);
        $oExpress->expects($this->never())->method('createBasketFromSnapshot');

        $aAddress = ['postalCode' => '80331', 'city' => 'München', 'region' => 'Bayern', 'country' => 'DE'];
        $aOptions = $oExpress->getShippingOptions($this->getExpressSession(ExpressSession::SOURCE_BASKET), $aAddress);

        \Mollie\Payment\Application\Helper\DeliverySet::destroyInstance();

        $this->assertEquals([], $aOptions);
    }

    public function testGetShippingOptions()
    {
        $oCurrency = new \stdClass();
        $oCurrency->name = 'EUR';

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->method('getBasketCurrency')->willReturn($oCurrency);

        $aDeliveryMethods = [];
        for ($i = 1; $i <= 11; $i++) {
            $aDeliveryMethods[] = ['label' => 'Delivery '.$i, 'detail' => '', 'amount' => 3.9, 'identifier' => 'set'.$i];
        }

        $aWallets = ['applepay' => 'mollieapplepay', 'paypal' => 'molliepaypal']; // Google Pay is no express button

        $oDeliverySet = $this->getMockBuilder(\Mollie\Payment\Application\Helper\DeliverySet::class)->disableOriginalConstructor()->getMock();
        $oDeliverySet->expects($this->once())
            ->method('getDeliveryMethods')
            ->with(
                $this->callback(function ($oUser) {
                    return $oUser->oxuser__oxzip->value === '80331' && $oUser->oxuser__oxcity->value === 'München' && !empty($oUser->oxuser__oxcountryid->value);
                }),
                $oBasket,
                $aWallets
            )
            ->willReturn($aDeliveryMethods);
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Helper\DeliverySet::class, $oDeliverySet);
        \Mollie\Payment\Application\Helper\DeliverySet::destroyInstance();

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['createBasketFromSnapshot', 'getAvailableWallets'])->getMock();
        $oExpress->method('createBasketFromSnapshot')->willReturn($oBasket);
        $oExpress->expects($this->once())->method('getAvailableWallets')->with(25.5, 'EUR', false)->willReturn($aWallets);

        $oExpressSession = $this->getExpressSession(ExpressSession::SOURCE_BASKET);
        $oExpressSession->mollieexpresssession__amount = new Field(25.5);
        $oExpressSession->mollieexpresssession__oxcurrency = new Field('EUR');

        $aAddress = ['postalCode' => '80331', 'city' => 'München', 'region' => 'Bayern', 'country' => 'DE'];
        $aOptions = $oExpress->getShippingOptions($oExpressSession, $aAddress);

        \Mollie\Payment\Application\Helper\DeliverySet::destroyInstance();

        $this->assertCount(Express::MAX_SHIPPING_OPTIONS, $aOptions);
        $this->assertEquals(['reference' => 'set1', 'description' => 'Delivery 1', 'amount' => ['value' => '3.90', 'currency' => 'EUR']], $aOptions[0]);
    }
}
