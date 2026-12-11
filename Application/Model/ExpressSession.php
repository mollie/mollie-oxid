<?php

namespace Mollie\Payment\Application\Model;

use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Field;
use OxidEsales\Eshop\Core\Model\BaseModel;

/**
 * A Mollie checkout session for the express buttons (Apple Pay, Google Pay, PayPal)
 * Holds the basket snapshot from which the order is created after the payment
 */
class ExpressSession extends BaseModel
{
    const STATUS_NEW = 'new';
    const STATUS_OPEN = 'open';
    const STATUS_PROCESSING = 'processing';
    const STATUS_COMPLETED = 'completed';
    const STATUS_FAILED = 'failed';

    const SOURCE_BASKET = 'basket';
    const SOURCE_DETAILS = 'details';

    public static $sTableName = "mollieexpresssession";

    public function __construct()
    {
        parent::__construct();
        $this->init(self::$sTableName);
    }

    /**
     * Return create query for module installation
     *
     * @return string
     */
    public static function getTableCreateQuery()
    {
        return "CREATE TABLE `".self::$sTableName."` (
            `OXID` CHAR(32) NOT NULL COLLATE 'latin1_general_ci',
            `OXSHOPID` INT(11) NOT NULL DEFAULT 1,
            `MOLLIESESSIONID` VARCHAR(64) NOT NULL DEFAULT '',
            `REFERENCE` VARCHAR(64) NOT NULL DEFAULT '',
            `OXSESSIONHASH` VARCHAR(64) NOT NULL DEFAULT '',
            `OXUSERID` CHAR(32) NOT NULL DEFAULT '' COLLATE 'latin1_general_ci',
            `OXLANG` INT(2) NOT NULL DEFAULT 0,
            `OXCURRENCY` VARCHAR(32) NOT NULL DEFAULT '',
            `SOURCE` VARCHAR(16) NOT NULL DEFAULT '',
            `BASKET` TEXT NOT NULL,
            `AMOUNT` DOUBLE NOT NULL DEFAULT 0,
            `STATUS` VARCHAR(16) NOT NULL DEFAULT '',
            `MOLLIETRANSID` VARCHAR(64) NOT NULL DEFAULT '',
            `OXORDERID` CHAR(32) NOT NULL DEFAULT '' COLLATE 'latin1_general_ci',
            `ERRORMESSAGE` TEXT NOT NULL,
            `CREATEDAT` DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
            `OXTIMESTAMP` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`OXID`),
            UNIQUE KEY `REFERENCE` (`REFERENCE`),
            KEY `MOLLIESESSIONID` (`MOLLIESESSIONID`),
            KEY `MOLLIETRANSID` (`MOLLIETRANSID`),
            KEY `STATUS_CREATEDAT` (`STATUS`, `CREATEDAT`)
        ) COLLATE='utf8_general_ci' ENGINE=InnoDB;";
    }

    /**
     * Generates a new random reference, used in the URLs given to Mollie and in the payment metadata
     *
     * @return string
     */
    public function generateReference()
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Loads the express session by its reference
     *
     * @param  string $sReference
     * @return bool
     */
    public function loadByReference($sReference)
    {
        if (empty($sReference) || !is_string($sReference)) {
            return false;
        }
        $sOxid = DatabaseProvider::getDb()->getOne("SELECT OXID FROM ".self::$sTableName." WHERE REFERENCE = ?", [$sReference]);
        if (empty($sOxid)) {
            return false;
        }
        return $this->load($sOxid);
    }

    /**
     * Loads the express session by the Mollie session id (sess_...)
     *
     * @param  string $sMollieSessionId
     * @return bool
     */
    public function loadByMollieSessionId($sMollieSessionId)
    {
        if (empty($sMollieSessionId) || !is_string($sMollieSessionId)) {
            return false;
        }
        $sOxid = DatabaseProvider::getDb()->getOne("SELECT OXID FROM ".self::$sTableName." WHERE MOLLIESESSIONID = ?", [$sMollieSessionId]);
        if (empty($sOxid)) {
            return false;
        }
        return $this->load($sOxid);
    }

    /**
     * Returns the basket snapshot
     *
     * @return array
     */
    public function getSnapshot()
    {
        $aSnapshot = json_decode($this->mollieexpresssession__basket->rawValue, true);
        if (!is_array($aSnapshot)) {
            return [];
        }
        return $aSnapshot;
    }

    /**
     * Sets the basket snapshot
     *
     * @param  array $aSnapshot
     * @return void
     */
    public function setSnapshot($aSnapshot)
    {
        $this->mollieexpresssession__basket = new Field(json_encode($aSnapshot), Field::T_RAW);
    }

    /**
     * Returns current status
     *
     * @return string
     */
    public function getStatus()
    {
        return $this->mollieexpresssession__status->value;
    }

    /**
     * Returns the reference
     *
     * @return string
     */
    public function getReference()
    {
        return $this->mollieexpresssession__reference->value;
    }

    /**
     * Returns the Mollie session id (sess_...)
     *
     * @return string
     */
    public function getMollieSessionId()
    {
        return $this->mollieexpresssession__molliesessionid->value;
    }

    /**
     * Updates the status directly in the database
     *
     * @param  string $sStatus
     * @param  string $sErrorMessage
     * @return void
     */
    public function updateStatus($sStatus, $sErrorMessage = '')
    {
        DatabaseProvider::getDb()->execute(
            "UPDATE ".self::$sTableName." SET STATUS = ?, ERRORMESSAGE = ? WHERE OXID = ?",
            [$sStatus, (string)$sErrorMessage, $this->getId()]
        );
        $this->mollieexpresssession__status = new Field($sStatus);
        $this->mollieexpresssession__errormessage = new Field((string)$sErrorMessage);
    }

    /**
     * Marks the session as completed with the payment and the order created for it
     *
     * @param  string $sTransactionId
     * @param  string $sOrderId
     * @return void
     */
    public function setCompleted($sTransactionId, $sOrderId)
    {
        DatabaseProvider::getDb()->execute(
            "UPDATE ".self::$sTableName." SET STATUS = ?, MOLLIETRANSID = ?, OXORDERID = ? WHERE OXID = ?",
            [self::STATUS_COMPLETED, $sTransactionId, $sOrderId, $this->getId()]
        );
        $this->mollieexpresssession__status = new Field(self::STATUS_COMPLETED);
        $this->mollieexpresssession__mollietransid = new Field($sTransactionId);
        $this->mollieexpresssession__oxorderid = new Field($sOrderId);
    }

    /**
     * Sets the status to processing, but only if the session is still open
     * Used as a lock, so that only one process (return or webhook) creates the order
     * The transaction id is saved already, so that an interrupted order creation can be traced to the payment
     *
     * @param  string $sTransactionId
     * @return bool
     */
    public function claimForProcessing($sTransactionId)
    {
        $iAffectedRows = DatabaseProvider::getDb()->execute(
            "UPDATE ".self::$sTableName." SET STATUS = ?, MOLLIETRANSID = ? WHERE OXID = ? AND STATUS = ?",
            [self::STATUS_PROCESSING, $sTransactionId, $this->getId(), self::STATUS_OPEN]
        );
        if ($iAffectedRows === 1) {
            $this->mollieexpresssession__status = new Field(self::STATUS_PROCESSING);
            return true;
        }
        return false;
    }
}
