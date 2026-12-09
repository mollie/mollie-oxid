<?php

namespace Mollie\Payment\Tests\Unit\Application\Model\Request;

use Mollie\Api\Endpoints\SessionEndpoint;
use Mollie\Api\Exceptions\ApiException;
use Mollie\Api\MollieApiClient;
use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\Payment as PaymentHelper;
use Mollie\Payment\Application\Model\ExpressSession as ExpressSessionModel;
use Mollie\Payment\Application\Model\Request\ExpressSession;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\BasketItem;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Price;
use OxidEsales\Eshop\Core\UtilsObject;
use OxidEsales\TestingLibrary\UnitTestCase;

class ExpressSessionTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        PaymentHelper::destroyInstance();
        $this->setConfigParam('blMollieExpressWithoutBetaFeatures', false); // may be set in config.inc.php of the dev shop
    }

    protected function tearDown(): void
    {
        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        PaymentHelper::destroyInstance();

        parent::tearDown();
    }

    /**
     * @param  double $dPrice
     * @param  double $dVat
     * @return Price
     */
    protected function getPrice($dPrice, $dVat = 19)
    {
        $oPrice = new Price();
        $oPrice->setBruttoPriceMode();
        $oPrice->setPrice($dPrice, $dVat);
        return $oPrice;
    }

    /**
     * @param  string $sTitle
     * @param  double $dAmount
     * @param  double $dUnitPrice
     * @param  double $dTotalPrice
     * @return BasketItem
     */
    protected function getBasketItem($sTitle, $dAmount, $dUnitPrice, $dTotalPrice)
    {
        $oArticle = $this->getMockBuilder(Article::class)->disableOriginalConstructor()->setMethods(['isDownloadable', 'getLink'])->getMock();
        $oArticle->method('isDownloadable')->willReturn(false);
        $oArticle->method('getLink')->willReturn('https://shop.test/'.$sTitle.'.html');
        $oArticle->oxarticles__oxartnum = new Field('ART-'.$sTitle);

        $oBasketItem = $this->getMockBuilder(BasketItem::class)->disableOriginalConstructor()->getMock();
        $oBasketItem->method('getArticle')->willReturn($oArticle);
        $oBasketItem->method('getTitle')->willReturn($sTitle);
        $oBasketItem->method('getAmount')->willReturn($dAmount);
        $oBasketItem->method('getUnitPrice')->willReturn($this->getPrice($dUnitPrice));
        $oBasketItem->method('getPrice')->willReturn($this->getPrice($dTotalPrice));
        return $oBasketItem;
    }

    /**
     * @param  array $aItems
     * @param  double|false $dDiscount
     * @param  double|false $dVoucherDiscount
     * @return Basket
     */
    protected function getBasket($aItems, $dDiscount = false, $dVoucherDiscount = false)
    {
        $oCurrency = new \stdClass();
        $oCurrency->name = 'EUR';

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->method('getContents')->willReturn($aItems);
        $oBasket->method('getBasketCurrency')->willReturn($oCurrency);
        $oBasket->method('getAdditionalServicesVatPercent')->willReturn(19);
        $oBasket->method('getTotalDiscount')->willReturn($dDiscount !== false ? $this->getPrice($dDiscount) : null);
        $oBasket->method('getVoucherDiscount')->willReturn($dVoucherDiscount !== false ? $this->getPrice($dVoucherDiscount) : null);
        $oBasket->method('getCosts')->willReturn(null);
        return $oBasket;
    }

    /**
     * @return ExpressSessionModel
     */
    protected function getExpressSessionModel()
    {
        $oExpressSession = new ExpressSessionModel();
        $oExpressSession->mollieexpresssession__oxshopid = new Field(1);
        $oExpressSession->mollieexpresssession__reference = new Field('abc123');
        return $oExpressSession;
    }

    /**
     * @param  array $aLines
     * @return string
     */
    protected function getLineSum($aLines)
    {
        $dSum = 0;
        foreach ($aLines as $aLine) {
            $dSum = bcadd($dSum, $aLine['totalAmount']['value'], 2);
        }
        return $dSum;
    }

    public function testGetBasketLines()
    {
        $oBasket = $this->getBasket([
            $this->getBasketItem('shirt', 2, 9.99, 19.98),
        ]);

        $oRequest = new ExpressSession();
        $aLines = $oRequest->getBasketLines($oBasket, 19.98);

        $aExpected = [
            [
                'description' => 'shirt',
                'sku' => 'ART-shirt',
                'type' => 'physical',
                'quantity' => 2,
                'unitPrice' => ['value' => '9.99', 'currency' => 'EUR'],
                'totalAmount' => ['value' => '19.98', 'currency' => 'EUR'],
                'vatRate' => '19.00',
                'vatAmount' => ['value' => '3.19', 'currency' => 'EUR'],
                'productUrl' => 'https://shop.test/shirt.html',
            ],
        ];
        $this->assertEquals($aExpected, $aLines);
    }

    /**
     * @return array
     */
    public function productUrlProvider()
    {
        return [
            ['https://shop.test/shirt.html', 'https://shop.test/shirt.html'],
            ['https://shop.test/shirt.html?force_sid=0c82d52e0f5abd0eb02b71db7fe21bf9', 'https://shop.test/shirt.html'],
            ['https://shop.test/index.php?cl=details&amp;anid=abc&amp;force_sid=0c82d52e', 'https://shop.test/index.php?cl=details&anid=abc'],
            ['https://shop.test/index.php?force_sid=0c82d52e&amp;cl=details&amp;anid=abc', 'https://shop.test/index.php?cl=details&anid=abc'],
        ];
    }

    /**
     * @dataProvider productUrlProvider
     * @param  string $sLink
     * @param  string $sExpected
     */
    public function testGetBasketLinesProductUrlWithoutSessionId($sLink, $sExpected)
    {
        $oArticle = $this->getMockBuilder(Article::class)->disableOriginalConstructor()->setMethods(['isDownloadable', 'getLink'])->getMock();
        $oArticle->method('isDownloadable')->willReturn(false);
        $oArticle->method('getLink')->willReturn($sLink);
        $oArticle->oxarticles__oxartnum = new Field('ART-1');

        $oBasketItem = $this->getMockBuilder(BasketItem::class)->disableOriginalConstructor()->getMock();
        $oBasketItem->method('getArticle')->willReturn($oArticle);
        $oBasketItem->method('getTitle')->willReturn('shirt');
        $oBasketItem->method('getAmount')->willReturn(1);
        $oBasketItem->method('getUnitPrice')->willReturn($this->getPrice(10));
        $oBasketItem->method('getPrice')->willReturn($this->getPrice(10));

        $oRequest = new ExpressSession();
        $aLines = $oRequest->getBasketLines($this->getBasket([$oBasketItem]), 10.00);

        $this->assertEquals($sExpected, $aLines[0]['productUrl']);
    }

    public function testGetBasketLinesWithoutBetaFeaturesAddsShippingLine()
    {
        $oCurrency = new \stdClass();
        $oCurrency->name = 'EUR';

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->method('getContents')->willReturn([$this->getBasketItem('shirt', 1, 10, 10)]);
        $oBasket->method('getBasketCurrency')->willReturn($oCurrency);
        $oBasket->method('getAdditionalServicesVatPercent')->willReturn(19);
        $oBasket->method('getShippingId')->willReturn('oxidstandard');
        $oBasket->method('getCosts')->willReturnCallback(function ($sName) {
            return $sName === 'oxdelivery' ? $this->getPrice(4.90) : null;
        });

        $oDeliverySet = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\DeliverySet::class)->disableOriginalConstructor()->setMethods(['load'])->getMock();
        $oDeliverySet->expects($this->once())->method('load')->with('oxidstandard')->willReturn(true);
        $oDeliverySet->oxdeliveryset__oxtitle = new Field('Standard & Co');
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\DeliverySet::class, $oDeliverySet);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['isWithoutBetaFeatures'])->getMock();
        $oExpress->method('isWithoutBetaFeatures')->willReturn(true);
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oRequest = new ExpressSession();
        $aLines = $oRequest->getBasketLines($oBasket, 14.90);

        $this->assertCount(2, $aLines);
        $this->assertEquals('shipping_fee', $aLines[1]['type']);
        $this->assertEquals('oxidstandard', $aLines[1]['sku']);
        $this->assertEquals('Standard & Co', $aLines[1]['description']);
        $this->assertEquals('4.90', $aLines[1]['totalAmount']['value']);
    }

    public function testGetBasketLinesFractionalAmount()
    {
        $oBasket = $this->getBasket([
            $this->getBasketItem('fabric', 1.5, 10.00, 15.00),
        ]);

        $oRequest = new ExpressSession();
        $aLines = $oRequest->getBasketLines($oBasket, 15.00);

        $this->assertCount(1, $aLines);
        $this->assertEquals(1, $aLines[0]['quantity']);
        $this->assertEquals('1.5 x fabric', $aLines[0]['description']);
        $this->assertEquals('15.00', $aLines[0]['unitPrice']['value']);
        $this->assertEquals('15.00', $aLines[0]['totalAmount']['value']);
    }

    public function testGetBasketLinesItemDiscount()
    {
        // unit price * quantity is higher than the total price, e.g. through scale prices
        $oBasket = $this->getBasket([
            $this->getBasketItem('cup', 3, 3.34, 10.00),
        ]);

        $oRequest = new ExpressSession();
        $aLines = $oRequest->getBasketLines($oBasket, 10.00);

        $this->assertEquals(3, $aLines[0]['quantity']);
        $this->assertEquals(['value' => '0.02', 'currency' => 'EUR'], $aLines[0]['discountAmount']);
        $this->assertEquals('10.00', $this->getLineSum($aLines));
    }

    public function testGetBasketLinesDiscountAndVoucher()
    {
        $oBasket = $this->getBasket([
            $this->getBasketItem('shirt', 1, 50.00, 50.00),
        ], 5.00, 10.00);

        $oRequest = new ExpressSession();
        $aLines = $oRequest->getBasketLines($oBasket, 35.00);

        $this->assertCount(3, $aLines);
        $this->assertEquals('discount', $aLines[1]['type']);
        $this->assertEquals('-5.00', $aLines[1]['totalAmount']['value']);
        $this->assertEquals('-0.80', $aLines[1]['vatAmount']['value']);
        $this->assertEquals('discount', $aLines[2]['type']);
        $this->assertEquals('-10.00', $aLines[2]['unitPrice']['value']);
        $this->assertArrayNotHasKey('discountAmount', $aLines[2]);
        $this->assertEquals('35.00', $this->getLineSum($aLines));
    }

    public function testGetBasketLinesRoundingCorrection()
    {
        $oBasket = $this->getBasket([
            $this->getBasketItem('shirt', 1, 10.00, 10.00),
        ]);

        $oRequest = new ExpressSession();
        $aLines = $oRequest->getBasketLines($oBasket, 10.01);

        $this->assertCount(2, $aLines);
        $this->assertEquals('surcharge', $aLines[1]['type']);
        $this->assertEquals('0.01', $aLines[1]['totalAmount']['value']);
        $this->assertEquals('10.01', $this->getLineSum($aLines));
    }

    public function testGetSessionParameters()
    {
        $this->setConfigParam('blMollieExpressWithoutBetaFeatures', false);

        $oBasket = $this->getBasket([
            $this->getBasketItem('shirt', 1, 10.00, 10.00),
        ]);

        $oRequest = new ExpressSession();
        $aParams = $oRequest->getSessionParameters($oBasket, $this->getExpressSessionModel(), 10.00);

        $this->assertEquals(['value' => '10.00', 'currency' => 'EUR'], $aParams['amount']);
        $this->assertStringContainsString('cl=mollieExpress&fnc=handleReturn&ref=abc123', $aParams['redirectUrl']);
        $this->assertStringContainsString('cl=mollieWebhook', $aParams['payment']['webhookUrl']);
        $this->assertEquals(['express_ref' => 'abc123', 'store_id' => 1], $aParams['metadata']);
        $this->assertEquals(['email', 'billing-address', 'shipping-address'], $aParams['requiredCustomerDetails']);
        $this->assertStringContainsString('cl=mollieExpress&fnc=shippingCallback&ref=abc123', $aParams['shipping']['callbackUrl']);
        $this->assertNotEmpty($aParams['description']);
    }

    public function testGetSessionParametersWithoutBetaFeatures()
    {
        $this->setConfigParam('blMollieExpressWithoutBetaFeatures', true);

        $oBasket = $this->getBasket([
            $this->getBasketItem('shirt', 1, 10.00, 10.00),
        ]);

        $oRequest = new ExpressSession();
        $aParams = $oRequest->getSessionParameters($oBasket, $this->getExpressSessionModel(), 10.00);

        $this->assertArrayNotHasKey('requiredCustomerDetails', $aParams);
        $this->assertArrayNotHasKey('shipping', $aParams);
    }

    public function testCreateSession()
    {
        $oSession = new \stdClass();
        $oSession->resource = 'session';
        $oSession->id = 'sess_test';
        $oSession->clientAccessToken = 'token';

        $oEndpoint = $this->getMockBuilder(SessionEndpoint::class)->disableOriginalConstructor()->getMock();
        $oEndpoint->expects($this->once())->method('create')->willReturn($oSession);

        $oApi = $this->getMockBuilder(MollieApiClient::class)->disableOriginalConstructor()->getMock();
        $oApi->sessions = $oEndpoint;

        $oPaymentHelper = $this->getMockBuilder(PaymentHelper::class)->disableOriginalConstructor()->setMethods(['loadMollieApi'])->getMock();
        $oPaymentHelper->method('loadMollieApi')->willReturn($oApi);
        UtilsObject::setClassInstance(PaymentHelper::class, $oPaymentHelper);

        $oRequestLog = $this->getMockBuilder(\Mollie\Payment\Application\Model\RequestLog::class)->disableOriginalConstructor()->getMock();
        $oRequestLog->expects($this->once())->method('logRequest');
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Model\RequestLog::class, $oRequestLog);

        $oBasket = $this->getBasket([
            $this->getBasketItem('shirt', 1, 10.00, 10.00),
        ]);

        $oRequest = new ExpressSession();
        $result = $oRequest->createSession($oBasket, $this->getExpressSessionModel(), 10.00);

        $this->assertEquals('sess_test', $result->id);
    }

    public function testCreateSessionApiException()
    {
        $oEndpoint = $this->getMockBuilder(SessionEndpoint::class)->disableOriginalConstructor()->getMock();
        $oEndpoint->method('create')->willThrowException(new ApiException('Test error'));

        $oApi = $this->getMockBuilder(MollieApiClient::class)->disableOriginalConstructor()->getMock();
        $oApi->sessions = $oEndpoint;

        $oPaymentHelper = $this->getMockBuilder(PaymentHelper::class)->disableOriginalConstructor()->setMethods(['loadMollieApi'])->getMock();
        $oPaymentHelper->method('loadMollieApi')->willReturn($oApi);
        UtilsObject::setClassInstance(PaymentHelper::class, $oPaymentHelper);

        $oRequestLog = $this->getMockBuilder(\Mollie\Payment\Application\Model\RequestLog::class)->disableOriginalConstructor()->getMock();
        $oRequestLog->expects($this->once())->method('logExceptionResponse');
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Model\RequestLog::class, $oRequestLog);

        $oBasket = $this->getBasket([
            $this->getBasketItem('shirt', 1, 10.00, 10.00),
        ]);

        $this->expectException(ApiException::class);

        $oRequest = new ExpressSession();
        $oRequest->createSession($oBasket, $this->getExpressSessionModel(), 10.00);
    }
}
