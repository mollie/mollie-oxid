<?php

namespace Mollie\Payment\Tests\Unit\Application\Model;

use Mollie\Payment\Application\Model\ExpressSession;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\TestingLibrary\UnitTestCase;

class ExpressSessionTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->createExpressSessionTable();
    }

    public function tearDown(): void
    {
        DatabaseProvider::getDb()->execute('DELETE FROM `'.ExpressSession::$sTableName.'`');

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
     * @param  string $sStatus
     * @return ExpressSession
     */
    protected function createExpressSession($sStatus)
    {
        $oExpressSession = new ExpressSession();
        $oExpressSession->setId('expresstest');
        $oExpressSession->mollieexpresssession__oxshopid = new Field(1);
        $oExpressSession->mollieexpresssession__reference = new Field($oExpressSession->generateReference());
        $oExpressSession->mollieexpresssession__molliesessionid = new Field('sess_test123');
        $oExpressSession->mollieexpresssession__status = new Field($sStatus);
        $oExpressSession->mollieexpresssession__errormessage = new Field('');
        $oExpressSession->setSnapshot(['articles' => [['id' => 'art1', 'amount' => 2, 'persparam' => ['details' => '<b>"Text"</b>']]]]);
        $oExpressSession->save();

        return $oExpressSession;
    }

    public function testGenerateReference()
    {
        $oExpressSession = new ExpressSession();
        $sReference = $oExpressSession->generateReference();

        $this->assertRegExp('/^[0-9a-f]{64}$/', $sReference);
        $this->assertNotEquals($sReference, $oExpressSession->generateReference());
    }

    public function testLoadByReference()
    {
        $oCreated = $this->createExpressSession(ExpressSession::STATUS_OPEN);

        $oExpressSession = new ExpressSession();

        $this->assertTrue($oExpressSession->loadByReference($oCreated->getReference()));
        $this->assertEquals('expresstest', $oExpressSession->getId());
        $this->assertFalse((new ExpressSession())->loadByReference('unknown'));
        $this->assertFalse((new ExpressSession())->loadByReference(''));
        $this->assertFalse((new ExpressSession())->loadByReference(['array']));
    }

    public function testLoadByMollieSessionId()
    {
        $this->createExpressSession(ExpressSession::STATUS_OPEN);

        $oExpressSession = new ExpressSession();

        $this->assertTrue($oExpressSession->loadByMollieSessionId('sess_test123'));
        $this->assertEquals('sess_test123', $oExpressSession->getMollieSessionId());
        $this->assertFalse((new ExpressSession())->loadByMollieSessionId('sess_unknown'));
    }

    public function testGetSnapshotAfterLoad()
    {
        $this->createExpressSession(ExpressSession::STATUS_OPEN);

        $oExpressSession = new ExpressSession();
        $oExpressSession->load('expresstest');

        $aExpected = ['articles' => [['id' => 'art1', 'amount' => 2, 'persparam' => ['details' => '<b>"Text"</b>']]]];
        $this->assertEquals($aExpected, $oExpressSession->getSnapshot());
    }

    public function testGetSnapshotEmpty()
    {
        $oExpressSession = new ExpressSession();

        $this->assertEquals([], $oExpressSession->getSnapshot());
    }

    public function testClaimForProcessing()
    {
        $this->createExpressSession(ExpressSession::STATUS_OPEN);

        $oFirst = new ExpressSession();
        $oFirst->load('expresstest');
        $oSecond = new ExpressSession();
        $oSecond->load('expresstest');

        $this->assertTrue($oFirst->claimForProcessing('tr_first'));
        $this->assertEquals(ExpressSession::STATUS_PROCESSING, $oFirst->getStatus());
        $this->assertFalse($oSecond->claimForProcessing('tr_second'));

        $oLoaded = new ExpressSession();
        $oLoaded->load('expresstest');
        $this->assertEquals('tr_first', $oLoaded->mollieexpresssession__mollietransid->value);
    }

    public function testClaimForProcessingNotOpen()
    {
        $oExpressSession = $this->createExpressSession(ExpressSession::STATUS_COMPLETED);

        $this->assertFalse($oExpressSession->claimForProcessing('tr_test'));
    }

    public function testUpdateStatus()
    {
        $oExpressSession = $this->createExpressSession(ExpressSession::STATUS_NEW);
        $oExpressSession->updateStatus(ExpressSession::STATUS_FAILED, 'Test error');

        $oLoaded = new ExpressSession();
        $oLoaded->load('expresstest');

        $this->assertEquals(ExpressSession::STATUS_FAILED, $oLoaded->getStatus());
        $this->assertEquals('Test error', $oLoaded->mollieexpresssession__errormessage->value);
    }
}
