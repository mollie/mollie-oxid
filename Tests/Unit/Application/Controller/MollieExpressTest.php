<?php

namespace Mollie\Payment\Tests\Unit\Application\Controller;

use Mollie\Payment\Application\Controller\MollieExpress;
use Mollie\Payment\Application\Helper\Express;
use Mollie\Payment\Application\Helper\Payment as PaymentHelper;
use Mollie\Payment\Application\Model\ExpressSession;
use Mollie\Payment\Application\Model\Request\ExpressSession as ExpressSessionRequest;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Exception\OutOfStockException;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\Request;
use OxidEsales\Eshop\Core\Session;
use OxidEsales\Eshop\Core\Utils;
use OxidEsales\Eshop\Core\UtilsObject;
use OxidEsales\TestingLibrary\UnitTestCase;

class MollieExpressTest extends UnitTestCase
{
    /**
     * @var string|null
     */
    protected $sOutput = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->createExpressSessionTable();
        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        PaymentHelper::destroyInstance();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->sOutput = null;

        $oUtils = $this->getMockBuilder(Utils::class)->disableOriginalConstructor()->setMethods(['showMessageAndExit', 'setHeader'])->getMock();
        $oUtils->method('showMessageAndExit')->willReturnCallback(function ($sMessage) {
            $this->sOutput = $sMessage;
            return null;
        });
        Registry::set(Utils::class, $oUtils);
    }

    protected function tearDown(): void
    {
        DatabaseProvider::getDb()->execute('DELETE FROM `'.ExpressSession::$sTableName.'`');
        Registry::getSession()->deleteVariable(MollieExpress::SESSION_CACHE_VARIABLE);
        Registry::getSession()->deleteVariable(MollieExpress::NEW_SESSIONS_VARIABLE);
        UtilsObject::resetClassInstances();
        Express::destroyInstance();
        PaymentHelper::destroyInstance();
        unset($_SERVER['REQUEST_METHOD']);

        parent::tearDown();
    }

    /**
     * The table is not part of the test database dump, the database restorer removes it after each test
     *
     * @return void
     */
    protected function createExpressSessionTable()
    {
        $oDbMetaDataHandler = oxNew(\OxidEsales\Eshop\Core\DbMetaDataHandler::class);
        if ($oDbMetaDataHandler->tableExists(ExpressSession::$sTableName) === false) {
            DatabaseProvider::getDb()->execute(ExpressSession::getTableCreateQuery());
        }
    }

    /**
     * @return array
     */
    protected function getResponse()
    {
        return json_decode($this->sOutput, true);
    }

    /**
     * @param  string $sPage
     * @return void
     */
    protected function setRequestPage($sPage)
    {
        $this->setRequestParams(['page' => $sPage]);
    }

    /**
     * @param  array $aParams
     * @return void
     */
    protected function setRequestParams($aParams)
    {
        $oRequest = $this->getMockBuilder(Request::class)->disableOriginalConstructor()->getMock();
        $oRequest->method('getRequestEscapedParameter')->willReturnCallback(function ($sName) use ($aParams) {
            return isset($aParams[$sName]) ? $aParams[$sName] : null;
        });
        Registry::set(Request::class, $oRequest);
    }

    /**
     * @param  string $sStatus
     * @param  string $sSessionHash
     * @return ExpressSession
     */
    protected function createExpressSessionRow($sStatus, $sSessionHash)
    {
        $oExpressSession = new ExpressSession();
        $oExpressSession->setId('expresstest');
        $oExpressSession->mollieexpresssession__oxshopid = new \OxidEsales\Eshop\Core\Field(1);
        $oExpressSession->mollieexpresssession__reference = new \OxidEsales\Eshop\Core\Field($oExpressSession->generateReference());
        $oExpressSession->mollieexpresssession__oxsessionhash = new \OxidEsales\Eshop\Core\Field($sSessionHash);
        $oExpressSession->mollieexpresssession__source = new \OxidEsales\Eshop\Core\Field(ExpressSession::SOURCE_DETAILS);
        $oExpressSession->mollieexpresssession__status = new \OxidEsales\Eshop\Core\Field($sStatus);
        $oExpressSession->mollieexpresssession__errormessage = new \OxidEsales\Eshop\Core\Field('');
        $oExpressSession->setSnapshot(['articles' => [['id' => 'art1', 'amount' => 1]]]);
        $oExpressSession->save();
        return $oExpressSession;
    }

    /**
     * @param  string $sErrorMessage
     * @return void
     */
    protected function mockSnapshotValidation($sErrorMessage)
    {
        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['getSnapshotErrorMessage'])->getMock();
        $oExpress->method('getSnapshotErrorMessage')->willReturn($sErrorMessage);
        UtilsObject::setClassInstance(Express::class, $oExpress);
    }

    /**
     * @return MollieExpress
     */
    protected function getValidRequestController()
    {
        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['isValidAjaxRequest'])->getMock();
        $oController->method('isValidAjaxRequest')->willReturn(true);
        return $oController;
    }

    /**
     * @param  array  $aWallets
     * @param  string $sOrderErrorMessage
     * @return Express
     */
    protected function getExpressHelper($aWallets, $sOrderErrorMessage = '')
    {
        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['isExpressActiveForPage', 'getOrderErrorMessage', 'getExpressAmount', 'getAvailableWallets', 'createSnapshot', 'createGuestBasket'])->getMock();
        $oExpress->method('isExpressActiveForPage')->willReturn(true);
        $oExpress->method('getOrderErrorMessage')->willReturn($sOrderErrorMessage);
        $oExpress->method('getExpressAmount')->willReturn(10.00);
        $oExpress->method('getAvailableWallets')->willReturn($aWallets);
        $oExpress->method('createSnapshot')->willReturn(['articles' => [['id' => 'art1', 'amount' => 1]]]);
        $oExpress->method('createGuestBasket')->willReturn($this->getBasketMock());
        UtilsObject::setClassInstance(Express::class, $oExpress);
        return $oExpress;
    }

    /**
     * @return Basket
     */
    protected function getBasketMock()
    {
        $oCurrency = new \stdClass();
        $oCurrency->name = 'EUR';

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->getMock();
        $oBasket->method('getProductsCount')->willReturn(1);
        $oBasket->method('getBasketCurrency')->willReturn($oCurrency);
        return $oBasket;
    }

    /**
     * @param  \OxidEsales\Eshop\Application\Model\User|false $oUser
     * @return MollieExpress
     */
    protected function getController($oUser = false)
    {
        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getExpressBasket', 'getUser', 'isValidAjaxRequest'])->getMock();
        $oController->method('getExpressBasket')->willReturn($this->getBasketMock());
        $oController->method('getUser')->willReturn($oUser);
        $oController->method('isValidAjaxRequest')->willReturn(true);
        return $oController;
    }

    /**
     * @param  \PHPUnit\Framework\MockObject\Rule\InvocationOrder $oExpectedCalls
     * @return void
     */
    protected function mockSessionRequest($oExpectedCalls)
    {
        $oMollieSession = new \stdClass();
        $oMollieSession->id = 'sess_test';
        $oMollieSession->clientAccessToken = 'token123';

        $oRequest = $this->getMockBuilder(ExpressSessionRequest::class)->disableOriginalConstructor()->getMock();
        $oRequest->expects($oExpectedCalls)->method('createSession')->willReturn($oMollieSession);
        UtilsObject::setClassInstance(ExpressSessionRequest::class, $oRequest);
    }

    public function testCreateSessionInvalidRequest()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->setRequestPage(Express::PAGE_BASKET);

        $oController = new MollieExpress();
        $oController->createSession();

        $this->assertEquals(['success' => false], $this->getResponse());
    }

    public function testCreateSessionInactivePage()
    {
        $this->setRequestPage('unknown');

        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getExpressBasket'])->getMock();
        $oController->expects($this->never())->method('getExpressBasket');
        $oController->createSession();

        $this->assertEquals(['success' => false], $this->getResponse());
    }

    public function testCreateSessionNoWallets()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper([]);
        $this->mockSessionRequest($this->never());

        $this->getController()->createSession();

        $this->assertEquals(['success' => false], $this->getResponse());
    }

    public function testCreateSessionOrderCanNotBePlaced()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay'], 'The minimum order value has not been reached');
        $this->mockSessionRequest($this->never());

        $this->getController()->createSession();

        $this->assertEquals(['success' => false], $this->getResponse()); // the buttons are not shown
    }

    public function testCreateSession()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay', 'paypal' => 'molliepaypal']);
        $this->mockSessionRequest($this->once());

        $this->getController()->createSession();

        $aResponse = $this->getResponse();
        $this->assertTrue($aResponse['success']);
        $this->assertEquals('token123', $aResponse['clientAccessToken']);
        $this->assertEqualsWithDelta(MollieExpress::SESSION_REFRESH_SECONDS, $aResponse['refreshIn'], 1);
        $this->assertEquals(['applepay', 'paypal'], $aResponse['wallets']);
        $this->assertNotEmpty($aResponse['id']);
        $this->assertEquals(Registry::getSession()->getSessionChallengeToken(), $aResponse['stoken']);
        $this->assertRegExp('/^[a-z]{2}-[A-Z]{2}$/', $aResponse['locale']);

        $oExpressSession = new ExpressSession();
        $this->assertTrue($oExpressSession->loadByMollieSessionId('sess_test'));
        $this->assertEquals(ExpressSession::STATUS_OPEN, $oExpressSession->getStatus());
        $this->assertEquals(ExpressSession::SOURCE_BASKET, $oExpressSession->mollieexpresssession__source->value);
        $this->assertEquals(['articles' => [['id' => 'art1', 'amount' => 1]]], $oExpressSession->getSnapshot());
        $this->assertEquals(10.00, $oExpressSession->mollieexpresssession__amount->value);
    }

    public function testCreateSessionMiniBasketUsesSessionBasket()
    {
        $this->setRequestPage(Express::PAGE_MINIBASKET);
        $this->getExpressHelper(['paypal' => 'molliepaypal']);
        $this->mockSessionRequest($this->once());

        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getExpressBasket', 'getUser', 'isValidAjaxRequest'])->getMock();
        $oController->expects($this->once())->method('getExpressBasket')->with(ExpressSession::SOURCE_BASKET)->willReturn($this->getBasketMock());
        $oController->method('getUser')->willReturn(false);
        $oController->method('isValidAjaxRequest')->willReturn(true);
        $oController->createSession();

        $this->assertTrue($this->getResponse()['success']);

        $oExpressSession = new ExpressSession();
        $this->assertTrue($oExpressSession->loadByMollieSessionId('sess_test'));
        $this->assertEquals(ExpressSession::SOURCE_BASKET, $oExpressSession->mollieexpresssession__source->value);
    }

    public function testCreateSessionWithoutValidToken()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $this->mockSessionRequest($this->never());

        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getExpressBasket', 'isValidAjaxRequest'])->getMock();
        $oController->method('isValidAjaxRequest')->willReturn(false);
        $oController->expects($this->never())->method('getExpressBasket');
        $oController->createSession();

        $aResponse = $this->getResponse();
        $this->assertFalse($aResponse['success']);
        $this->assertTrue($aResponse['retry']);
        $this->assertEquals(Registry::getSession()->getSessionChallengeToken(), $aResponse['stoken']);
    }

    public function testCreateSessionLimitReached()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $this->mockSessionRequest($this->never());
        Registry::getSession()->setVariable(MollieExpress::NEW_SESSIONS_VARIABLE, array_fill(0, MollieExpress::MAX_NEW_SESSIONS, time()));

        $this->getController()->createSession();

        $this->assertEquals(['success' => false], $this->getResponse());
    }

    public function testCreateSessionOldSessionsDoNotCount()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $this->mockSessionRequest($this->once());
        $iOldTime = time() - MollieExpress::NEW_SESSIONS_SECONDS - 1;
        Registry::getSession()->setVariable(MollieExpress::NEW_SESSIONS_VARIABLE, array_fill(0, MollieExpress::MAX_NEW_SESSIONS, $iOldTime));

        $this->getController()->createSession();

        $this->assertTrue($this->getResponse()['success']);
        $this->assertCount(1, Registry::getSession()->getVariable(MollieExpress::NEW_SESSIONS_VARIABLE));
    }

    public function testCreateSessionGuestBasket()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $oExpress = $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $oExpress->expects($this->once())->method('createGuestBasket')->with(['articles' => [['id' => 'art1', 'amount' => 1]]]);
        $this->mockSessionRequest($this->once());

        $this->getController()->createSession();

        $this->assertTrue($this->getResponse()['success']);
    }

    public function testCreateSessionLoggedInUserWithoutGuestBasket()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $oExpress = $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $oExpress->expects($this->never())->method('createGuestBasket');
        $this->mockSessionRequest($this->once());

        $oUser = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\User::class)->disableOriginalConstructor()->getMock();
        $oUser->method('getId')->willReturn('user1');
        $this->getController($oUser)->createSession();

        $this->assertTrue($this->getResponse()['success']);
    }

    public function testCreateSessionReusesOpenSession()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $this->mockSessionRequest($this->once());

        $this->getController()->createSession();
        $this->getController()->createSession();

        $aResponse = $this->getResponse();
        $this->assertTrue($aResponse['success']);
        $this->assertEquals('token123', $aResponse['clientAccessToken']);
    }

    public function testCreateSessionReusedSessionIsRefreshedEarlier()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $this->mockSessionRequest($this->once());

        $this->getController()->createSession();

        $aSessions = Registry::getSession()->getVariable(MollieExpress::SESSION_CACHE_VARIABLE);
        foreach ($aSessions as $sCacheKey => $aSession) {
            $aSessions[$sCacheKey]['time'] = time() - 500;
        }
        Registry::getSession()->setVariable(MollieExpress::SESSION_CACHE_VARIABLE, $aSessions);

        $this->getController()->createSession();

        $aResponse = $this->getResponse();
        $this->assertTrue($aResponse['success']);
        $this->assertEquals('token123', $aResponse['clientAccessToken']);
        $this->assertEqualsWithDelta(MollieExpress::SESSION_REFRESH_SECONDS - 500, $aResponse['refreshIn'], 1);
    }

    public function testCreateSessionNotReusedAfterSessionIdChange()
    {
        // The session id changes on login, the cache in the session variables is kept
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);
        $this->mockSessionRequest($this->exactly(2));

        $this->getController()->createSession();
        $sFirstId = $this->getResponse()['id'];

        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getExpressBasket', 'getUser', 'isValidAjaxRequest', 'getShopSessionHash'])->getMock();
        $oController->method('getExpressBasket')->willReturn($this->getBasketMock());
        $oController->method('getUser')->willReturn(false);
        $oController->method('isValidAjaxRequest')->willReturn(true);
        $oController->method('getShopSessionHash')->willReturn(hash('sha256', 'newsessionid'));
        $oController->createSession();

        $aResponse = $this->getResponse();
        $this->assertTrue($aResponse['success']);
        $this->assertNotEquals($sFirstId, $aResponse['id']);

        $oExpressSession = new ExpressSession();
        $oExpressSession->load($aResponse['id']);
        $this->assertEquals(hash('sha256', 'newsessionid'), $oExpressSession->mollieexpresssession__oxsessionhash->value);
    }

    public function testCreateSessionApiError()
    {
        $this->setRequestPage(Express::PAGE_BASKET);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);

        $oRequest = $this->getMockBuilder(ExpressSessionRequest::class)->disableOriginalConstructor()->getMock();
        $oRequest->method('createSession')->willThrowException(new \Exception('Test error'));
        UtilsObject::setClassInstance(ExpressSessionRequest::class, $oRequest);

        $this->getController()->createSession();

        $aResponse = $this->getResponse();
        $this->assertFalse($aResponse['success']);
        $this->assertEquals(Registry::getLang()->translateString('MOLLIE_ERROR_SOMETHING_WENT_WRONG'), $aResponse['message']);

        $sStatus = DatabaseProvider::getDb()->getOne('SELECT STATUS FROM `'.ExpressSession::$sTableName.'` LIMIT 1');
        $this->assertEquals(ExpressSession::STATUS_FAILED, $sStatus);
        $this->assertCount(1, Registry::getSession()->getVariable(MollieExpress::NEW_SESSIONS_VARIABLE)); // failed requests count for the limit
    }

    public function testCreateSessionOutOfStock()
    {
        $this->setRequestPage(Express::PAGE_DETAILS);
        $this->getExpressHelper(['applepay' => 'mollieapplepay']);

        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getExpressBasket', 'isValidAjaxRequest'])->getMock();
        $oController->method('isValidAjaxRequest')->willReturn(true);
        $oController->method('getExpressBasket')->willThrowException(new OutOfStockException('ERROR_MESSAGE_OUTOFSTOCK_OUTOFSTOCK'));
        $oController->createSession();

        $aResponse = $this->getResponse();
        $this->assertFalse($aResponse['success']);
        $this->assertEquals(Registry::getLang()->translateString('ERROR_MESSAGE_OUTOFSTOCK_OUTOFSTOCK'), $aResponse['message']);
    }

    public function testValidateSubmitInvalidRequest()
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->setRequestParams(['id' => 'expresstest']);

        $oController = new MollieExpress();
        $oController->validateSubmit();

        $this->assertEquals(['success' => false], $this->getResponse());
    }

    public function testValidateSubmitUnknownSession()
    {
        $this->setRequestParams(['id' => 'unknown']);

        $this->getValidRequestController()->validateSubmit();

        $aResponse = $this->getResponse();
        $this->assertFalse($aResponse['success']);
        $this->assertEquals(Registry::getLang()->translateString('MOLLIE_EXPRESS_SESSION_EXPIRED'), $aResponse['message']);
    }

    public function testValidateSubmitOtherShopSession()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, hash('sha256', 'otherSession'));
        $this->setRequestParams(['id' => 'expresstest']);
        $this->mockSnapshotValidation('');

        $this->getValidRequestController()->validateSubmit();

        $aResponse = $this->getResponse();
        $this->assertFalse($aResponse['success']);
        $this->assertEquals(Registry::getLang()->translateString('MOLLIE_EXPRESS_SESSION_EXPIRED'), $aResponse['message']);
    }

    public function testValidateSubmitNotOpen()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_PROCESSING, hash('sha256', (string)Registry::getSession()->getId()));
        $this->setRequestParams(['id' => 'expresstest']);
        $this->mockSnapshotValidation('');

        $this->getValidRequestController()->validateSubmit();

        $this->assertFalse($this->getResponse()['success']);
    }

    public function testValidateSubmitSnapshotError()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, hash('sha256', (string)Registry::getSession()->getId()));
        $this->setRequestParams(['id' => 'expresstest']);
        $this->mockSnapshotValidation('Out of stock');

        $this->getValidRequestController()->validateSubmit();

        $this->assertEquals(['success' => false, 'message' => 'Out of stock'], $this->getResponse());
    }

    public function testValidateSubmit()
    {
        $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, hash('sha256', (string)Registry::getSession()->getId()));
        $this->setRequestParams(['id' => 'expresstest']);
        $this->mockSnapshotValidation('');

        $this->getValidRequestController()->validateSubmit();

        $this->assertEquals(['success' => true], $this->getResponse());
    }

    /**
     * @param  array $aBody
     * @param  int|null $iStatusCode receives the status code of the response
     * @return MollieExpress
     */
    protected function getCallbackController($aBody, &$iStatusCode)
    {
        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getRequestBody', 'setResponseCode'])->getMock();
        $oController->method('getRequestBody')->willReturn(json_encode($aBody));
        $oController->method('setResponseCode')->willReturnCallback(function ($iCode) use (&$iStatusCode) {
            $iStatusCode = $iCode;
        });
        return $oController;
    }

    /**
     * @param  array|\Exception $mOptions
     * @return Express
     */
    protected function mockShippingOptions($mOptions)
    {
        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getShippingOptions', 'getArticleErrorMessage'])->getMock();
        $oExpress->expects($this->once())->method('setShopContext');
        $oExpress->method('getArticleErrorMessage')->willReturn('');
        if ($mOptions instanceof \Exception) {
            $oExpress->method('getShippingOptions')->willThrowException($mOptions);
        } else {
            $oExpress->method('getShippingOptions')->willReturn($mOptions);
        }
        UtilsObject::setClassInstance(Express::class, $oExpress);
        return $oExpress;
    }

    /**
     * @return array
     */
    protected function getCallbackBody()
    {
        return [
            'event' => 'shipping-address-changed',
            'sessionId' => 'sess_callback',
            'shippingAddress' => ['postalCode' => '80331', 'city' => 'München', 'region' => 'Bayern', 'country' => 'DE'],
        ];
    }

    /**
     * @return ExpressSession
     */
    protected function createCallbackSessionRow()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'hash');
        $oExpressSession->mollieexpresssession__molliesessionid = new Field('sess_callback');
        $oExpressSession->save();
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        return $oExpressSession;
    }

    public function testShippingCallbackUnknownReference()
    {
        $this->createCallbackSessionRow();
        $this->setRequestParams(['ref' => 'unknown']);

        $iStatusCode = null;
        $this->getCallbackController($this->getCallbackBody(), $iStatusCode)->shippingCallback();

        $this->assertEquals(404, $iStatusCode);
        $this->assertEquals(404, $this->getResponse()['status']);
    }

    public function testShippingCallbackOtherSessionId()
    {
        $this->createCallbackSessionRow();
        $aBody = $this->getCallbackBody();
        $aBody['sessionId'] = 'sess_other';

        $iStatusCode = null;
        $this->getCallbackController($aBody, $iStatusCode)->shippingCallback();

        $this->assertEquals(404, $iStatusCode);
    }

    public function testShippingCallbackSessionNotOpen()
    {
        $oExpressSession = $this->createCallbackSessionRow();
        $oExpressSession->updateStatus(ExpressSession::STATUS_COMPLETED);

        $iStatusCode = null;
        $this->getCallbackController($this->getCallbackBody(), $iStatusCode)->shippingCallback();

        $this->assertEquals(404, $iStatusCode);
    }

    public function testShippingCallback()
    {
        $this->createCallbackSessionRow();
        $aOptions = [
            ['reference' => 'oxidstandard', 'description' => 'Standard', 'amount' => ['currency' => 'EUR', 'value' => '3.90']],
        ];
        $oExpress = $this->mockShippingOptions($aOptions);
        $oExpress->expects($this->once())->method('getShippingOptions')->with($this->anything(), $this->getCallbackBody()['shippingAddress']);

        $oRequestLog = $this->getMockBuilder(\Mollie\Payment\Application\Model\RequestLog::class)->disableOriginalConstructor()->getMock();
        $oRequestLog->expects($this->once())->method('logRequest');
        UtilsObject::setClassInstance(\Mollie\Payment\Application\Model\RequestLog::class, $oRequestLog);

        $iStatusCode = null;
        $this->getCallbackController($this->getCallbackBody(), $iStatusCode)->shippingCallback();

        $this->assertEquals(200, $iStatusCode);
        $this->assertEquals(['options' => $aOptions], $this->getResponse());
    }

    public function testShippingCallbackNoOptions()
    {
        $this->createCallbackSessionRow();
        $this->mockShippingOptions([]);

        $iStatusCode = null;
        $this->getCallbackController($this->getCallbackBody(), $iStatusCode)->shippingCallback();

        $aResponse = $this->getResponse();
        $this->assertEquals(422, $iStatusCode);
        $this->assertEquals(422, $aResponse['status']);
        $this->assertEquals('https://docs.mollie.com/reference/errors/unsupported-country', $aResponse['type']);
    }

    public function testShippingCallbackArticleNotAvailable()
    {
        $this->createCallbackSessionRow();
        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getShippingOptions', 'getArticleErrorMessage'])->getMock();
        $oExpress->method('getArticleErrorMessage')->willReturn('Out of stock');
        $oExpress->expects($this->never())->method('getShippingOptions');
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $iStatusCode = null;
        $this->getCallbackController($this->getCallbackBody(), $iStatusCode)->shippingCallback();

        $aResponse = $this->getResponse();
        $this->assertEquals(422, $iStatusCode);
        $this->assertEquals('https://docs.mollie.com/reference/errors/unsupported-address', $aResponse['type']);
    }

    public function testShippingCallbackWithBasketReservations()
    {
        // The articles reserved for the basket of the customer are missing in the callback, they are checked in validateSubmit
        $this->setConfigParam('blPsBasketReservationEnabled', true);
        $oExpressSession = $this->createCallbackSessionRow();
        $oExpressSession->mollieexpresssession__source = new Field(ExpressSession::SOURCE_BASKET);
        $oExpressSession->save();

        $aOptions = [
            ['reference' => 'oxidstandard', 'description' => 'Standard', 'amount' => ['currency' => 'EUR', 'value' => '3.90']],
        ];
        $oExpress = $this->getMockBuilder(Express::class)->setMethods(['setShopContext', 'getShippingOptions', 'getArticleErrorMessage'])->getMock();
        $oExpress->expects($this->never())->method('getArticleErrorMessage');
        $oExpress->method('getShippingOptions')->willReturn($aOptions);
        UtilsObject::setClassInstance(Express::class, $oExpress);

        $iStatusCode = null;
        $this->getCallbackController($this->getCallbackBody(), $iStatusCode)->shippingCallback();

        $this->assertEquals(200, $iStatusCode);
        $this->assertEquals(['options' => $aOptions], $this->getResponse());
    }

    public function testShippingCallbackException()
    {
        $this->createCallbackSessionRow();
        $this->mockShippingOptions(new \Exception('Test error'));

        $iStatusCode = null;
        $this->getCallbackController($this->getCallbackBody(), $iStatusCode)->shippingCallback();

        $this->assertEquals(500, $iStatusCode);
        $this->assertStringNotContainsString('Test error', $this->sOutput);
    }

    /**
     * Mocks redirect and error display for handleReturn
     *
     * @param  string      $sExpectedUrlPart
     * @param  string|null $sExpectedMessage
     * @return void
     */
    protected function mockReturnRedirect($sExpectedUrlPart, $sExpectedMessage)
    {
        $oUtils = $this->getMockBuilder(Utils::class)->disableOriginalConstructor()->setMethods(['redirect', 'showMessageAndExit'])->getMock();
        $oUtils->expects($this->once())->method('redirect')->with($this->stringContains($sExpectedUrlPart));
        Registry::set(Utils::class, $oUtils);

        $oUtilsView = $this->getMockBuilder(\OxidEsales\Eshop\Core\UtilsView::class)->disableOriginalConstructor()->setMethods(['addErrorToDisplay'])->getMock();
        if ($sExpectedMessage === null) {
            $oUtilsView->expects($this->never())->method('addErrorToDisplay');
        } else {
            $oUtilsView->expects($this->once())->method('addErrorToDisplay')->with($sExpectedMessage);
        }
        Registry::set(\OxidEsales\Eshop\Core\UtilsView::class, $oUtilsView);
    }

    /**
     * @param  string $sSessionHash
     * @param  bool   $blMollieSessionCompleted
     * @param  \OxidEsales\Eshop\Application\Model\User|false $oUser
     * @return MollieExpress
     */
    protected function getReturnController($sSessionHash, $blMollieSessionCompleted = true, $oUser = false)
    {
        $oController = $this->getMockBuilder(MollieExpress::class)->setMethods(['getShopSessionHash', 'waitASecond', 'isMollieSessionCompleted', 'getUser'])->getMock();
        $oController->method('getShopSessionHash')->willReturn($sSessionHash);
        $oController->method('isMollieSessionCompleted')->willReturn($blMollieSessionCompleted);
        $oController->method('getUser')->willReturn($oUser);
        return $oController;
    }

    /**
     * Order of an existing customer account, the basket of the thankyou page belongs to this account
     *
     * @param  \OxidEsales\Eshop\Application\Model\User|false $oSessionUser
     * @return \OxidEsales\Eshop\Application\Model\User basket user after handleReturn
     */
    protected function runHandleReturnCompletedForAccount($oSessionUser)
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_COMPLETED, 'hash1');
        DatabaseProvider::getDb()->execute("UPDATE mollieexpresssession SET OXORDERID = 'order123', SOURCE = 'basket' WHERE OXID = 'expresstest'");
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=thankyou', null);

        $oAccount = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
        $oAccount->setId('account1');
        $oBasket = oxNew(Basket::class);
        $oBasket->setBasketUser($oAccount);
        Registry::getSession()->setBasket($oBasket);

        $oOrder = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Order::class)->disableOriginalConstructor()->setMethods(['load', 'mollieSetOrderBasketToSession'])->getMock();
        $oOrder->method('load')->willReturn(true);
        $oOrder->oxorder__oxuserid = new Field('account1');
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Order::class, $oOrder);

        $this->getReturnController('hash1', true, $oSessionUser)->handleReturn();

        $oBasketUser = Registry::getSession()->getBasket()->getBasketUser();
        Registry::getSession()->delBasket();
        return $oBasketUser;
    }

    public function testHandleReturnCompletedForAccountOfOtherCustomer()
    {
        // The thankyou page deletes the saved basket of the basket user, the account of the email address must not be used
        $this->assertFalse($this->runHandleReturnCompletedForAccount(false));
    }

    public function testHandleReturnCompletedForLoggedInCustomer()
    {
        $oUser = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
        $oUser->setId('account1');

        $this->assertEquals('account1', $this->runHandleReturnCompletedForAccount($oUser)->getId());
    }

    public function testHandleReturnNotPaid()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'hash1');
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=basket', 'MOLLIE_ERROR_ORDER_NOT_COMPLETED');

        $oController = $this->getReturnController('hash1', false);
        $oController->expects($this->never())->method('waitASecond');
        $oController->handleReturn();
    }

    public function testHandleReturnSessionIsNotReused()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'hash1');
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=basket', 'MOLLIE_EXPRESS_ORDER_PENDING');
        Registry::getSession()->setVariable(MollieExpress::SESSION_CACHE_VARIABLE, [
            'key1' => ['id' => 'expresstest', 'token' => 'token1', 'time' => time()],
            'key2' => ['id' => 'other', 'token' => 'token2', 'time' => time()],
        ]);

        $this->getReturnController('hash1')->handleReturn();

        $this->assertEquals(['key2'], array_keys(Registry::getSession()->getVariable(MollieExpress::SESSION_CACHE_VARIABLE)));
    }

    /**
     * @param  \Mollie\Api\Resources\Session|\Exception $mResult
     * @return bool
     */
    protected function runIsMollieSessionCompleted($mResult)
    {
        $oEndpoint = $this->getMockBuilder(\Mollie\Api\Endpoints\SessionEndpoint::class)->disableOriginalConstructor()->getMock();
        if ($mResult instanceof \Exception) {
            $oEndpoint->method('get')->with('sess_test')->willThrowException($mResult);
        } else {
            $oEndpoint->method('get')->with('sess_test')->willReturn($mResult);
        }
        $oApi = $this->getMockBuilder(\Mollie\Api\MollieApiClient::class)->disableOriginalConstructor()->getMock();
        $oApi->sessions = $oEndpoint;
        $oPaymentHelper = $this->getMockBuilder(PaymentHelper::class)->disableOriginalConstructor()->setMethods(['loadMollieApi'])->getMock();
        $oPaymentHelper->method('loadMollieApi')->willReturn($oApi);
        UtilsObject::setClassInstance(PaymentHelper::class, $oPaymentHelper);

        $oExpressSession = new ExpressSession();
        $oExpressSession->mollieexpresssession__molliesessionid = new Field('sess_test');

        $oController = new MollieExpress();
        $oMethod = new \ReflectionMethod($oController, 'isMollieSessionCompleted');
        $oMethod->setAccessible(true);
        return $oMethod->invoke($oController, $oExpressSession);
    }

    /**
     * @param  string $sStatus
     * @return \Mollie\Api\Resources\Session
     */
    protected function getMollieSession($sStatus)
    {
        $oMollieSession = $this->getMockBuilder(\Mollie\Api\Resources\Session::class)->disableOriginalConstructor()->getMock();
        $oMollieSession->status = $sStatus;
        return $oMollieSession;
    }

    public function testIsMollieSessionCompleted()
    {
        $this->assertTrue($this->runIsMollieSessionCompleted($this->getMollieSession('completed')));
    }

    public function testIsMollieSessionCompletedOpenSession()
    {
        $this->assertFalse($this->runIsMollieSessionCompleted($this->getMollieSession('open')));
    }

    public function testIsMollieSessionCompletedApiError()
    {
        // The return waits for the order as usual
        $this->assertTrue($this->runIsMollieSessionCompleted(new \Mollie\Api\Exceptions\ApiException('timeout')));
    }

    public function testHandleReturnUnknownReference()
    {
        $this->setRequestParams(['ref' => 'unknown']);
        $this->mockReturnRedirect('cl=basket', 'MOLLIE_EXPRESS_ORDER_PENDING');

        $this->getReturnController('hash1')->handleReturn();
    }

    public function testHandleReturnOtherShopSession()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_COMPLETED, 'hash1');
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=basket', 'MOLLIE_EXPRESS_ORDER_PENDING');

        $oController = $this->getReturnController('otherhash');
        $oController->expects($this->never())->method('waitASecond');
        $oController->handleReturn();
    }

    public function testHandleReturnCompleted()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_COMPLETED, 'hash1');
        DatabaseProvider::getDb()->execute("UPDATE mollieexpresssession SET OXORDERID = 'order123' WHERE OXID = 'expresstest'");
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=thankyou', null);

        $oOrder = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Order::class)->disableOriginalConstructor()->setMethods(['load', 'mollieSetOrderBasketToSession'])->getMock();
        $oOrder->expects($this->once())->method('load')->with('order123')->willReturn(true);
        $oOrder->expects($this->once())->method('mollieSetOrderBasketToSession');
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Order::class, $oOrder);

        $oController = $this->getReturnController('hash1');
        $oController->expects($this->never())->method('waitASecond');
        $oController->handleReturn();

        // Purchase on the details page: the basket of the customer is restored after the thankyou page
        $this->assertNotEmpty(Registry::getSession()->getVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE));
        Registry::getSession()->deleteVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE);
    }

    public function testHandleReturnCompletedFromBasket()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_COMPLETED, 'hash1');
        DatabaseProvider::getDb()->execute("UPDATE mollieexpresssession SET OXORDERID = 'order123', SOURCE = 'basket' WHERE OXID = 'expresstest'");
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=thankyou', null);

        $oOrder = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Order::class)->disableOriginalConstructor()->setMethods(['load', 'mollieSetOrderBasketToSession'])->getMock();
        $oOrder->method('load')->willReturn(true);
        $oOrder->expects($this->once())->method('mollieSetOrderBasketToSession');
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Order::class, $oOrder);

        $this->getReturnController('hash1')->handleReturn();

        // The whole basket was bought, it is emptied by the thankyou page
        $this->assertNull(Registry::getSession()->getVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE));
    }

    public function testHandleReturnFailed()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_FAILED, 'hash1');
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=basket', 'MOLLIE_EXPRESS_ORDER_FAILED');

        $this->getReturnController('hash1')->handleReturn();
    }

    public function testHandleReturnOrderNotCreatedInTime()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_OPEN, 'hash1');
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=basket', 'MOLLIE_EXPRESS_ORDER_PENDING');

        $oController = $this->getReturnController('hash1');
        $oController->expects($this->exactly(MollieExpress::RETURN_WAIT_SECONDS))->method('waitASecond');
        $oController->handleReturn();
    }

    public function testHandleReturnOrderCreatedWhileWaiting()
    {
        $oExpressSession = $this->createExpressSessionRow(ExpressSession::STATUS_PROCESSING, 'hash1');
        $this->setRequestParams(['ref' => $oExpressSession->getReference()]);
        $this->mockReturnRedirect('cl=thankyou', null);

        $oOrder = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\Order::class)->disableOriginalConstructor()->setMethods(['load', 'mollieSetOrderBasketToSession'])->getMock();
        $oOrder->method('load')->willReturn(true);
        UtilsObject::setClassInstance(\OxidEsales\Eshop\Application\Model\Order::class, $oOrder);

        $oController = $this->getReturnController('hash1');
        $oController->expects($this->once())->method('waitASecond')->willReturnCallback(function () {
            DatabaseProvider::getDb()->execute("UPDATE mollieexpresssession SET STATUS = 'completed', OXORDERID = 'order123' WHERE OXID = 'expresstest'");
        });
        $oController->handleReturn();
        Registry::getSession()->deleteVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE);
    }
}
