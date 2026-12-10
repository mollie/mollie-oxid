<?php

namespace Mollie\Payment\Tests\Unit\migration\data;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\OutputWriter;
use Doctrine\Migrations\Version\Version;
use Mollie\Payment\Migrations\Version20261210120000;
use OxidEsales\TestingLibrary\UnitTestCase;

require_once __DIR__ . '/../../../../migration/data/Version20261210120000.php'; // migrations are loaded by path, not by the autoloader

class Version20261210120000Test extends UnitTestCase
{
    /**
     * Runs the migration on a separate in-memory DB, so the migration can't use the shop DB through the OXID framework
     *
     * @param  array $aOldSettings      name => value of the old Apple Pay button settings
     * @param  string|false $sConfig    CONFIG of mollieapplepay in molliepaymentconfig, false = no row
     * @param  bool $blApplePayExists     mollieapplepay exists in oxpayments (module was installed before)
     * @return array statements and their parameters
     */
    protected function runMigration($aOldSettings, $sConfig, $blApplePayExists = true)
    {
        $oConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $oConnection->executeStatement('CREATE TABLE oxconfig (OXSHOPID INT, OXMODULE VARCHAR(255), OXVARNAME VARCHAR(255), OXVARVALUE TEXT)');
        $oConnection->executeStatement('CREATE TABLE molliepaymentconfig (OXID VARCHAR(32) PRIMARY KEY, API VARCHAR(32), CONFIG TEXT NOT NULL)');
        $oConnection->executeStatement('CREATE TABLE oxpayments (OXID VARCHAR(32) PRIMARY KEY, OXACTIVE INT)');
        if ($blApplePayExists === true) {
            $oConnection->executeStatement("INSERT INTO oxpayments VALUES ('mollieapplepay', 0)");
        }
        $oConnection->executeStatement("INSERT INTO oxconfig VALUES (1, 'module:molliepayment', 'blMollieExpressOnBasket', '1')");
        $oConnection->executeStatement("INSERT INTO oxconfig VALUES (1, 'module:othermodule', 'blMollieApplePayButtonOnBasket', '1')");
        foreach ($aOldSettings as $sName => $sValue) {
            $oConnection->executeStatement("INSERT INTO oxconfig VALUES (1, 'module:molliepayment', ?, ?)", [$sName, $sValue]);
        }
        if ($sConfig !== false) {
            $oConnection->executeStatement("INSERT INTO molliepaymentconfig VALUES ('mollieapplepay', 'payment', ?)", [$sConfig]);
        }

        $oConfiguration = $this->getMockBuilder(Configuration::class)->disableOriginalConstructor()->getMock();
        $oConfiguration->method('getConnection')->willReturn($oConnection);
        $oConfiguration->method('getOutputWriter')->willReturn($this->getMockBuilder(OutputWriter::class)->disableOriginalConstructor()->getMock());

        $aStatements = [];
        $oVersion = $this->getMockBuilder(Version::class)->disableOriginalConstructor()->getMock();
        $oVersion->method('getConfiguration')->willReturn($oConfiguration);
        $oVersion->method('addSql')->willReturnCallback(function ($sSql, $aParams = []) use (&$aStatements) {
            $aStatements[] = [$sSql, $aParams];
        });

        $oMigration = new Version20261210120000($oVersion);
        $oMigration->up(new Schema());

        return $aStatements;
    }

    public function testUpOldButtonActiveWithoutPaymentConfig()
    {
        $aStatements = $this->runMigration(['blMollieApplePayButtonOnBasket' => '', 'blMollieApplePayButtonOnDetails' => '1'], false);

        $this->assertSame([
            ["INSERT INTO molliepaymentconfig (OXID, API, CONFIG) VALUES ('mollieapplepay', 'payment', ?)", ['{"express_button":"1"}']],
        ], $aStatements);
    }

    public function testUpOldButtonActiveKeepsPaymentConfig()
    {
        $aStatements = $this->runMigration(['blMollieApplePayButtonOnBasket' => '1'], '{"payment_description":"Order {orderId}"}');

        $this->assertCount(1, $aStatements);
        $this->assertSame("UPDATE molliepaymentconfig SET CONFIG = ? WHERE OXID = 'mollieapplepay'", $aStatements[0][0]);
        $this->assertSame(['payment_description' => 'Order {orderId}', 'express_button' => '1'], json_decode($aStatements[0][1][0], true));
    }

    public function testUpExpressButtonAlreadySet()
    {
        $this->assertSame([], $this->runMigration(['blMollieApplePayButtonOnBasket' => '1'], '{"express_button":"0"}'));
    }

    public function testUpOldButtonInactive()
    {
        $this->assertSame([], $this->runMigration(['blMollieApplePayButtonOnBasket' => '', 'blMollieApplePayButtonOnDetails' => ''], '[]'));
    }

    public function testUpOldSettingsDeletedByDeactivation()
    {
        // Default of the old settings was active
        $aStatements = $this->runMigration([], '[]');

        $this->assertCount(1, $aStatements);
        $this->assertSame(['express_button' => '1'], json_decode($aStatements[0][1][0], true));
    }

    public function testUpNewInstallation()
    {
        $this->assertSame([], $this->runMigration([], false, false));
    }
}
