<?php


namespace Mollie\Payment\Tests\Unit\extend\Application\Model;


use OxidEsales\TestingLibrary\UnitTestCase;

class UserTest extends UnitTestCase
{
    protected function setUp(): void
    {
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('TRUNCATE TABLE `oxobject2group`');
    }

    protected function tearDown(): void
    {
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('TRUNCATE TABLE `oxobject2group`');
    }

    public function testMollieSetAutoGroups()
    {
        $sUserId = "testUserId";

        $oUser = new \Mollie\Payment\extend\Application\Model\User();
        $oUser->setId($sUserId);
        $oUser->oxuser__oxcountryid = new \OxidEsales\Eshop\Core\Field("testcountry");

        $oUser->mollieSetAutoGroups();

        $iCount = \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->getOne("SELECT COUNT(OXID) FROM oxobject2group WHERE oxobjectid = ?", array($sUserId));

        $this->assertGreaterThan(0, $iCount);
    }

    /**
     * @param  string $sCountryId
     * @return array
     */
    protected function getTemporaryGuestGroupIds($sCountryId)
    {
        $oUser = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
        $oUser->setId('mollieTemporaryGuest');
        $oUser->oxuser__oxcountryid = new \OxidEsales\Eshop\Core\Field($sCountryId);
        $oUser->mollieSetTemporaryGuestGroups();

        $aGroupIds = [];
        foreach ($oUser->getUserGroups() as $oGroup) {
            $aGroupIds[] = $oGroup->getId();
        }
        sort($aGroupIds);
        return $aGroupIds;
    }

    public function testMollieSetTemporaryGuestGroups()
    {
        $aHomeCountries = \OxidEsales\Eshop\Core\Registry::getConfig()->getConfigParam('aHomeCountry');

        $this->assertEquals(['oxidnewcustomer', 'oxidnotyetordered'], $this->getTemporaryGuestGroupIds(current($aHomeCountries)));
        $this->assertEquals(['oxidforeigncustomer', 'oxidnotyetordered'], $this->getTemporaryGuestGroupIds('unknownCountry'));

        $iCount = \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->getOne("SELECT COUNT(OXID) FROM oxobject2group WHERE oxobjectid = 'mollieTemporaryGuest'");
        $this->assertEquals(0, $iCount);
    }
}