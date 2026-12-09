<?php

namespace Mollie\Payment\Tests\Unit\extend\Application\Controller;

use Mollie\Payment\Application\Controller\MollieExpress;
use OxidEsales\Eshop\Application\Controller\ThankYouController;
use OxidEsales\Eshop\Application\Model\Basket;
use OxidEsales\Eshop\Application\Model\BasketReservation;
use OxidEsales\Eshop\Core\Registry;
use OxidEsales\Eshop\Core\Utils;
use OxidEsales\TestingLibrary\UnitTestCase;

class ThankYouControllerTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // order of the test does not exist, the thankyou page redirects to the start page then
        $oUtils = $this->getMockBuilder(Utils::class)->disableOriginalConstructor()->setMethods(['redirect'])->getMock();
        Registry::set(Utils::class, $oUtils);
    }

    /**
     * Returns the module extension of the thankyou controller
     * The test database keeps the module class chain of its last module activation (the testing library does not
     * activate an already active module again), so the parent class is created here if the chain does not contain it yet
     *
     * @return \Mollie\Payment\extend\Application\Controller\ThankYouController
     */
    protected function getController()
    {
        oxNew(ThankYouController::class); // builds the module class chain
        $sParentClass = 'Mollie\Payment\extend\Application\Controller\ThankYouController_parent';
        if (!class_exists($sParentClass, false)) {
            class_alias(ThankYouController::class, $sParentClass);
        }
        return new \Mollie\Payment\extend\Application\Controller\ThankYouController();
    }

    protected function tearDown(): void
    {
        Registry::getSession()->deleteVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE);
        Registry::getSession()->delBasket();

        parent::tearDown();
    }

    public function testInitRestoresBasketAfterExpressPurchaseOnDetailsPage()
    {
        $oBasketToRestore = oxNew(Basket::class);
        $oBasketToRestore->setCardMessage('basket of the customer');
        Registry::getSession()->setVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE, serialize($oBasketToRestore));

        $this->getController()->init();

        $this->assertEquals('basket of the customer', Registry::getSession()->getBasket()->getCardMessage());
        $this->assertNull(Registry::getSession()->getVariable(MollieExpress::SESSION_RESTORE_BASKET_VARIABLE));
    }

    public function testInitWithoutBasketToRestore()
    {
        $oBasket = oxNew(Basket::class);
        $oBasket->setCardMessage('bought basket');
        Registry::getSession()->setBasket($oBasket);

        $this->getController()->init();

        $this->assertEquals('', (string)Registry::getSession()->getBasket()->getCardMessage());
    }

    /**
     * @param  bool $blReservationEnabled
     * @return void
     */
    protected function runRestoreSavedBasket($blReservationEnabled)
    {
        $this->setConfigParam('blPsBasketReservationEnabled', $blReservationEnabled);

        $oBasket = $this->getMockBuilder(Basket::class)->disableOriginalConstructor()->setMethods(['calculateBasket'])->getMock();
        $oBasket->expects($this->once())->method('calculateBasket')->with(true); // saves the basket of the user again

        $oReservation = $this->getMockBuilder(BasketReservation::class)->disableOriginalConstructor()->setMethods(['reserveBasket'])->getMock();
        $oReservation->expects($blReservationEnabled ? $this->once() : $this->never())->method('reserveBasket')->with($oBasket);

        $oSession = Registry::getSession();
        $oProperty = new \ReflectionProperty(get_class($oSession), '_oBasketReservations');
        $oProperty->setAccessible(true);
        $oPrevious = $oProperty->getValue($oSession);
        $oProperty->setValue($oSession, $oReservation);

        $oController = $this->getController();
        $oMethod = new \ReflectionMethod($oController, 'mollieRestoreSavedBasket');
        $oMethod->setAccessible(true);
        $oMethod->invoke($oController, $oBasket);

        $oProperty->setValue($oSession, $oPrevious);
    }

    public function testMollieRestoreSavedBasket()
    {
        $this->runRestoreSavedBasket(false);
    }

    public function testMollieRestoreSavedBasketWithReservations()
    {
        $this->runRestoreSavedBasket(true);
    }
}
