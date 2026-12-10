<?php


namespace Mollie\Payment\Tests\Unit\Application\Helper;


use Mollie\Payment\Application\Helper\Payment;
use Mollie\Payment\Application\Helper\User;
use OxidEsales\Eshop\Application\Model\Country;
use OxidEsales\Eshop\Core\UtilsObject;
use OxidEsales\EshopCommunity\Core\Registry;
use OxidEsales\TestingLibrary\UnitTestCase;

class UserTest extends UnitTestCase
{
    public function tearDown(): void
    {
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('DELETE FROM oxstates WHERE oxid = "unitTestState"');
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('DELETE FROM oxuser WHERE oxid = "unitTestUser"');
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('DELETE FROM oxuser WHERE oxid = "unitExpressTestUser"');

        parent::tearDown();
    }

    public function testGetStateFromAdministrativeArea()
    {
        $expected = "unitTestState";

        $title = "UnitTestState Title";
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('INSERT INTO oxstates (oxid, oxtitle) VALUES ("unitTestState", ?)', array($title));

        $oUser = User::getInstance();
        $result = $oUser->getStateFromAdministrativeArea($title);

        $this->assertEquals($expected, $result);

        $result = $oUser->getStateFromAdministrativeArea("");
        $this->assertFalse($result);
    }

    public function testGetSalByFirstname()
    {
        $oUser = User::getInstance();
        $result = $oUser->getSalByFirstname("TestName - not existant");
        $this->assertFalse($result);

        $expected = "test";
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('INSERT INTO oxuser (oxid, oxusername, oxfname, oxsal) VALUES ("unitTestUser", "unittestuser-sal@example.com", "TestName - existant", ?)', array($expected));

        $result = $oUser->getSalByFirstname("TestName - existant");
        $this->assertEquals($expected, $result);
    }

    /**
     * Prepares request, active view and database for the account tests
     *
     * @param  string     $sEmail
     * @param  bool|array $aExistingAccount false = no account, otherwise [oxpassword, oxrights]
     * @param  bool       $blUserActive
     * @return \OxidEsales\Eshop\Application\Model\FrontendController
     */
    protected function prepareAccountTest($sEmail, $aExistingAccount, $blUserActive = false)
    {
        UtilsObject::resetClassInstances();
        User::destroyInstance();

        $oDb = \OxidEsales\Eshop\Core\DatabaseProvider::getDb();
        $oDb->execute('DELETE FROM oxuser WHERE oxusername = ?', [$sEmail]);
        if ($aExistingAccount !== false) {
            $oDb->execute(
                'INSERT INTO oxuser (oxid, oxshopid, oxusername, oxpassword, oxrights, oxfname) VALUES ("unitExpressTestUser", ?, ?, ?, ?, "Existing")',
                [\OxidEsales\Eshop\Core\Registry::getConfig()->getShopId(), $sEmail, $aExistingAccount[0], $aExistingAccount[1]]
            );
        }

        $aParams = ['shippingContact' => ['emailAddress' => $sEmail]];
        $oRequest = $this->getMockBuilder(\OxidEsales\Eshop\Core\Request::class)->disableOriginalConstructor()->getMock();
        $oRequest->method('getRequestEscapedParameter')->willReturnCallback(function ($sName) use ($aParams) {
            return isset($aParams[$sName]) ? $aParams[$sName] : null;
        });
        Registry::set(\OxidEsales\Eshop\Core\Request::class, $oRequest);

        $oActiveUser = false;
        if ($blUserActive === true) {
            $oActiveUser = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
            $oActiveUser->setId('activeTestUser');
        }
        $oView = $this->getMockBuilder(\OxidEsales\Eshop\Application\Controller\FrontendController::class)->disableOriginalConstructor()->getMock();
        $oView->method('getUser')->willReturn($oActiveUser);
        \OxidEsales\Eshop\Core\Registry::getConfig()->setActiveView($oView);

        return $oView;
    }

    protected function cleanupAccountTest($sEmail)
    {
        \OxidEsales\Eshop\Core\Registry::getConfig()->dropLastActiveView();
        \OxidEsales\Eshop\Core\DatabaseProvider::getDb()->execute('DELETE FROM oxuser WHERE oxusername = ?', [$sEmail]);
        User::destroyInstance();
    }

    public function testCreateMollieUser()
    {
        $oCustomers = $this->getMockBuilder(\Mollie\Api\Resources\Customer::class)
            ->disableOriginalConstructor()
            ->setMethods(['create'])
            ->getMock();
        $oCustomers->id = "test";
        $oCustomers->method('create')->willReturn($oCustomers);

        $oConfig = $this->getMockBuilder(\OxidEsales\Eshop\Core\Config::class)->disableOriginalConstructor()->getMock();
        $oConfig->method('getShopConfVar')->willReturn("token");

        Registry::set(\OxidEsales\Eshop\Core\Config::class, $oConfig);

        $oModule = $this->getMockBuilder(\OxidEsales\Eshop\Core\Module\Module::class)->disableOriginalConstructor()->getMock();
        $oModule->method('getInfo')->willReturn('1.2.3');

        UtilsObject::setClassInstance(\OxidEsales\Eshop\Core\Module\Module::class, $oModule);

        $oMollieApi = $this->getMockBuilder(\Mollie\Api\MollieApiClient::class)->disableOriginalConstructor()->getMock();
        $oMollieApi->customers = $oCustomers;

        UtilsObject::setClassInstance(\Mollie\Api\MollieApiClient::class, $oMollieApi);

        $oUser = $this->getMockBuilder(\OxidEsales\Eshop\Application\Model\User::class)->disableOriginalConstructor()->getMock();

        $oUserHelper = User::getInstance();
        $result = $oUserHelper->createMollieUser($oUser);

        $this->assertNull($result);
    }

    /**
     * @return array
     */
    public function splitStreetProvider()
    {
        return [
            ['Hauptstrasse 5', 'Hauptstrasse', '5'],
            ['Müllerstraße 12', 'Müllerstraße', '12'],
            ['Am Öhrchen 3a', 'Am Öhrchen', '3a'],
            ["Rue de l'Église 7", "Rue de l'Église", '7'],
            ['Straße des 17. Juni 4', 'Straße des 17. Juni', '4'],
            ['Am Ring 12-14', 'Am Ring', '12-14'],
        ];
    }

    /**
     * @dataProvider splitStreetProvider
     * @param  string $sStreetLine
     * @param  string $sExpectedStreet
     * @param  string $sExpectedNumber
     * @return void
     */
    public function testSplitStreet($sStreetLine, $sExpectedStreet, $sExpectedNumber)
    {
        $result = User::getInstance()->splitStreet([$sStreetLine, 'Hinterhaus']);

        $this->assertSame($sExpectedStreet, $result['street']);
        $this->assertSame($sExpectedNumber, $result['number']);
        $this->assertSame('Hinterhaus', $result['addinfo']);
    }

    public function testSplitStreetWithoutNumber()
    {
        $result = User::getInstance()->splitStreet(['10 Downing Street']);

        $this->assertEquals('10 Downing Street', $result['street']);
        $this->assertEquals('', $result['number']);
        $this->assertEquals('', $result['addinfo']);
    }

    public function testGetAddressFieldsFromMollieAddress()
    {
        UtilsObject::resetClassInstances();
        User::destroyInstance();

        $oAddress = (object)[
            'organizationName' => 'Test GmbH',
            'givenName' => 'Max',
            'familyName' => 'Mustermann',
            'streetAndNumber' => 'Hauptstr. 12a',
            'streetAdditional' => '2. OG',
            'postalCode' => '12345',
            'city' => 'Berlin',
            'country' => 'DE',
            'phone' => '+49301234567',
        ];

        $result = User::getInstance()->getAddressFieldsFromMollieAddress($oAddress);

        $this->assertEquals('Test GmbH', $result['company']);
        $this->assertEquals('Max', $result['fname']);
        $this->assertEquals('Mustermann', $result['lname']);
        $this->assertEquals('Hauptstr.', $result['street']);
        $this->assertEquals('12a', $result['streetnr']);
        $this->assertEquals('2. OG', $result['addinfo']);
        $this->assertEquals('12345', $result['zip']);
        $this->assertEquals('Berlin', $result['city']);
        $this->assertEquals('a7c40f631fc920687.20179984', $result['countryid']); // Germany
        $this->assertEquals('', $result['stateid']);
        $this->assertEquals('+49301234567', $result['fon']);
    }

    public function testGetAddressFieldsFromMollieAddressMissingFields()
    {
        $result = User::getInstance()->getAddressFieldsFromMollieAddress((object)['givenName' => 'Max', 'country' => 'DE']);

        $this->assertEquals('', $result['company']);
        $this->assertEquals('', $result['street']);
        $this->assertEquals('', $result['zip']);
        $this->assertEquals('', $result['fon']);
    }

    public function testGetExpressOrderUserExistingCustomerAccount()
    {
        $sEmail = 'expresscustomer@example.com';
        $this->prepareAccountTest($sEmail, ['somepasswordhash', 'user']);

        $oAddress = (object)['email' => $sEmail, 'givenName' => 'Other', 'familyName' => 'Name', 'country' => 'DE'];
        $result = User::getInstance()->getExpressOrderUser($oAddress);

        $this->assertEquals('unitExpressTestUser', $result->getId());
        $this->assertEquals('Existing', $result->oxuser__oxfname->value); // account is not changed

        $this->cleanupAccountTest($sEmail);
    }

    public function testGetExpressOrderUserNewGuest()
    {
        $sEmail = 'expressguest@example.com';
        $this->prepareAccountTest($sEmail, false);

        $oAddress = (object)[
            'email' => $sEmail,
            'givenName' => 'Erika',
            'familyName' => 'Musterfrau',
            'streetAndNumber' => 'Nebenweg 3',
            'postalCode' => '54321',
            'city' => 'Hamburg',
            'country' => 'DE',
        ];
        $result = User::getInstance()->getExpressOrderUser($oAddress);

        $oUser = oxNew(\OxidEsales\Eshop\Application\Model\User::class);
        $this->assertTrue($oUser->load($result->getId()));
        $this->assertEquals($sEmail, $oUser->oxuser__oxusername->value);
        $this->assertEquals('Erika', $oUser->oxuser__oxfname->value);
        $this->assertEquals('Nebenweg', $oUser->oxuser__oxstreet->value);
        $this->assertEquals('3', $oUser->oxuser__oxstreetnr->value);
        $this->assertEquals('', $oUser->oxuser__oxpassword->value);

        $this->cleanupAccountTest($sEmail);
    }

    public function testGetAddressFieldsFromMollieAddressWithoutCountry()
    {
        $result = User::getInstance()->getAddressFieldsFromMollieAddress((object)['email' => 'paypal@example.com']);

        $this->assertSame('', $result['countryid']);
    }

    public function testGetBillingAddressFromMolliePaymentPayPal()
    {
        // PayPal only returns the email address as billing address
        $oPayment = new \stdClass();
        $oPayment->billingAddress = (object)['email' => 'paypal@example.com'];
        $oPayment->shippingAddress = (object)['givenName' => 'Max', 'streetAndNumber' => 'Hauptstr. 1', 'country' => 'DE'];

        $result = User::getInstance()->getBillingAddressFromMolliePayment($oPayment);

        $this->assertEquals('Max', $result->givenName);
        $this->assertEquals('Hauptstr. 1', $result->streetAndNumber);
        $this->assertEquals('paypal@example.com', $result->email);
        $this->assertObjectNotHasAttribute('email', $oPayment->shippingAddress);
    }

    public function testGetBillingAddressFromMolliePayment()
    {
        $oPayment = new \stdClass();
        $oPayment->billingAddress = (object)['email' => 'applepay@example.com', 'givenName' => 'Erika', 'streetAndNumber' => 'Nebenweg 3'];
        $oPayment->shippingAddress = (object)['givenName' => 'Max', 'streetAndNumber' => 'Hauptstr. 1'];

        $this->assertSame($oPayment->billingAddress, User::getInstance()->getBillingAddressFromMolliePayment($oPayment));

        $oPayment->billingAddress = null;
        $this->assertFalse(User::getInstance()->getBillingAddressFromMolliePayment($oPayment));
    }
}
