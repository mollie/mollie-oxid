<?php

namespace Mollie\Payment\Tests\Unit\Application\Model\Payment;

use Mollie\Payment\Application\Helper\Payment;
use Mollie\Payment\Application\Model\Payment\ApplePay;
use Mollie\Payment\Application\Model\Payment\GooglePay;
use OxidEsales\TestingLibrary\UnitTestCase;

class GooglePayTest extends UnitTestCase
{
    public function testGooglePayIsExpressOnly()
    {
        $oPayment = new GooglePay();

        $this->assertEquals('molliegooglepay', $oPayment->getOxidPaymentId());
        $this->assertEquals('googlepay', $oPayment->getMolliePaymentCode());
        $this->assertEquals('googlepay', $oPayment->getExpressWallet());
        $this->assertTrue($oPayment->isExpressOnly());
    }

    public function testRegularMethodIsNotExpressOnly()
    {
        $this->assertFalse((new ApplePay())->isExpressOnly());
    }

    public function testGooglePayIsRegistered()
    {
        Payment::destroyInstance();

        $this->assertInstanceOf(GooglePay::class, Payment::getInstance()->getMolliePaymentModel('molliegooglepay'));
        $this->assertArrayHasKey('molliegooglepay', Payment::getInstance()->getMolliePaymentMethods());

        Payment::destroyInstance();
    }
}
