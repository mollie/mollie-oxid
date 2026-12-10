<?php

namespace Mollie\Payment\Tests\Unit\Application\Model;

use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\User as UserHelper;
use Mollie\Payment\Application\Model\ExpressOrderCreator;
use Mollie\Payment\Application\Model\ExpressSession;
use Mollie\Payment\Application\Model\Payment\ApplePay;
use Mollie\Payment\Application\Model\TransactionHandler\Payment as PaymentTransactionHandler;
use OxidEsales\Eshop\Application\Model\Article;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\Order;
use OxidEsales\Eshop\Application\Model\OrderArticle;
use OxidEsales\Eshop\Application\Model\User;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\UtilsObject;
use OxidEsales\TestingLibrary\UnitTestCase;

class ExpressOrderCreatorTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $oDbMetaDataHandler = oxNew(\OxidEsales\Eshop\Core\DbMetaDataHandler::class);
        if ($oDbMetaDataHandler->tableExists(ExpressSession::$sTableName) === false) {
            DatabaseProvider::getDb()->execute(ExpressSession::getTableCreateQuery());
        }
        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        UserHelper::destroyInstance();
    }

    protected function tearDown(): void
    {
        DatabaseProvider::getDb()->execute('DELETE FROM `'.ExpressSession::$sTableName.'`');
        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        UserHelper::destroyInstance();

        parent::tearDown();
    }

    /**
     * @param  string $sStatus
     * @param  string $sUserId
     * @return ExpressSession
     */
    protected function createExpressSessionRow($sStatus, $sUserId = '')
    {
        $oExpressSession = new ExpressSession();
        $oExpressSession->setId('expresstest');
        $oExpressSession->mollieexpresssession__oxshopid = new Field(1);
        $oExpressSession->mollieexpresssession__reference = new Field('ref123');
        $oExpressSession->mollieexpresssession__oxuserid = new Field($sUserId);
        $oExpressSession->mollieexpresssession__source = new Field(ExpressSession::SOURCE_BASKET);
        $oExpressSession->mollieexpresssession__status = new Field($sStatus);
        $oExpressSession->mollieexpresssession__errormessage = new Field('');
        $oExpressSession->setSnapshot(['articles' => [['id' => 'art1', 'amount' => 1]]]);
        $oExpressSession->save();

        $oExpressSession = new ExpressSession();
        $oExpressSession->load('expresstest');
        return $oExpressSession;
    }

    /**
     * @param  bool $blPaid
     * @return \Mollie\Api\Resources\Payment
     */
    protected function getMolliePayment($blPaid = true)
    {
        $oPayment = $this->getMockBuilder(\Mollie\Api\Resources\Payment::class)->disableOriginalConstructor()->setMethods(['isPaid', 'isAuthorized'])->getMock();
        $oPayment->method('isPaid')->willReturn($blPaid);
        $oPayment->method('isAuthorized')->willReturn(false);
        $oPayment->id = 'tr_test123';
        $oPayment->method = 'creditcard';
        $oPayment->amount = (object)['value' => '10.00', 'currency' => 'EUR'];
        $oPayment->metadata = (object)['express_ref' => 'ref123', 'store_id' => 1];
        $oPayment->billingAddress = (object)[
            'givenName' => 'Max',
            'familyName' => 'Mustermann',
            'email' => 'max@example.com',
            'streetAndNumber' => 'Hauptstr. 1',
            'postalCode' => '12345',
            'city' => 'Berlin',
            'country' => 'DE',
        ];
        $oPayment->lines = [
            (object)['type' => 'physical', 'sku' => 'ART1'],
            (object)['type' => 'shipping_fee', 'reference' => 'oxidstandard'],
        ];
        return $oPayment;
    }

    /**
     * @param  array $aPaymentIds payment ids allowed for the delivery set and the user
     * @return void
     */
    protected function mockPaymentList($aPaymentIds)
    {
        $aPayments = [];
        foreach ($aPaymentIds as $sPaymentId) {
            $aPayments[$sPaymentId] = new \stdClass();
        }
        $oPaymentList = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\PaymentList::class)->disableOriginalConstructor()->setMethods(['getPaymentList'])->getMock();
        $oPaymentList->method('getPaymentList')->willReturn($aPayments);
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\PaymentList::class, $oPaymentList);
    }

    /**
     * @return Basket
     */
    protected function getOrderBasket()
    {
        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->method('getPrice')->willReturn(new \OxidEsales\Eshop\Core\Price(10.00));
        return $oBasket;
    }

    public function testCreateOrderCompletedSessionReturnsExistingOrder()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_COMPLETED);
        $oExpressSession->mollieexpresssession__mollietransid = new Field('tr_test123');
        $oExpressSession->mollieexpresssession__oxorderid = new Field('order123');

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['load'])->getMock();
        $oOrder->expects($this->once())->method('load')->with('order123')->willReturn(true);
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->expects($this->never())->method('finalizeOrder');

        $this->assertSame($oOrder, $oCreator->createOrder($oExpressSession, $this->getMolliePayment()));
    }

    public function testCreateOrderSessionPaidWithOtherPayment()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_COMPLETED);
        $oExpressSession->mollieexpresssession__mollietransid = new Field('tr_other');
        $oExpressSession->mollieexpresssession__oxorderid = new Field('order123');

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['load'])->getMock();
        $oOrder->expects($this->never())->method('load'); // the order of the other payment is not returned
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->expects($this->never())->method('finalizeOrder');

        $this->assertFalse($oCreator->createOrder($oExpressSession, $this->getMolliePayment()));
    }

    public function testCreateOrderAlreadyProcessing()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_PROCESSING);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->expects($this->never())->method('finalizeOrder');

        $this->assertFalse($oCreator->createOrder($oExpressSession, $this->getMolliePayment()));
    }

    public function testCreateOrderSuccess()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['getId'])->getMock();
        $oOrder->method('getId')->willReturn('order123');

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->expects($this->once())->method('finalizeOrder')->willReturn($oOrder);

        $this->assertSame($oOrder, $oCreator->createOrder($oExpressSession, $this->getMolliePayment()));

        $oExpressSession = new ExpressSession();
        $oExpressSession->load('expresstest');
        $this->assertEquals(ExpressSession::STATUS_COMPLETED, $oExpressSession->getStatus());
        $this->assertEquals('tr_test123', $oExpressSession->mollieexpresssession__mollietransid->value);
        $this->assertEquals('order123', $oExpressSession->mollieexpresssession__oxorderid->value);
    }

    public function testCreateOrderFailure()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->method('finalizeOrder')->willThrowException(new \Exception('Payment has no address'));

        $this->assertFalse($oCreator->createOrder($oExpressSession, $this->getMolliePayment()));

        $oExpressSession = new ExpressSession();
        $oExpressSession->load('expresstest');
        $this->assertEquals(ExpressSession::STATUS_FAILED, $oExpressSession->getStatus());
        $this->assertStringContainsString('tr_test123', $oExpressSession->mollieexpresssession__errormessage->value);
        $this->assertStringContainsString('Payment has no address', $oExpressSession->mollieexpresssession__errormessage->value);
    }

    public function testCreateOrderError()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->method('finalizeOrder')->willThrowException(new \TypeError('Argument must be of type string'));

        $this->assertFalse($oCreator->createOrder($oExpressSession, $this->getMolliePayment()));

        $oExpressSession = new ExpressSession();
        $oExpressSession->load('expresstest');
        $this->assertEquals(ExpressSession::STATUS_FAILED, $oExpressSession->getStatus());
        $this->assertEquals('tr_test123', $oExpressSession->mollieexpresssession__mollietransid->value);
        $this->assertStringContainsString('Argument must be of type string', $oExpressSession->mollieexpresssession__errormessage->value);
    }

    public function testCreateOrderErrorAfterOrderWasSaved()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieLoadOrderByTransactionId', 'mollieSetFolder', 'getId'])->getMock();
        $oOrder->expects($this->once())->method('mollieLoadOrderByTransactionId')->with('tr_test123')->willReturn(true);
        $oOrder->expects($this->once())->method('mollieSetFolder')->with('ORDERFOLDER_PROBLEMS');
        $oOrder->method('getId')->willReturn('order123');
        $oOrder->oxorder__oxordernr = new Field(4711);
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->method('finalizeOrder')->willThrowException(new \Exception('Mail could not be sent'));

        $this->assertSame($oOrder, $oCreator->createOrder($oExpressSession, $this->getMolliePayment()));

        $oExpressSession = new ExpressSession();
        $oExpressSession->load('expresstest');
        $this->assertEquals(ExpressSession::STATUS_COMPLETED, $oExpressSession->getStatus());
        $this->assertEquals('order123', $oExpressSession->mollieexpresssession__oxorderid->value);
    }

    public function testCreateOrderSetsCreatingOrderOnlyDuringFinalizeOrder()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $blCreatingOrder = null;
        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['finalizeOrder'])->getMock();
        $oCreator->method('finalizeOrder')->willReturnCallback(function () use (&$blCreatingOrder) {
            $blCreatingOrder = ExpressOrderCreator::isCreatingOrder();
            throw new \Exception('Payment has no address');
        });

        $this->assertFalse(ExpressOrderCreator::isCreatingOrder());
        $oCreator->createOrder($oExpressSession, $this->getMolliePayment());
        $this->assertTrue($blCreatingOrder);
        $this->assertFalse(ExpressOrderCreator::isCreatingOrder());
    }

    public function testHandleWebhookPaymentUnknownSession()
    {
        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['createOrder'])->getMock();
        $oCreator->expects($this->never())->method('createOrder');

        $this->assertTrue($oCreator->handleWebhookPayment($this->getMolliePayment()));
    }

    public function testHandleWebhookPaymentNotPaid()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['createOrder'])->getMock();
        $oCreator->expects($this->never())->method('createOrder');

        $this->assertTrue($oCreator->handleWebhookPayment($this->getMolliePayment(false)));
    }

    public function testHandleWebhookPaymentOrderCreated()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieIsPaid'])->getMock();
        $oOrder->method('mollieIsPaid')->willReturn(true);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['createOrder'])->getMock();
        $oCreator->expects($this->once())->method('createOrder')->willReturn($oOrder);

        $this->assertTrue($oCreator->handleWebhookPayment($this->getMolliePayment()));
    }

    public function testHandleWebhookPaymentOrderNotMarkedAsPaid()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieIsPaid'])->getMock();
        $oOrder->method('mollieIsPaid')->willReturn(false);

        $oCreator = $this->getMockBuilder(ExpressOrderCreator::class)->setMethods(['createOrder'])->getMock();
        $oCreator->expects($this->once())->method('createOrder')->willReturn($oOrder);

        // Mollie has to send the webhook again, the order is marked as paid then like any other existing order
        $this->assertFalse($oCreator->handleWebhookPayment($this->getMolliePayment()));
    }

    public function testHandleWebhookPaymentProcessingElsewhere()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_PROCESSING);

        $this->assertFalse((new ExpressOrderCreator())->handleWebhookPayment($this->getMolliePayment()));
    }

    public function testHandleWebhookPaymentFailedBefore()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_FAILED);

        $this->assertTrue((new ExpressOrderCreator())->handleWebhookPayment($this->getMolliePayment()));
    }

    public function testHandleWebhookPaymentSessionPaidWithOtherPayment()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);
        $oExpressSession->setCompleted('tr_other', 'order123');

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['load'])->getMock();
        $oOrder->expects($this->never())->method('load');
        UtilsObject::setClassInstance(Order::class, $oOrder);

        // No order for this payment, Mollie does not have to send the webhook again
        $this->assertTrue((new ExpressOrderCreator())->handleWebhookPayment($this->getMolliePayment()));
    }

    public function testFinalizeOrderGuest()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);
        $oMolliePayment = $this->getMolliePayment();

        $oBasketUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock();
        $oBasket = $this->getOrderBasket();
        $this->mockPaymentList(['mollieapplepay', 'molliepaypal']);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment', 'getShippingUser', 'createBasketFromSnapshot'])->getMock();
        $oExpress->expects($this->once())->method('setShopContext');
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn('mollieapplepay');
        $oExpress->expects($this->once())->method('getShippingUser')->with($oExpressSession, $this->anything(), $this->callback(function ($aAddress) {
            return $aAddress['postalCode'] === '12345' && $aAddress['city'] === 'Berlin';
        }))->willReturn($oBasketUser);
        $oExpress->expects($this->once())->method('createBasketFromSnapshot')
            ->with($oExpressSession, $oBasketUser, 'mollieapplepay', 'oxidstandard')
            ->willReturn($oBasket);
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oOrderUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->setMethods(['onOrderExecute'])->getMock();
        $oOrderUser->expects($this->once())->method('onOrderExecute')->with($oBasket, Order::ORDER_STATE_OK);

        $oUserHelper = $this->getMockBuilder(UserHelper::class)->disableOriginalConstructor()->setMethods(['getExpressOrderUser'])->getMock();
        $oUserHelper->expects($this->once())->method('getExpressOrderUser')->with($oMolliePayment->billingAddress)->willReturn($oOrderUser);
        UtilsObject::setClassInstance(UserHelper::class, $oUserHelper);

        $oTransactionHandler = $this->getMockBuilder(PaymentTransactionHandler::class)->disableOriginalConstructor()->getMock();
        $oTransactionHandler->expects($this->once())->method('processTransaction')->with($this->anything(), 'webhook');

        $oPaymentModel = $this->getMockBuilder(ApplePay::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getTransactionHandler')->willReturn($oTransactionHandler);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieSetExpressPayment', 'finalizeOrder', 'mollieGetPaymentModel', 'getId', 'mollieSetFolder', 'getOrderArticles'])->getMock();
        $oOrder->expects($this->never())->method('mollieSetFolder'); // no problems folder
        $oOrder->expects($this->once())->method('mollieSetExpressPayment')->with($oMolliePayment);
        $oOrder->expects($this->once())->method('finalizeOrder')->with($oBasket, $oOrderUser)->willReturn(Order::ORDER_STATE_OK);
        $oOrder->method('mollieGetPaymentModel')->willReturn($oPaymentModel);
        $oOrder->method('getId')->willReturn('order123');
        $oOrder->method('getOrderArticles')->willReturn([]);
        $oOrder->oxorder__oxtotalordersum = new Field(10.00);
        $oOrder->oxorder__oxordernr = new Field(4711);
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $result = (new ExpressOrderCreator())->createOrder($oExpressSession, $oMolliePayment);

        $this->assertSame($oOrder, $result);
        $this->assertEquals('mollieapplepay', \OxidEsales\Eshop\Core\Registry::getSession()->getVariable('paymentid'));
        $this->assertNotEmpty(\OxidEsales\Eshop\Core\Registry::getSession()->getVariable('sess_challenge'));
    }

    /**
     * @param  float $dOrderTotal
     * @param  array $aAllowedPaymentIds
     * @param  bool  $blMarkAsPaid
     * @return void
     */
    protected function runFinalizeOrderProblem($dOrderTotal, $aAllowedPaymentIds, $blMarkAsPaid)
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);
        $oMolliePayment = $this->getMolliePayment();
        $this->mockPaymentList($aAllowedPaymentIds);

        $oBasket = $this->getOrderBasket();
        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment', 'getShippingUser', 'createBasketFromSnapshot'])->getMock();
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn('mollieapplepay');
        $oExpress->method('getShippingUser')->willReturn($this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock());
        $oExpress->method('createBasketFromSnapshot')->willReturn($oBasket);
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oOrderUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->setMethods(['onOrderExecute'])->getMock();
        $oUserHelper = $this->getMockBuilder(UserHelper::class)->disableOriginalConstructor()->setMethods(['getExpressOrderUser'])->getMock();
        $oUserHelper->method('getExpressOrderUser')->willReturn($oOrderUser);
        UtilsObject::setClassInstance(UserHelper::class, $oUserHelper);

        $oTransactionHandler = $this->getMockBuilder(PaymentTransactionHandler::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel = $this->getMockBuilder(ApplePay::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getTransactionHandler')->willReturn($oTransactionHandler);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()
            ->setMethods(['mollieSetExpressPayment', 'finalizeOrder', 'mollieGetPaymentModel', 'getId', 'mollieIsPaid', 'mollieMarkAsPaid', 'mollieSetFolder', 'getOrderArticles'])
            ->getMock();
        $oOrder->method('finalizeOrder')->willReturn(Order::ORDER_STATE_OK);
        $oOrder->method('mollieGetPaymentModel')->willReturn($oPaymentModel);
        $oOrder->method('getId')->willReturn('order123');
        $oOrder->method('getOrderArticles')->willReturn([]);
        $oOrder->method('mollieIsPaid')->willReturn(false);
        $oOrder->expects($blMarkAsPaid ? $this->once() : $this->never())->method('mollieMarkAsPaid');
        $oOrder->expects($this->once())->method('mollieSetFolder')->with('ORDERFOLDER_PROBLEMS');
        $oOrder->oxorder__oxtotalordersum = new Field($dOrderTotal);
        $oOrder->oxorder__oxordernr = new Field(4711);
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $this->assertSame($oOrder, (new ExpressOrderCreator())->createOrder($oExpressSession, $oMolliePayment));
    }

    public function testFinalizeOrderAmountDiffers()
    {
        $this->runFinalizeOrderProblem(9.50, ['mollieapplepay'], true); // i.e. other user group prices than for the session amount
    }

    public function testFinalizeOrderPaymentNotAllowedForDeliverySet()
    {
        $this->runFinalizeOrderProblem(10.00, ['molliepaypal'], false);
    }

    /**
     * @param  string $sSessionUserId user of the express session (logged in when the session was created)
     * @param  string $sPassword      password of the order user
     * @param  bool   $blGroupsChanged
     * @return void
     */
    protected function runFinalizeOrderUserGroups($sSessionUserId, $sPassword, $blGroupsChanged)
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, $sSessionUserId);
        $this->mockPaymentList(['mollieapplepay']);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment', 'getShippingUser', 'createBasketFromSnapshot'])->getMock();
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn('mollieapplepay');
        $oExpress->method('getShippingUser')->willReturn($this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock());
        $oExpress->method('createBasketFromSnapshot')->willReturn($this->getOrderBasket());
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oOrderUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->setMethods(['onOrderExecute', 'getId', 'load'])->getMock();
        $oOrderUser->method('getId')->willReturn('account1');
        $oOrderUser->method('load')->willReturn(true);
        $oOrderUser->oxuser__oxpassword = new Field($sPassword);
        $oOrderUser->oxuser__oxusername = new Field('max@example.com');
        $oOrderUser->expects($blGroupsChanged ? $this->once() : $this->never())->method('onOrderExecute');
        UtilsObject::setClassInstance(User::class, $oOrderUser);

        $oUserHelper = $this->getMockBuilder(UserHelper::class)->disableOriginalConstructor()->setMethods(['getExpressOrderUser'])->getMock();
        $oUserHelper->method('getExpressOrderUser')->willReturn($oOrderUser);
        UtilsObject::setClassInstance(UserHelper::class, $oUserHelper);

        $oTransactionHandler = $this->getMockBuilder(PaymentTransactionHandler::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel = $this->getMockBuilder(ApplePay::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getTransactionHandler')->willReturn($oTransactionHandler);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieSetExpressPayment', 'finalizeOrder', 'mollieGetPaymentModel', 'getId', 'mollieSetFolder', 'getOrderArticles'])->getMock();
        $oOrder->method('finalizeOrder')->willReturn(Order::ORDER_STATE_OK);
        $oOrder->method('mollieGetPaymentModel')->willReturn($oPaymentModel);
        $oOrder->method('getId')->willReturn('order123');
        $oOrder->method('getOrderArticles')->willReturn([]);
        $oOrder->oxorder__oxtotalordersum = new Field(10.00);
        $oOrder->oxorder__oxordernr = new Field(4711);
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $this->assertSame($oOrder, (new ExpressOrderCreator())->createOrder($oExpressSession, $this->getMolliePayment()));
    }

    public function testFinalizeOrderAccountFoundByEmailKeepsUserGroups()
    {
        $this->runFinalizeOrderUserGroups('', 'passwordhash', false);
    }

    public function testFinalizeOrderGuestAccountFoundByEmailChangesUserGroups()
    {
        $this->runFinalizeOrderUserGroups('', '', true);
    }

    public function testFinalizeOrderLoggedInCustomerChangesUserGroups()
    {
        $this->runFinalizeOrderUserGroups('account1', 'passwordhash', true);
    }

    /**
     * @param  bool $blReservations       basket reservations of the shop
     * @param  bool $blAllowNegativeStock
     * @param  bool $blExpectedNegative   expected parameter of Article::reduceStock
     * @param  string $sSource
     * @return void
     */
    protected function runFinalizeOrderStock($blReservations, $blAllowNegativeStock, $blExpectedNegative, $sSource = ExpressSession::SOURCE_BASKET)
    {
        $this->setConfigParam('blUseStock', true);
        $this->setConfigParam('blPsBasketReservationEnabled', $blReservations);
        $this->setConfigParam('blAllowNegativeStock', $blAllowNegativeStock);

        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);
        $oExpressSession->mollieexpresssession__source = new Field($sSource);
        $this->mockPaymentList(['mollieapplepay']);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment', 'getShippingUser', 'createBasketFromSnapshot'])->getMock();
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn('mollieapplepay');
        $oExpress->method('getShippingUser')->willReturn($this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock());
        $oExpress->method('createBasketFromSnapshot')->willReturn($this->getOrderBasket());
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oOrderUser = $this->getMockBuilder(User::class)->disableOriginalConstructor()->setMethods(['onOrderExecute'])->getMock();
        $oUserHelper = $this->getMockBuilder(UserHelper::class)->disableOriginalConstructor()->setMethods(['getExpressOrderUser'])->getMock();
        $oUserHelper->method('getExpressOrderUser')->willReturn($oOrderUser);
        UtilsObject::setClassInstance(UserHelper::class, $oUserHelper);

        $oTransactionHandler = $this->getMockBuilder(PaymentTransactionHandler::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel = $this->getMockBuilder(ApplePay::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getTransactionHandler')->willReturn($oTransactionHandler);

        $oOrderArticle = oxNew(OrderArticle::class);
        $oOrderArticle->oxorderarticles__oxartid = new Field('art1');
        $oOrderArticle->oxorderarticles__oxamount = new Field(2);

        $mUseStockInFinalizeOrder = null;
        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieSetExpressPayment', 'finalizeOrder', 'mollieGetPaymentModel', 'getId', 'mollieSetFolder', 'getOrderArticles'])->getMock();
        $oOrder->method('finalizeOrder')->willReturnCallback(function () use (&$mUseStockInFinalizeOrder) {
            $mUseStockInFinalizeOrder = Registry::getConfig()->getConfigParam('blUseStock');
            return Order::ORDER_STATE_OK;
        });
        $oOrder->method('mollieGetPaymentModel')->willReturn($oPaymentModel);
        $oOrder->method('getId')->willReturn('order123');
        $oOrder->method('getOrderArticles')->willReturn([$oOrderArticle]);
        $oOrder->oxorder__oxtotalordersum = new Field(10.00);
        $oOrder->oxorder__oxordernr = new Field(4711);
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $oArticle = $this->getMockBuilder(Article::class)->disableOriginalConstructor()->setMethods(['load', 'reduceStock'])->getMock();
        $oArticle->expects($this->once())->method('load')->with('art1')->willReturn(true);
        $oArticle->expects($this->once())->method('reduceStock')->with(2, $blExpectedNegative);
        UtilsObject::setClassInstance(Article::class, $oArticle);

        $this->assertSame($oOrder, (new ExpressOrderCreator())->createOrder($oExpressSession, $this->getMolliePayment()));
        $this->assertFalse($mUseStockInFinalizeOrder); // Oxid neither checks nor reduces the stock in finalizeOrder
        $this->assertTrue(Registry::getConfig()->getConfigParam('blUseStock'));
    }

    public function testFinalizeOrderReducesStock()
    {
        $this->runFinalizeOrderStock(false, false, false);
    }

    public function testFinalizeOrderReducesStockWithNegativeStockAllowed()
    {
        $this->runFinalizeOrderStock(false, true, true);
    }

    public function testFinalizeOrderReducesStockBelowZeroWithBasketReservations()
    {
        // The reservation of the customer is given back to the stock on the thankyou page or after the timeout
        $this->runFinalizeOrderStock(true, false, true);
    }

    public function testFinalizeOrderReducesStockFromDetailsPageWithBasketReservations()
    {
        // The article of the details page is not in the basket, so it was not reserved
        $this->runFinalizeOrderStock(true, false, false, ExpressSession::SOURCE_DETAILS);
    }

    public function testFinalizeOrderReducesStockFromDetailsPageWithNegativeStockAllowed()
    {
        $this->runFinalizeOrderStock(true, true, true, ExpressSession::SOURCE_DETAILS);
    }

    public function testFinalizeOrderWithoutStockUsage()
    {
        $this->setConfigParam('blUseStock', false);
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);
        $this->mockPaymentList(['mollieapplepay']);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment', 'getShippingUser', 'createBasketFromSnapshot'])->getMock();
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn('mollieapplepay');
        $oExpress->method('getShippingUser')->willReturn($this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock());
        $oExpress->method('createBasketFromSnapshot')->willReturn($this->getOrderBasket());
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oUserHelper = $this->getMockBuilder(UserHelper::class)->disableOriginalConstructor()->setMethods(['getExpressOrderUser'])->getMock();
        $oUserHelper->method('getExpressOrderUser')->willReturn($this->getMockBuilder(User::class)->disableOriginalConstructor()->setMethods(['onOrderExecute'])->getMock());
        UtilsObject::setClassInstance(UserHelper::class, $oUserHelper);

        $oPaymentModel = $this->getMockBuilder(ApplePay::class)->disableOriginalConstructor()->getMock();
        $oPaymentModel->method('getTransactionHandler')->willReturn($this->getMockBuilder(PaymentTransactionHandler::class)->disableOriginalConstructor()->getMock());

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieSetExpressPayment', 'finalizeOrder', 'mollieGetPaymentModel', 'getId', 'mollieSetFolder', 'getOrderArticles'])->getMock();
        $oOrder->method('finalizeOrder')->willReturn(Order::ORDER_STATE_OK);
        $oOrder->method('mollieGetPaymentModel')->willReturn($oPaymentModel);
        $oOrder->method('getId')->willReturn('order123');
        $oOrder->expects($this->never())->method('getOrderArticles'); // no stock to reduce
        $oOrder->oxorder__oxtotalordersum = new Field(10.00);
        $oOrder->oxorder__oxordernr = new Field(4711);
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $this->assertSame($oOrder, (new ExpressOrderCreator())->createOrder($oExpressSession, $this->getMolliePayment()));
        $this->assertFalse(Registry::getConfig()->getConfigParam('blUseStock'));
    }

    public function testFinalizeOrderStateError()
    {
        $this->setConfigParam('blUseStock', true);
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'oxdefaultadmin');

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment', 'getShippingUser', 'createBasketFromSnapshot'])->getMock();
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn('mollieapplepay');
        $oExpress->method('getShippingUser')->willReturn($this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock());
        $oExpress->method('createBasketFromSnapshot')->willReturn($this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock());
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieSetExpressPayment', 'finalizeOrder', 'getOrderArticles'])->getMock();
        $oOrder->method('finalizeOrder')->willReturn(Order::ORDER_STATE_INVALIDDELIVERY);
        $oOrder->expects($this->never())->method('getOrderArticles'); // no order, no stock to reduce
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $this->assertFalse((new ExpressOrderCreator())->createOrder($oExpressSession, $this->getMolliePayment()));

        $oExpressSession->load('expresstest');
        $this->assertEquals(ExpressSession::STATUS_FAILED, $oExpressSession->getStatus());
        $this->assertStringContainsString('finalizeOrder returned state', $oExpressSession->mollieexpresssession__errormessage->value);
        $this->assertTrue(Registry::getConfig()->getConfigParam('blUseStock'));
    }

    public function testFinalizeOrderExceptionRestoresStockUsage()
    {
        $this->setConfigParam('blUseStock', true);
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'oxdefaultadmin');

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment', 'getShippingUser', 'createBasketFromSnapshot'])->getMock();
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn('mollieapplepay');
        $oExpress->method('getShippingUser')->willReturn($this->getMockBuilder(User::class)->disableOriginalConstructor()->getMock());
        $oExpress->method('createBasketFromSnapshot')->willReturn($this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock());
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $oOrder = $this->getMockBuilder(Order::class)->disableOriginalConstructor()->setMethods(['mollieSetExpressPayment', 'finalizeOrder'])->getMock();
        $oOrder->method('finalizeOrder')->willThrowException(new \Exception('Article not found'));
        UtilsObject::setClassInstance(Order::class, $oOrder);

        $this->assertFalse((new ExpressOrderCreator())->createOrder($oExpressSession, $this->getMolliePayment()));
        $this->assertTrue(Registry::getConfig()->getConfigParam('blUseStock'));
    }

    public function testFinalizeOrderUnknownWallet()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);

        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getPaymentIdForMolliePayment'])->getMock();
        $oExpress->method('getPaymentIdForMolliePayment')->willReturn(false);
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $this->assertFalse((new ExpressOrderCreator())->createOrder($oExpressSession, $this->getMolliePayment()));

        $oExpressSession->load('expresstest');
        $this->assertStringContainsString('No active express payment method', $oExpressSession->mollieexpresssession__errormessage->value);
    }

    public function testGetOrderUserLoggedInUser()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'oxdefaultadmin');

        $oCreator = oxNew($this->getProxyClassName(ExpressOrderCreator::class));
        $oUser = $oCreator->getOrderUser($oExpressSession, $this->getMolliePayment());

        $this->assertEquals('oxdefaultadmin', $oUser->getId());
    }

    public function testGetOrderUserWithoutEmail()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);
        $oMolliePayment = $this->getMolliePayment();
        $oMolliePayment->billingAddress = null;

        $oCreator = oxNew($this->getProxyClassName(ExpressOrderCreator::class));

        $this->expectException(\Exception::class);
        $oCreator->getOrderUser($oExpressSession, $oMolliePayment);
    }

    public function testGetBasketUserWithoutAddressUsesSessionUser()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'oxdefaultadmin');
        $oMolliePayment = $this->getMolliePayment();
        $oMolliePayment->billingAddress = null;

        $oCreator = oxNew($this->getProxyClassName(ExpressOrderCreator::class));
        $oUser = $oCreator->getBasketUser($oExpressSession, $oMolliePayment);

        $this->assertEquals('oxdefaultadmin', $oUser->getId());
    }

    public function testGetBasketUserWithoutAddressAndUser()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN);
        $oMolliePayment = $this->getMolliePayment();
        $oMolliePayment->billingAddress = null;

        $oCreator = oxNew($this->getProxyClassName(ExpressOrderCreator::class));

        $this->expectException(\Exception::class);
        $oCreator->getBasketUser($oExpressSession, $oMolliePayment);
    }

    public function testGetShippingSetId()
    {
        $oCreator = oxNew($this->getProxyClassName(ExpressOrderCreator::class));
        $oMolliePayment = $this->getMolliePayment();

        $this->assertEquals('oxidstandard', $oCreator->getShippingSetId($oMolliePayment));

        $oMolliePayment->lines = [(object)['type' => 'shipping_fee', 'sku' => 'deliveryset1']];
        $this->assertNull($oCreator->getShippingSetId($oMolliePayment)); // only the reference of the shipping option is used

        $oMolliePayment->lines = [(object)['type' => 'physical', 'sku' => 'ART1']];
        $this->assertNull($oCreator->getShippingSetId($oMolliePayment));

        $oMolliePayment->lines = null;
        $this->assertNull($oCreator->getShippingSetId($oMolliePayment));
    }
}
