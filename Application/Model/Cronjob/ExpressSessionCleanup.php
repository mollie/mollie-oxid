<?php

namespace Mollie\Payment\Application\Model\Cronjob;

use Mollie\Payment\Application\Helper\Logger;
use Mollie\Payment\Application\Model\ExpressSession;
use OxidEsales\Eshop\Core\DatabaseProvider;

class ExpressSessionCleanup extends \Mollie\Payment\Application\Model\Cronjob\Base
{
    /**
     * Id of current cronjob
     *
     * @var string
     */
    protected $sCronjobId = 'mollie_express_session_cleanup';

    /**
     * Default cronjob interval in minutes
     *
     * @var int
     */
    protected $iDefaultMinuteInterval = 60;

    /**
     * Express sessions are deleted when they were not changed for this number of days
     *
     * @var int
     */
    protected $iDeleteAfterDays = 30;

    /**
     * An express session in status processing is regarded as interrupted after this number of minutes
     * The order is normally created within a few seconds
     *
     * @var int
     */
    protected $iProcessingTimeoutMinutes = 30;

    /**
     * Returns express sessions where the creation of the order was interrupted (i.e. by a fatal error)
     *
     * @return array
     */
    protected function getInterruptedExpressSessions()
    {
        $sQuery = "SELECT OXID, MOLLIETRANSID FROM ".ExpressSession::$sTableName." WHERE STATUS = ? AND OXTIMESTAMP < DATE_SUB(NOW(), INTERVAL ? MINUTE)";
        $aParams = [ExpressSession::STATUS_PROCESSING, $this->iProcessingTimeoutMinutes];
        if ($this->getShopId() !== false) {
            $sQuery .= " AND OXSHOPID = ?";
            $aParams[] = $this->getShopId();
        }
        return DatabaseProvider::getDb(DatabaseProvider::FETCH_MODE_ASSOC)->getAll($sQuery, $aParams);
    }

    /**
     * Marks interrupted express sessions as failed
     * The customer has paid but there is no order, the payment has to be handled manually
     *
     * @return void
     */
    protected function markInterruptedExpressSessionsAsFailed()
    {
        foreach ($this->getInterruptedExpressSessions() as $aRow) {
            $oExpressSession = oxNew(ExpressSession::class);
            if ($oExpressSession->load($aRow['OXID']) === false) {
                continue;
            }

            $sMessage = 'Express order for payment '.$aRow['MOLLIETRANSID'].' could not be created: The order creation was interrupted';
            $oExpressSession->updateStatus(ExpressSession::STATUS_FAILED, $sMessage);
            Logger::logMessage($sMessage);
            self::outputStandardInfo($sMessage);
        }
    }

    /**
     * Deletes old express sessions, the session is only needed until the order is created
     * The time of the last change is used, so that failed sessions are kept for some time after they were marked as failed
     * Sessions in status processing are kept, they are marked as failed before
     *
     * @return void
     */
    protected function deleteOldExpressSessions()
    {
        $sQuery = "DELETE FROM ".ExpressSession::$sTableName." WHERE STATUS != ? AND OXTIMESTAMP < DATE_SUB(NOW(), INTERVAL ? DAY)";
        $aParams = [ExpressSession::STATUS_PROCESSING, $this->iDeleteAfterDays];
        if ($this->getShopId() !== false) {
            $sQuery .= " AND OXSHOPID = ?";
            $aParams[] = $this->getShopId();
        }
        $iDeleted = DatabaseProvider::getDb()->execute($sQuery, $aParams);
        self::outputStandardInfo("Deleted ".$iDeleted." old express sessions");
    }

    /**
     * Marks interrupted express sessions as failed and deletes old express sessions
     *
     * @return bool
     */
    protected function handleCronjob()
    {
        $this->markInterruptedExpressSessionsAsFailed();
        $this->deleteOldExpressSessions();
        return true;
    }
}
