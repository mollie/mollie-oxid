<?php

namespace Mollie\Payment\Tests\Unit\migration\data;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\OutputWriter;
use Doctrine\Migrations\Version\Version;
use Mollie\Payment\Application\Model\ExpressSession;
use Mollie\Payment\Migrations\Version20261207120000;
use OxidEsales\TestingLibrary\UnitTestCase;

require_once __DIR__ . '/../../../../migration/data/Version20261207120000.php'; // migrations are loaded by path, not by the autoloader

class Version20261207120000Test extends UnitTestCase
{
    /**
     * @param  array $aStatements
     * @return Version20261207120000
     */
    protected function getMigration(&$aStatements)
    {
        $oConnection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);

        $oConfiguration = $this->getMockBuilder(Configuration::class)->disableOriginalConstructor()->getMock();
        $oConfiguration->method('getConnection')->willReturn($oConnection);
        $oConfiguration->method('getOutputWriter')->willReturn($this->getMockBuilder(OutputWriter::class)->disableOriginalConstructor()->getMock());

        $oVersion = $this->getMockBuilder(Version::class)->disableOriginalConstructor()->getMock();
        $oVersion->method('getConfiguration')->willReturn($oConfiguration);
        $oVersion->method('addSql')->willReturnCallback(function ($sSql) use (&$aStatements) {
            $aStatements[] = $sSql;
        });

        return new Version20261207120000($oVersion);
    }

    public function testUpCreatesExpressSessionTable()
    {
        $aStatements = [];
        $this->getMigration($aStatements)->up(new Schema());

        $this->assertSame([ExpressSession::getTableCreateQuery()], $aStatements);
    }

    public function testUpTableAlreadyExists()
    {
        $oSchema = new Schema();
        $oSchema->createTable(ExpressSession::$sTableName);

        $aStatements = [];
        $this->getMigration($aStatements)->up($oSchema);

        $this->assertSame([], $aStatements);
    }
}
