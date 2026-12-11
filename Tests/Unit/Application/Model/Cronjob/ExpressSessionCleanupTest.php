<?php

namespace Mollie\Payment\Tests\Unit\Application\Model\Cronjob;

use Mollie\Payment\Application\Model\Cronjob\ExpressSessionCleanup;
use Mollie\Payment\Application\Model\ExpressSession;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\TestingLibrary\UnitTestCase;

class ExpressSessionCleanupTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DatabaseProvider::getDb()->execute("DELETE FROM molliecronjob WHERE OXID = 'mollie_express_session_cleanup'");

        // The table is not part of the test database dump, the database restorer removes it after each test
        $oDbMetaDataHandler = oxNew(\OxidEsales\Eshop\Core\DbMetaDataHandler::class);
        if ($oDbMetaDataHandler->tableExists(ExpressSession::$sTableName) === false) {
            DatabaseProvider::getDb()->execute(ExpressSession::getTableCreateQuery());
        }
    }

    public function tearDown(): void
    {
        DatabaseProvider::getDb()->execute('DELETE FROM `'.ExpressSession::$sTableName.'`');

        parent::tearDown();
    }

    /**
     * @param  string $sId
     * @param  string $sStatus
     * @param  int    $iCreatedDaysAgo
     * @param  int    $iUpdatedMinutesAgo
     * @return void
     */
    protected function insertExpressSession($sId, $sStatus, $iCreatedDaysAgo, $iUpdatedMinutesAgo)
    {
        DatabaseProvider::getDb()->execute(
            "INSERT INTO ".ExpressSession::$sTableName." (OXID, OXSHOPID, REFERENCE, BASKET, STATUS, MOLLIETRANSID, ERRORMESSAGE, CREATEDAT, OXTIMESTAMP)
             VALUES (?, 1, ?, '', ?, ?, '', DATE_SUB(NOW(), INTERVAL ? DAY), DATE_SUB(NOW(), INTERVAL ? MINUTE))",
            [$sId, $sId, $sStatus, 'tr_'.$sId, $iCreatedDaysAgo, $iUpdatedMinutesAgo]
        );
    }

    /**
     * @param  string $sId
     * @return array
     */
    protected function getExpressSessionRow($sId)
    {
        return DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC)->getRow("SELECT STATUS, ERRORMESSAGE FROM ".ExpressSession::$sTableName." WHERE OXID = ?", [$sId]);
    }

    public function testHandleCronjob()
    {
        $this->insertExpressSession('oldcompleted', ExpressSession::STATUS_COMPLETED, 31, 60 * 24 * 31);
        $this->insertExpressSession('oldopen', ExpressSession::STATUS_OPEN, 40, 60 * 24 * 40);
        $this->insertExpressSession('oldfailed', ExpressSession::STATUS_FAILED, 31, 60 * 24 * 31);
        $this->insertExpressSession('newcompleted', ExpressSession::STATUS_COMPLETED, 29, 60 * 24 * 29);
        $this->insertExpressSession('newopen', ExpressSession::STATUS_OPEN, 0, 5);
        $this->insertExpressSession('processing', ExpressSession::STATUS_PROCESSING, 0, 5);
        $this->insertExpressSession('stuck', ExpressSession::STATUS_PROCESSING, 0, 31);
        $this->insertExpressSession('oldstuck', ExpressSession::STATUS_PROCESSING, 40, 60 * 24 * 40);

        $oCronjob = oxNew($this->getProxyClassName(ExpressSessionCleanup::class));
        $this->assertTrue($oCronjob->handleCronjob());

        $this->assertEmpty($this->getExpressSessionRow('oldcompleted'));
        $this->assertEmpty($this->getExpressSessionRow('oldopen'));
        $this->assertEmpty($this->getExpressSessionRow('oldfailed'));

        $this->assertEquals(ExpressSession::STATUS_COMPLETED, $this->getExpressSessionRow('newcompleted')['STATUS']);
        $this->assertEquals(ExpressSession::STATUS_OPEN, $this->getExpressSessionRow('newopen')['STATUS']);
        $this->assertEquals(ExpressSession::STATUS_PROCESSING, $this->getExpressSessionRow('processing')['STATUS']);

        $aStuck = $this->getExpressSessionRow('stuck');
        $this->assertEquals(ExpressSession::STATUS_FAILED, $aStuck['STATUS']);
        $this->assertStringContainsString('tr_stuck', $aStuck['ERRORMESSAGE']);

        // An old interrupted session is marked as failed and kept, the last change is used for the deletion
        $this->assertEquals(ExpressSession::STATUS_FAILED, $this->getExpressSessionRow('oldstuck')['STATUS']);
    }

    public function testIsCronjobActivated()
    {
        $this->setConfigParam('sMollieCronExpressSessionCleanupActive', true);

        $oCronjob = new ExpressSessionCleanup();
        $this->assertTrue($oCronjob->isCronjobActivated());
    }
}
