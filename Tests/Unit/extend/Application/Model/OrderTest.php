<?php

namespace Mollie\Payment\Tests\Unit\extend\Application\Model;

use Mollie\Payment\Application\Helper\Payment;
use Mollie\Payment\Application\Helper\PaymentFinishLink;
use Mollie\Payment\Application\Model\Payment\Creditcard;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\OrderArticle;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Application\Model\UserPayment;
use OxidEsales\Eshop\Core\Config;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Email;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\Request;
use OxidEsales\Eshop\Core\Session;
use OxidEsales\Eshop\Core\UtilsObject;
use OxidEsales\TestingLibrary\UnitTestCase;

class OrderTest extends UnitTestCase
{
    public function testMollieSetOrderNumber()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->setId();
        $oOrder->save();
        $oOrder->mollieSetOrderNumber();

        $this->assertTrue(is_numeric($oOrder->oxorder__oxordernr->value));
    }

    public function testMollieGetPaymentModel()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $result = $oOrder->mollieGetPaymentModel();

        $this->assertInstanceOf(Creditcard::class, $result);
    }

    public function testMollieMarkOrderAsShipped()
    {
        Payment::destroyInstance();

        $oResponse = $this->getMockBuilder(\Mollie\Api\Resources\Shipment::class)->disableOriginalConstructor()->getMock();

        $oApiOrder = $this->getMockBuilder(\Mollie\Api\Resources\Order::class)->disableOriginalConstructor()->getMock();
        $oApiOrder->method('shipAll')->willReturn($oResponse);

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\OrderEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willReturn($oApiOrder);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpoint')->willReturn($oApiEndpoint);
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);
        $oPaymentHelper->method('isMolliePaymentMethod')->willReturn(true);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxtrackcode = new Field("test123");
        $oOrder->oxorder__oxpaymenttype = new Field("molliecreditcard");
        $result = $oOrder->mollieMarkOrderAsShipped();

        $this->assertNull($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieMarkOrderAsShippedPaymentAlreadyCaptured()
    {
        $oOrder = $this->getShippedCaptureTestOrder(43.80, 43.80);
        $oOrder->expects($this->never())->method('mollieCaptureOrder');

        $oOrder->mollieMarkOrderAsShipped();

        $this->assertShippedCaptureFlags($oOrder->getId());
        $this->deleteShippedCaptureTestOrder($oOrder);
    }

    public function testMollieMarkOrderAsShippedPaymentPartiallyCaptured()
    {
        $oOrder = $this->getShippedCaptureTestOrder(43.80, 20.00);
        $oOrder->expects($this->once())->method('mollieCaptureOrder')->willReturn(null);

        $oOrder->mollieMarkOrderAsShipped();

        $this->assertShippedCaptureFlags($oOrder->getId());
        $this->deleteShippedCaptureTestOrder($oOrder);
    }

    public function testMollieMarkOrderAsShippedPaymentNotCaptured()
    {
        $oOrder = $this->getShippedCaptureTestOrder(43.80, 0);
        $oOrder->expects($this->once())->method('mollieCaptureOrder')->willReturn(null);

        $oOrder->mollieMarkOrderAsShipped();

        $this->assertShippedCaptureFlags($oOrder->getId());
        $this->deleteShippedCaptureTestOrder($oOrder);
    }

    /**
     * Saved Klarna order with manual capture, payment of the Payments API with the given amounts
     *
     * @param  float $dAmount
     * @param  float $dAmountCaptured
     * @return \PHPUnit\Framework\MockObject\MockObject|\Mollie\Payment\extend\Application\Model\Order
     */
    protected function getShippedCaptureTestOrder($dAmount, $dAmountCaptured)
    {
        Payment::destroyInstance();

        $oApiPayment = $this->getMockBuilder(\Mollie\Api\Resources\Payment::class)->disableOriginalConstructor()->setMethods(['getAmountCaptured'])->getMock();
        $oApiPayment->method('getAmountCaptured')->willReturn((float)$dAmountCaptured);
        $oApiPayment->amount = (object)['value' => number_format($dAmount, 2, '.', ''), 'currency' => 'EUR'];

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\PaymentEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willReturn($oApiPayment);

        $oPaymentModel = $this->getMockBuilder(\Mollie\Payment\Application\Model\Payment\Klarna::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);
        $oPaymentModel->method('isShippedCaptureSupported')->willReturn(true);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);
        $oPaymentHelper->method('isMolliePaymentMethod')->willReturn(true);
        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oRequestLog = $this->getMockBuilder(\Mollie\Payment\Application\Model\RequestLog::class)->disableOriginalConstructor()->getMock();
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Model\RequestLog::class, $oRequestLog);

        $oOrder = $this->getMockBuilder(\Mollie\Payment\extend\Application\Model\Order::class)->setMethods(['mollieCaptureOrder'])->getMock();
        $oOrder->setId('shippedCaptureTest');
        $oOrder->oxorder__oxpaymenttype = new Field('mollieklarna');
        $oOrder->oxorder__mollieapi = new Field('payment');
        $oOrder->oxorder__molliecapturemethod = new Field('manual');
        $oOrder->oxorder__oxtransid = new Field('tr_shippedCaptureTest');
        $oOrder->save();
        DatabaseProvider::getDb()->execute("UPDATE oxorder SET mollieshipmenthasbeenmarked = 0, molliewascaptured = 0 WHERE oxid = ?", [$oOrder->getId()]);

        return $oOrder;
    }

    /**
     * @param  string $sOrderId
     * @return void
     */
    protected function assertShippedCaptureFlags($sOrderId)
    {
        $aRow = DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC)->getRow("SELECT mollieshipmenthasbeenmarked, molliewascaptured FROM oxorder WHERE oxid = ?", [$sOrderId]);
        $this->assertEquals(1, $aRow['mollieshipmenthasbeenmarked']);
        $this->assertEquals(1, $aRow['molliewascaptured']);
    }

    /**
     * @param  \Mollie\Payment\extend\Application\Model\Order $oOrder
     * @return void
     */
    protected function deleteShippedCaptureTestOrder($oOrder)
    {
        $oOrder->delete();
        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieMarkOrderAsShippedNonMolliePayment()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxpaymenttype = new Field("oxcreditcard");
        $result = $oOrder->mollieMarkOrderAsShipped();

        $this->assertNull($result);
    }

    public function testMollieMarkOrderAsShippedException()
    {
        Payment::destroyInstance();

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\OrderEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willThrowException(new \Exception('Test-Exception'));

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpoint')->willReturn($oApiEndpoint);
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);
        $oPaymentHelper->method('isMolliePaymentMethod')->willReturn(true);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxtrackcode = new Field("test123");
        $oOrder->oxorder__oxpaymenttype = new Field("molliecreditcard");
        $result = $oOrder->mollieMarkOrderAsShipped();

        $this->assertNull($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieUpdateShippingTrackingCode()
    {
        Payment::destroyInstance();

        $oShipment = $this->getMockBuilder(\Mollie\Api\Resources\Shipment::class)->disableOriginalConstructor()->getMock();

        $oApiOrder = $this->getMockBuilder(\Mollie\Api\Resources\Order::class)->disableOriginalConstructor()->getMock();
        $oApiOrder->method('shipments')->willReturn([$oShipment]);

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\OrderEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willReturn($oApiOrder);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpoint')->willReturn($oApiEndpoint);
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $result = $oOrder->mollieUpdateShippingTrackingCode("trackingCode");

        $this->assertNull($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieUpdateShippingTrackingCodeException()
    {
        Payment::destroyInstance();

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\OrderEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willThrowException(new \Exception('Test-Exception'));

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpoint')->willReturn($oApiEndpoint);
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $result = $oOrder->mollieUpdateShippingTrackingCode("trackingCode");

        $this->assertNull($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieIsMolliePaymentUsed()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();

        $this->assertFalse($oOrder->mollieIsMolliePaymentUsed());

        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');

        $this->assertTrue($oOrder->mollieIsMolliePaymentUsed());
    }

    public function testMollieUncancelOrder()
    {
        $oOrderarticle = $this->getMockBuilder(OrderArticle::class)->disableOriginalConstructor()->getMock();
        
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxstorno = new Field(1);
        $oOrder->setOrderArticleList([$oOrderarticle]);
        $oOrder->mollieUncancelOrder();

        $this->assertEquals(0, $oOrder->oxorder__oxstorno->value);
    }

    public function testMollieIsPaid()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();

        $this->assertFalse($oOrder->mollieIsPaid());

        $oOrder->save();
        $oOrder->mollieMarkAsPaid();

        $this->assertTrue($oOrder->mollieIsPaid());
    }

    public function testMollieMarkAsSecondChanceMailSent()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->mollieMarkAsSecondChanceMailSent();

        $this->assertNotEmpty($oOrder->oxorder__molliesecondchancemailsent->value);
    }

    public function testMollieSetFolder()
    {
        $expected = "TestFolder";

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->mollieSetFolder($expected);

        $this->assertEquals($expected, $oOrder->oxorder__oxfolder->value);
    }

    public function testMollieIsReturnAfterPayment()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $result = $oOrder->mollieIsReturnAfterPayment();

        $this->assertFalse($result);

        $oRequest = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $oRequest->method('getRequestEscapedParameter')->willReturn('handleMollieReturn');

        Registry::set(Request::class, $oRequest);

        $result = $oOrder->mollieIsReturnAfterPayment();

        $this->assertTrue($result);
    }

    public function testCheckOrderExist()
    {
        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $result = $oOrder->_checkOrderExist($oOrder->getId());

        $this->assertFalse($result);

        $oOrder->save();
        $result = $oOrder->_checkOrderExist($oOrder->getId());
        $this->assertTrue($result);

        $oOrder->setNonPublicVar('blMollieFinalizeReturnMode', true);
        $oOrder->setNonPublicVar('blMollieReinitializePaymentMode', true);

        $result = $oOrder->_checkOrderExist($oOrder->getId());

        $this->assertFalse($result);
    }

    public function testLoadFromBasket()
    {
        $expected = "test";

        $oBasket = Registry::getSession()->getBasket();

        $oSession = $this->getMockBuilder(Session::class)->disableOriginalConstructor()->getMock();
        $oSession->method('getVariable')->willReturn($expected);

        Registry::set(Session::class, $oSession);
        
        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->_loadFromBasket($oBasket);

        $this->assertEquals($expected, $oOrder->oxorder__oxremark->value);

        $oOrder->setNonPublicVar('blMollieFinalizeReturnMode', true);

        $result = $oOrder->_loadFromBasket($oBasket);

        $this->assertNull($result);
    }

    public function testSetPayment()
    {
        $oPayment = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Payment::class)->disableOriginalConstructor()->getMock();
        $oPayment->method('load')->willReturn(true);
        $oPayment->method('__get')->willReturn(new Field('test'));

        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Payment::class, $oPayment);

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $oOrder->oxorder__oxuserid = new Field('test');
        $result = $oOrder->_setPayment('molliecreditcard');

        $this->assertInstanceOf(\OxidEsales\Eshop\Application\Model\UserPayment::class, $result);

        $oOrder->setNonPublicVar('blMollieFinalizeReturnMode', true);
        $result = $oOrder->_setPayment('molliecreditcard');

        $this->assertInstanceOf(\OxidEsales\Eshop\Application\Model\UserPayment::class, $result);
    }

    public function testExecutePayment()
    {
        $oBasket = Registry::getSession()->getBasket();

        $oUserpayment = $this->getMockBuilder(UserPayment::class)->disableOriginalConstructor()->getMock();

        $oPaymentGateway = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\PaymentGateway::class)->disableOriginalConstructor()->getMock();
        $oPaymentGateway->method('executePayment')->willReturn(true);

        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\PaymentGateway::class, $oPaymentGateway);

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $result = $oOrder->_executePayment($oBasket, $oUserpayment);

        $this->assertTrue($result);

        $oOrder->setNonPublicVar('blMollieFinalizeReturnMode', true);
        $oOrder->setNonPublicVar('blMollieReinitializePaymentMode', true);
        $oOrder->oxorder__oxordernr = new Field('test');

        $result = $oOrder->_executePayment($oBasket, $oUserpayment);

        $this->assertTrue($result);
        $this->assertEmpty($oOrder->oxorder__oxordernr->value);

        $result = $oOrder->_setNumber();

        $this->assertTrue($result);
        $this->assertEquals('test', $oOrder->oxorder__oxordernr->value);
        $this->assertEquals('test', $oOrder->oxorder__oxordernr->getRawValue()); // value used when saving the order
    }

    public function testSetFolder()
    {
        $expected = "MolliePending";

        $oBasket = Registry::getSession()->getBasket();
        $oBasket->setPayment('OxidCorePayment');
        Registry::getSession()->setBasket($oBasket);

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->_setFolder();

        $this->assertNotEmpty($oOrder->oxorder__oxfolder->value);
        $this->assertNotEquals($expected, $oOrder->oxorder__oxfolder->value);

        $oBasket = Registry::getSession()->getBasket();
        $oBasket->setPayment('molliecreditcard');
        Registry::getSession()->setBasket($oBasket);

        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn($expected);

        Registry::set(Config::class, $oConfig);

        $oOrder->_setFolder();

        $this->assertEquals($expected, $oOrder->oxorder__oxfolder->value);
    }

    public function testSetOrderStatus()
    {
        $expected = "testStatus";

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $oOrder->oxorder__oxtransstatus = new Field('NOT_FINISHED');
        $oOrder->save();
        $oOrder->setNonPublicVar('mollieRecalculateOrder', true);
        $oOrder->setNonPublicVar('mollieTransStatusBeforeRecalculation', 'NOT_FINISHED');
        $oOrder->_setOrderStatus($expected);

        $this->assertEquals('NOT_FINISHED', $oOrder->oxorder__oxtransstatus->value);

        $oOrder->setNonPublicVar('mollieRecalculateOrder', false);
        $oOrder->_setOrderStatus($expected);

        $this->assertEquals($expected, $oOrder->oxorder__oxtransstatus->value);
    }

    public function testSetOrderStatusRecalculateFinishedOrder()
    {
        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $oOrder->oxorder__oxtransstatus = new Field('OK');
        $oOrder->save();
        $oOrder->setNonPublicVar('mollieRecalculateOrder', true);
        $oOrder->setNonPublicVar('mollieTransStatusBeforeRecalculation', 'OK');

        // steps of finalizeOrder during a recalculation: _loadFromBasket sets the status to ERROR in the order object,
        // then the status is set to NOT_FINISHED, the order is saved and the status is set to OK
        $oOrder->oxorder__oxtransstatus = new Field('ERROR');
        $oOrder->_setOrderStatus('NOT_FINISHED');
        $oOrder->save();
        $oOrder->_setOrderStatus('OK');

        $this->assertEquals('OK', $oOrder->oxorder__oxtransstatus->value);
        $this->assertEquals('OK', DatabaseProvider::getDb()->getOne("SELECT oxtransstatus FROM oxorder WHERE oxid = ?", [$oOrder->getId()]));
    }

    public function testSetOrderStatusRecalculateNoMollieOrder()
    {
        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->oxorder__oxpaymenttype = new Field('oxidinvoice');
        $oOrder->oxorder__oxtransstatus = new Field('NOT_FINISHED');
        $oOrder->save();
        $oOrder->setNonPublicVar('mollieRecalculateOrder', true);

        $oOrder->_setOrderStatus('OK');

        $this->assertEquals('OK', $oOrder->oxorder__oxtransstatus->value);
    }

    public function testValidateStock()
    {
        $oBasket = Registry::getSession()->getBasket();

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $result = $oOrder->validateStock($oBasket);

        $this->assertNull($result);

        $oOrder->setNonPublicVar('blMollieFinalizeReturnMode', true);

        $result = $oOrder->validateStock($oBasket);

        $this->assertNull($result);
    }

    public function testValidateOrder()
    {
        $oBasket = Registry::getSession()->getBasket();

        $oUser = $oBasket->getUser();

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->oxorder__oxuserid = new Field('test');
        $result = $oOrder->validateOrder($oBasket, $oUser);

        $this->assertEquals(\Mollie\Payment\extend\Application\Model\Order::ORDER_STATE_INVALIDPAYMENT, $result);

        $oOrder->setNonPublicVar('blMollieFinishOrderReturnMode', true);

        $result = $oOrder->validateOrder($oBasket, $oUser);

        $this->assertNull($result);
    }

    public function testValidatePayment()
    {
        $oBasket = Registry::getSession()->getBasket();

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $result = $oOrder->validatePayment($oBasket);

        $this->assertEquals(\Mollie\Payment\extend\Application\Model\Order::ORDER_STATE_INVALIDPAYMENT, $result);

        $oOrder->setNonPublicVar('blMollieReinitializePaymentMode', true);

        $result = $oOrder->validatePayment($oBasket);

        $this->assertNull($result);
    }

    public function testFinalizeOrder()
    {
        $oRequest = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $oRequest->method('getRequestEscapedParameter')->willReturn('handleMollieReturn');

        Registry::set(Request::class, $oRequest);

        $oBasket = Registry::getSession()->getBasket();
        $oBasket->setPayment('molliecreditcard');

        $oUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oUser->method('__get')->willReturn('test');

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->oxorder__oxpaymenttype = new Field("molliecreditcard");
        $return = $oOrder->finalizeOrder($oBasket, $oUser);

        $this->assertEquals($return, Order::ORDER_STATE_INVALIDPAYMENT);
    }

    public function testValidateDeliveryAddress()
    {
        $oUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oUser->method('getEncodedDeliveryAddress')->willReturn('test');

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $result = $oOrder->validateDeliveryAddress($oUser);

        $this->assertEquals(\Mollie\Payment\extend\Application\Model\Order::ORDER_STATE_INVALIDDELADDRESSCHANGED, $result);

        $oOrder->setNonPublicVar('blMollieReinitializePaymentMode', true);

        $result = $oOrder->validateDeliveryAddress($oUser);

        $this->assertEquals(0, $result);
    }

    public function testCancelOrder()
    {
        Payment::destroyInstance();

        $expected = 'mollieCancelFolder';

        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn($expected);

        Registry::set(Config::class, $oConfig);

        $oApiOrder = $this->getMockBuilder(\Mollie\Api\Resources\Order::class)->disableOriginalConstructor()->getMock();
        $oApiOrder->method('cancel')->willReturn(true);
        $oApiOrder->isCancelable = true;

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\OrderEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willReturn($oApiOrder);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpoint')->willReturn($oApiEndpoint);
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);
        $oPaymentHelper->method('isMolliePaymentMethod')->willReturn(true);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $oOrder->cancelOrder();

        $this->assertEquals($expected, $oOrder->oxorder__oxfolder->value);

        Payment::destroyInstance();
    }

    /**
     * Creates a saved order for the payment finish token tests
     *
     * @return \Mollie\Payment\extend\Application\Model\Order
     */
    protected function getFinishTokenTestOrder()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->setId('unitTestFinishTokenOrder');
        $oOrder->save();
        return $oOrder;
    }

    /**
     * Returns the token saved in the database for the test order
     *
     * @return string
     */
    protected function getSavedFinishToken()
    {
        return \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->getOne("SELECT molliefinishpaymenttoken FROM oxorder WHERE oxid = 'unitTestFinishTokenOrder'");
    }

    protected function deleteFinishTokenTestOrder()
    {
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute("DELETE FROM oxorder WHERE oxid = 'unitTestFinishTokenOrder'");
        PaymentFinishLink::destroyInstance();
    }

    public function testMollieGetPaymentFinishUrl()
    {
        $oOrder = $this->getFinishTokenTestOrder();

        $result = $oOrder->mollieGetPaymentFinishUrl();

        $this->assertNotFalse(strpos($result, "cl=mollieFinishPayment"));
        parse_str((string)parse_url($result, PHP_URL_QUERY), $aParams);
        $this->assertEquals('unitTestFinishTokenOrder', $aParams['id']);

        // token is generated once, saved and reused - displaying the link must not invalidate older links
        $sToken = $aParams[PaymentFinishLink::PARAM_TOKEN];
        $this->assertTrue(PaymentFinishLink::getInstance()->isWellFormedToken($sToken));
        $this->assertEquals($sToken, $this->getSavedFinishToken());
        $this->assertEquals($result, $oOrder->mollieGetPaymentFinishUrl());

        $this->deleteFinishTokenTestOrder();
    }

    public function testMollieIsPaymentFinishTokenValid()
    {
        $oOrder = $this->getFinishTokenTestOrder();
        parse_str((string)parse_url($oOrder->mollieGetPaymentFinishUrl(), PHP_URL_QUERY), $aParams);
        $sToken = $aParams[PaymentFinishLink::PARAM_TOKEN];

        $this->assertTrue($oOrder->mollieIsPaymentFinishTokenValid($sToken));

        // missing or broken tokens (i.e. truncated by an email client) are rejected but do NOT lock the link
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenValid(null));
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenValid(substr($sToken, 0, 40)));
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenValid([$sToken]));
        $this->assertTrue($oOrder->mollieIsPaymentFinishTokenValid($sToken));
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenInvalidated());

        // a wrong token locks the link, afterwards even the correct token is rejected
        $sWrongToken = PaymentFinishLink::getInstance()->generateToken();
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenValid($sWrongToken));
        $this->assertTrue($oOrder->mollieIsPaymentFinishTokenInvalidated());
        $this->assertEquals(PaymentFinishLink::TOKEN_INVALIDATED, $this->getSavedFinishToken());
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenValid($sToken));
        $this->assertFalse($oOrder->mollieGetPaymentFinishUrl());

        // lock is also persisted for newly loaded order objects
        $oLoadedOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oLoadedOrder->load('unitTestFinishTokenOrder');
        $this->assertFalse($oLoadedOrder->mollieIsPaymentFinishTokenValid($sToken));
        $this->assertFalse($oLoadedOrder->mollieGetPaymentFinishUrl());

        // renewing (admin) lifts the lock with a new token, the old token stays invalid
        $sNewToken = $oLoadedOrder->mollieRenewPaymentFinishToken();
        $this->assertNotEquals($sToken, $sNewToken);
        $this->assertFalse($oLoadedOrder->mollieIsPaymentFinishTokenInvalidated());
        $this->assertTrue($oLoadedOrder->mollieIsPaymentFinishTokenValid($sNewToken));

        $this->deleteFinishTokenTestOrder();
    }

    public function testMollieIsPaymentFinishTokenValidWithoutToken()
    {
        // orders without generated token (i.e. old links containing only the order id) are rejected
        $oOrder = $this->getFinishTokenTestOrder();

        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenValid(str_repeat('a', 64)));
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenInvalidated());

        $this->deleteFinishTokenTestOrder();
    }

    public function testMollieSendSecondChanceEmailLockedLink()
    {
        $oEmail = $this->getMockBuilder(Email::class)->disableOriginalConstructor()->getMock();
        $oEmail->expects($this->once())->method('mollieSendSecondChanceEmail');
        UtilsObject::setClassInstance(Email::class, $oEmail);

        $oOrder = $this->getFinishTokenTestOrder();
        $oOrder->mollieInvalidatePaymentFinishToken();

        // cronjob: no email for locked links
        $this->assertFalse($oOrder->mollieSendSecondChanceEmail());
        $this->assertTrue($oOrder->mollieIsPaymentFinishTokenInvalidated());

        // admin: new link is generated and sent
        $this->assertTrue($oOrder->mollieSendSecondChanceEmail(true));
        $this->assertFalse($oOrder->mollieIsPaymentFinishTokenInvalidated());
        $this->assertTrue(PaymentFinishLink::getInstance()->isWellFormedToken($this->getSavedFinishToken()));

        $this->deleteFinishTokenTestOrder();
    }

    public function testMollieIsOrderInUnfinishedState()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $result = $oOrder->mollieIsOrderInUnfinishedState();

        $this->assertFalse($result);

        $folder = "mollieTestFolder";

        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn($folder);

        Registry::set(Config::class, $oConfig);

        $oOrder->oxorder__oxtransstatus = new \OxidEsales\Eshop\Core\Field("NOT_FINISHED");
        $oOrder->oxorder__oxfolder = new \OxidEsales\Eshop\Core\Field($folder);
        $oOrder->oxorder__oxpaid = new \OxidEsales\Eshop\Core\Field("2026-12-11 10:00:00");

        $result = $oOrder->mollieIsOrderInUnfinishedState();

        $this->assertTrue($result);
    }

    public function testMollieIsOrderInUnfinishedStateUnpaidInProcessingFolder()
    {
        // Pending and processing folder are configured to be the same folder
        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn("ORDERFOLDER_NEW");
        Registry::set(Config::class, $oConfig);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxtransstatus = new Field("NOT_FINISHED");
        $oOrder->oxorder__oxfolder = new Field("ORDERFOLDER_NEW");
        $oOrder->oxorder__oxpaid = new Field("0000-00-00 00:00:00");
        $oOrder->oxorder__molliecapturemethod = new Field("");

        $this->assertFalse($oOrder->mollieIsOrderInUnfinishedState());
    }

    public function testMollieIsOrderInUnfinishedStateManualCaptureOpenInProcessingFolder()
    {
        // Pending and processing folder are configured to be the same folder
        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn("ORDERFOLDER_NEW");
        Registry::set(Config::class, $oConfig);

        $oTransaction = $this->getMockBuilder(\Mollie\Api\Resources\Payment::class)->disableOriginalConstructor()->getMock();
        $oTransaction->method('isAuthorized')->willReturn(false);

        $oOrder = $this->getMockBuilder(\Mollie\Payment\extend\Application\Model\Order::class)->disableOriginalConstructor()->setMethods(['mollieGetTransaction'])->getMock();
        $oOrder->method('mollieGetTransaction')->willReturn($oTransaction);
        $oOrder->oxorder__oxtransstatus = new Field("NOT_FINISHED");
        $oOrder->oxorder__oxfolder = new Field("ORDERFOLDER_NEW");
        $oOrder->oxorder__oxpaid = new Field("0000-00-00 00:00:00");
        $oOrder->oxorder__molliecapturemethod = new Field("manual");

        $this->assertFalse($oOrder->mollieIsOrderInUnfinishedState());
    }

    public function testMollieIsOrderInUnfinishedStateManualCaptureAuthorized()
    {
        $oConfig = $this->getMockBuilder(Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn("ORDERFOLDER_FINISHED");
        Registry::set(Config::class, $oConfig);

        $oTransaction = $this->getMockBuilder(\Mollie\Api\Resources\Payment::class)->disableOriginalConstructor()->getMock();
        $oTransaction->method('isAuthorized')->willReturn(true);

        $oOrder = $this->getMockBuilder(\Mollie\Payment\extend\Application\Model\Order::class)->disableOriginalConstructor()->setMethods(['mollieGetTransaction'])->getMock();
        $oOrder->method('mollieGetTransaction')->willReturn($oTransaction);
        $oOrder->oxorder__oxtransstatus = new Field("NOT_FINISHED");
        $oOrder->oxorder__oxfolder = new Field("ORDERFOLDER_NEW");
        $oOrder->oxorder__oxpaid = new Field("0000-00-00 00:00:00");
        $oOrder->oxorder__molliecapturemethod = new Field("manual");

        $this->assertTrue($oOrder->mollieIsOrderInUnfinishedState());
    }

    public function testMollieCanCancelOrderBecauseExpiredTransactionNotLoaded()
    {
        // i.e. the payment belongs to another Mollie account
        $oOrder = $this->getMockBuilder(\Mollie\Payment\extend\Application\Model\Order::class)->disableOriginalConstructor()->setMethods(['mollieGetTransaction'])->getMock();
        $oOrder->method('mollieGetTransaction')->willReturn(false);

        $this->assertFalse($oOrder->mollieCanCancelOrderBecauseExpired());
    }

    public function testMollieRecreateBasket()
    {
        $oOrderarticle = $this->getMockBuilder(OrderArticle::class)->disableOriginalConstructor()->getMock();

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->save();
        $oOrder->setOrderArticleList([$oOrderarticle]);
        $result = $oOrder->mollieRecreateBasket();

        $this->assertInstanceOf(Basket::class, $result);
    }

    public function testMollieIsEligibleForPaymentFinish()
    {
        Payment::destroyInstance();

        $aResult = ['status' => 'open'];

        $oTransactionHandler = $this->getMockBuilder(\Mollie\Payment\Application\Model\TransactionHandler\Payment::class)->disableOriginalConstructor()->getMock();
        $oTransactionHandler->method('processTransaction')->willReturn($aResult);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getTransactionHandler')->willReturn($oTransactionHandler);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);
        $oPaymentHelper->method('isMolliePaymentMethod')->willReturn(true);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = $this->getOrderMockWithOrderUser(true);
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $oOrder->oxorder__oxpaid = new Field('0000-00-00 00:00:00');
        $oOrder->oxorder__oxtransstatus = new Field('NOT_FINISHED');
        $result = $oOrder->mollieIsEligibleForPaymentFinish(true);

        $this->assertTrue($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieIsEligibleForPaymentFinishFalse()
    {
        Payment::destroyInstance();

        $aResult = ['status' => 'paid'];

        $oTransactionHandler = $this->getMockBuilder(\Mollie\Payment\Application\Model\TransactionHandler\Payment::class)->disableOriginalConstructor()->getMock();
        $oTransactionHandler->method('processTransaction')->willReturn($aResult);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getTransactionHandler')->willReturn($oTransactionHandler);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);
        $oPaymentHelper->method('isMolliePaymentMethod')->willReturn(true);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = $this->getOrderMockWithOrderUser(true);
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $oOrder->oxorder__oxpaid = new Field('0000-00-00 00:00:00');
        $oOrder->oxorder__oxtransstatus = new Field('NOT_FINISHED');
        $result = $oOrder->mollieIsEligibleForPaymentFinish(true);

        $this->assertFalse($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieIsEligibleForPaymentFinishFalseNoMollie()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxpaymenttype = new Field('oxempty');
        $result = $oOrder->mollieIsEligibleForPaymentFinish();

        $this->assertFalse($result);
    }

    public function testMollieIsEligibleForPaymentFinishFalseUserDeleted()
    {
        Payment::destroyInstance();

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->expects($this->never())->method('getMolliePaymentModel');
        $oPaymentHelper->method('isMolliePaymentMethod')->willReturn(true);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = $this->getOrderMockWithOrderUser(false);
        $oOrder->oxorder__oxpaymenttype = new Field('molliecreditcard');
        $oOrder->oxorder__oxpaid = new Field('0000-00-00 00:00:00');
        $oOrder->oxorder__oxtransstatus = new Field('NOT_FINISHED');
        $result = $oOrder->mollieIsEligibleForPaymentFinish();

        $this->assertFalse($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    /**
     * Returns an order whose user still exists or was deleted
     *
     * @param  bool $blUserExists
     * @return \Mollie\Payment\extend\Application\Model\Order
     */
    protected function getOrderMockWithOrderUser($blUserExists)
    {
        $oUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oUser->method('isLoaded')->willReturn($blUserExists);

        $oOrder = $this->getMockBuilder(\Mollie\Payment\extend\Application\Model\Order::class)->setMethods(['getOrderUser'])->getMock();
        $oOrder->method('getOrderUser')->willReturn($oUser);
        return $oOrder;
    }

    public function testMollieSendSecondChanceEmail()
    {
        $oEmail = $this->getMockBuilder(\OxidEsales\Eshop\Core\Email::class)->disableOriginalConstructor()->getMock();

        UtilsObject::setClassInstance(\OxidEsales\Eshop\Core\Email::class, $oEmail);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $result = $oOrder->mollieSendSecondChanceEmail();

        $this->assertTrue($result);
    }

    public function testMollieFinishOrder()
    {
        $oEmail = $this->getMockBuilder(Email::class)->disableOriginalConstructor()->getMock();
        $oEmail->method('sendOrderEMailToUser')->willReturn(true);

        UtilsObject::setClassInstance(Email::class, $oEmail);
        
        $oUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oUser->method('__get')->willReturn(new Field('Test'));
        $oUser->method('getUserGroups')->willReturn([]);
        
        $oOrderarticle = $this->getMockBuilder(OrderArticle::class)->disableOriginalConstructor()->getMock();

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->save();
        $oOrder->setNonPublicVar('_oUser', $oUser);
        $oOrder->setOrderArticleList([$oOrderarticle]);

        $result = $oOrder->mollieFinishOrder();

        $this->assertEquals(Order::ORDER_STATE_OK, $result);
    }

    public function testMollieReinitializePayment()
    {
        $oEmail = $this->getMockBuilder(Email::class)->disableOriginalConstructor()->getMock();
        $oEmail->method('sendOrderEMailToUser')->willReturn(true);

        UtilsObject::setClassInstance(Email::class, $oEmail);

        $oUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oUser->method('__get')->willReturn(new Field('Test'));
        $oUser->method('getUserGroups')->willReturn([]);

        UtilsObject::setClassInstance(User::class, $oUser);

        $oOrderarticle = $this->getMockBuilder(OrderArticle::class)->disableOriginalConstructor()->getMock();

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxstorno = new Field(1);
        $oOrder->oxorder__oxuserid = new Field('userId');
        $oOrder->save();
        $oOrder->load($oOrder->getId()); // like in MollieFinishPayment the order is loaded from the database
        $oOrder->setOrderArticleList([$oOrderarticle]);
        $result = $oOrder->mollieReinitializePayment();

        $this->assertEquals(Order::ORDER_STATE_OK, $result);
    }

    public function testMollieReinitializePaymentUsesOrderUser()
    {
        $aSessionVars = [];
        $oSession = $this->getMockBuilder(Session::class)->disableOriginalConstructor()->getMock();
        $oSession->method('setVariable')->willReturnCallback(function ($sName, $mValue) use (&$aSessionVars) {
            $aSessionVars[$sName] = $mValue;
        });
        $oSession->method('getVariable')->willReturnCallback(function ($sName) use (&$aSessionVars) {
            return isset($aSessionVars[$sName]) ? $aSessionVars[$sName] : null;
        });
        Registry::set(Session::class, $oSession);

        $oOrderUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oLoggedInUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();

        $oOrder = $this->getMockBuilder(\Mollie\Payment\extend\Application\Model\Order::class)
            ->setMethods(['mollieRecreateBasket', 'getOrderUser', 'finalizeOrder', 'getId'])
            ->getMock();
        $oOrder->method('mollieRecreateBasket')->willReturn($oBasket);
        $oOrder->method('getOrderUser')->willReturn($oOrderUser);
        $oOrder->method('getId')->willReturn('unitTestReinitOrder');
        // the payment is restarted with the user of the order
        $oOrder->expects($this->once())->method('finalizeOrder')->with($oBasket, $oOrderUser)->willReturn(Order::ORDER_STATE_OK);
        $oOrder->oxorder__oxstorno = new Field(0);

        $oOrder->setUser($oLoggedInUser); // a different active user

        $result = $oOrder->mollieReinitializePayment();

        $this->assertEquals(Order::ORDER_STATE_OK, $result);
        $this->assertTrue($oOrder->getMollieReinitializePaymentMode());

        // order user is set for the current request only
        $this->assertSame($oOrderUser, $oOrder->getUser());
        $this->assertArrayNotHasKey('usr', $aSessionVars);
        $this->assertEquals('unitTestReinitOrder', $aSessionVars[PaymentFinishLink::SESSION_VAR_REINIT_ORDER_ID]);

        $oOrder->setUser(null);
        Registry::set(Session::class, null);
    }

    public function testSendOrderByEmailUsesOrderBasketInReturnMode()
    {
        $oSessionBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oOrderBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();

        $oOrder = $this->getOrderMockForOrderEmail();
        $oOrder->expects($this->once())->method('mollieRecreateBasketForEmail')->willReturn($oOrderBasket);

        $result = $this->callSendOrderByEmail($oOrder, true, $oSessionBasket);

        $this->assertEquals(Order::ORDER_STATE_OK, $result);
        $this->assertSame($oOrderBasket, $oOrder->getBasket());

        UtilsObject::resetClassInstances();
    }

    public function testSendOrderByEmailUsesGivenBasketWithoutReturnMode()
    {
        $oSessionBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();

        $oOrder = $this->getOrderMockForOrderEmail();
        $oOrder->expects($this->never())->method('mollieRecreateBasketForEmail');

        $result = $this->callSendOrderByEmail($oOrder, false, $oSessionBasket);

        $this->assertEquals(Order::ORDER_STATE_OK, $result);
        $this->assertSame($oSessionBasket, $oOrder->getBasket());

        UtilsObject::resetClassInstances();
    }

    /**
     * Returns an order mock with a Mollie payment which sends the order email directly in finalizeOrder
     *
     * @return \Mollie\Payment\extend\Application\Model\Order
     */
    protected function getOrderMockForOrderEmail()
    {
        $oEmail = $this->getMockBuilder(Email::class)->disableOriginalConstructor()->getMock();
        $oEmail->method('sendOrderEMailToUser')->willReturn(true);
        UtilsObject::setClassInstance(Email::class, $oEmail);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('isOrderEmailOnWebhookNeeded')->willReturn(false);

        $oOrder = $this->getMockBuilder(\Mollie\Payment\extend\Application\Model\Order::class)
            ->setMethods(['mollieIsMolliePaymentUsed', 'mollieGetPaymentModel', 'mollieRecreateBasketForEmail', 'mollieSetOrderEmailSendDate', 'mollieHandleOrderFinished'])
            ->getMock();
        $oOrder->method('mollieIsMolliePaymentUsed')->willReturn(true);
        $oOrder->method('mollieGetPaymentModel')->willReturn($oPaymentModel);
        return $oOrder;
    }

    /**
     * Calls the protected method _sendOrderByEmail as it is called by finalizeOrder
     *
     * @param  \Mollie\Payment\extend\Application\Model\Order $oOrder
     * @param  bool                                           $blReturnMode true = customer returned from Mollie
     * @param  Basket                                         $oBasket      basket given by finalizeOrder
     * @return int
     */
    protected function callSendOrderByEmail($oOrder, $blReturnMode, $oBasket)
    {
        $oProperty = new \ReflectionProperty(\Mollie\Payment\extend\Application\Model\Order::class, 'blMollieFinalizeReturnMode');
        $oProperty->setAccessible(true);
        $oProperty->setValue($oOrder, $blReturnMode);

        $oMethod = new \ReflectionMethod(\Mollie\Payment\extend\Application\Model\Order::class, '_sendOrderByEmail');
        $oMethod->setAccessible(true);
        return $oMethod->invoke($oOrder, null, $oBasket, null);
    }

    public function testMollieLoadOrderByTransactionId()
    {
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute("REPLACE INTO oxorder (OXID, OXTRANSID) VALUE ('webhookTest', 'testTransId')");

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $result = $oOrder->mollieLoadOrderByTransactionId('testTransId');

        $this->assertTrue($result);

        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('DELETE FROM oxorder WHERE oxid = "webhookTest"');
    }

    public function testMollieGetPaymentTransactionIdPayment()
    {
        Payment::destroyInstance();

        $expected = 'tr_success';

        $oPaymentTransaction = new \stdClass();
        $oPaymentTransaction->id = $expected;

        $oApiOrder = $this->getMockBuilder(\Mollie\Api\Resources\Order::class)->disableOriginalConstructor()->getMock();
        $oApiOrder->_embedded = new \stdClass();
        $oApiOrder->_embedded->payments = [$oPaymentTransaction];

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\OrderEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willReturn($oApiOrder);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpoint')->willReturn($oApiEndpoint);
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxtransid = new Field('ord_test');
        $result = $oOrder->mollieGetPaymentTransactionId();

        $this->assertEquals($expected, $result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieGetPaymentTransactionIdPaymentFalse()
    {
        Payment::destroyInstance();

        $oApiOrder = $this->getMockBuilder(\Mollie\Api\Resources\Payment::class)->disableOriginalConstructor()->getMock();

        $oApiEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\OrderEndpoint::class)->disableOriginalConstructor()->getMock();
        $oApiEndpoint->method('get')->willReturn($oApiOrder);

        $oPaymentModel = $this->getMockBuilder(Creditcard::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getApiEndpoint')->willReturn($oApiEndpoint);
        $oPaymentModel->method('getApiEndpointByOrder')->willReturn($oApiEndpoint);

        $oPaymentHelper = $this->getMockBuilder(Payment::class)->disableOriginalConstructor()->getMock();
        $oPaymentHelper->method('getMolliePaymentModel')->willReturn($oPaymentModel);

        UtilsObject::setClassInstance(Payment::class, $oPaymentHelper);

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxtransid = new Field('ord_test');
        $result = $oOrder->mollieGetPaymentTransactionId();

        $this->assertFalse($result);

        UtilsObject::resetClassInstances();
        Payment::destroyInstance();
    }

    public function testMollieGetPaymentTransactionIdPaymentApi()
    {
        $expected = 'tr_test';

        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $oOrder->oxorder__oxtransid = new Field($expected);
        $result = $oOrder->mollieGetPaymentTransactionId();

        $this->assertEquals($expected, $result);
    }

    /**
     * @param  bool $blSeparateShippingAddress
     * @return \stdClass
     */
    protected function getExpressPayment($blSeparateShippingAddress)
    {
        $oPayment = new \stdClass();
        $oPayment->id = 'tr_express123';
        $oPayment->billingAddress = (object)[
            'givenName' => 'Max',
            'familyName' => 'Mustermann',
            'email' => 'wallet@example.com',
            'streetAndNumber' => 'Hauptstr. 1',
            'postalCode' => '12345',
            'city' => 'Berlin',
            'country' => 'DE',
        ];
        $oPayment->shippingAddress = $oPayment->billingAddress;
        if ($blSeparateShippingAddress === true) {
            $oPayment->shippingAddress = (object)[
                'givenName' => 'Erika',
                'familyName' => 'Mustermann',
                'streetAndNumber' => 'Nebenweg 3',
                'postalCode' => '54321',
                'city' => 'Hamburg',
                'country' => 'DE',
            ];
        }
        return $oPayment;
    }

    public function testMollieSetExpressPayment()
    {
        $oOrder = new \Mollie\Payment\extend\Application\Model\Order();
        $this->assertFalse($oOrder->mollieIsExpressMode());

        $oOrder->mollieSetExpressPayment($this->getExpressPayment(false));
        $this->assertTrue($oOrder->mollieIsExpressMode());
    }

    public function testSetUserExpress()
    {
        $oUser = oxNew(User::class);
        $oUser->setId('expressUser');
        $oUser->oxuser__oxusername = new Field('account@example.com');

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->mollieSetExpressPayment($this->getExpressPayment(true));
        $oOrder->_setUser($oUser);

        $this->assertEquals('expressUser', $oOrder->oxorder__oxuserid->value);
        $this->assertEquals('account@example.com', $oOrder->oxorder__oxbillemail->value);
        $this->assertEquals('Max', $oOrder->oxorder__oxbillfname->value);
        $this->assertEquals('Hauptstr.', $oOrder->oxorder__oxbillstreet->value);
        $this->assertEquals('1', $oOrder->oxorder__oxbillstreetnr->value);
        $this->assertEquals('12345', $oOrder->oxorder__oxbillzip->value);
        $this->assertEquals('a7c40f631fc920687.20179984', $oOrder->oxorder__oxbillcountryid->value);
        $this->assertEquals('Erika', $oOrder->oxorder__oxdelfname->value);
        $this->assertEquals('Nebenweg', $oOrder->oxorder__oxdelstreet->value);
        $this->assertEquals('Hamburg', $oOrder->oxorder__oxdelcity->value);
    }

    public function testSetUserExpressSameAddresses()
    {
        $oUser = oxNew(User::class);
        $oUser->setId('expressUser');
        $oUser->oxuser__oxusername = new Field('wallet@example.com');

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->mollieSetExpressPayment($this->getExpressPayment(false));
        $oOrder->_setUser($oUser);

        $this->assertEquals('Max', $oOrder->oxorder__oxbillfname->value);
        $this->assertEmpty($oOrder->oxorder__oxdelfname->value);
        $this->assertEmpty($oOrder->oxorder__oxdelstreet->value);
    }

    public function testSetUserExpressWithoutAddress()
    {
        $oPayment = $this->getExpressPayment(false);
        $oPayment->billingAddress = null;
        $oPayment->shippingAddress = null;

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->mollieSetExpressPayment($oPayment);

        $this->expectException(\Exception::class);
        $oOrder->_setUser(oxNew(User::class));
    }

    public function testExecutePaymentExpress()
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oUserPayment = $this->getMockBuilder(UserPayment::class)->disableOriginalConstructor()->getMock();

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->setId('expressTestOrder');
        $oOrder->mollieSetExpressPayment($this->getExpressPayment(false));

        $this->assertTrue($oOrder->_executePayment($oBasket, $oUserPayment));
        $this->assertEquals('tr_express123', $oOrder->oxorder__oxtransid->value);
    }

    public function testValidateOrderExpressIsSkipped()
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->expects($this->never())->method('getContents');
        $oUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();

        $oOrder = oxNew(\Mollie\Payment\extend\Application\Model\Order::class);
        $oOrder->mollieSetExpressPayment($this->getExpressPayment(false));

        $this->assertNull($oOrder->validateOrder($oBasket, $oUser));
    }

    public function testSetUserExpressPayPalWithoutBillingAddress()
    {
        $oPayment = $this->getExpressPayment(true);
        $oPayment->billingAddress = (object)['email' => 'wallet@example.com'];

        $oUser = oxNew(User::class);
        $oUser->setId('expressUser');
        $oUser->oxuser__oxusername = new Field('wallet@example.com');

        $oOrder = oxNew($this->getProxyClassName(\Mollie\Payment\extend\Application\Model\Order::class));
        $oOrder->mollieSetExpressPayment($oPayment);
        $oOrder->_setUser($oUser);

        $this->assertEquals('Erika', $oOrder->oxorder__oxbillfname->value);
        $this->assertEquals('Nebenweg', $oOrder->oxorder__oxbillstreet->value);
        $this->assertEquals('a7c40f631fc920687.20179984', $oOrder->oxorder__oxbillcountryid->value);
        $this->assertEmpty($oOrder->oxorder__oxdelfname->value);
    }
}
