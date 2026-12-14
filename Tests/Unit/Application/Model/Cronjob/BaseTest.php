<?php

namespace Mollie\Payment\Tests\Unit\Application\Model\Cronjob;

use Mollie\Payment\Application\Model\Cronjob\Base;
use OxidEsales\TestingLibrary\UnitTestCase;

class BaseTest extends UnitTestCase
{
    public function testStartCronjob()
    {
        $oCronjob = new Base();
        $result = $oCronjob->startCronjob();

        $this->assertFalse($result);
    }

    public function testStartCronjobError()
    {
        // an error in one cronjob must not stop the following cronjobs
        $oCronjob = $this->getMockBuilder(Base::class)->setMethods(['handleCronjob'])->getMock();
        $oCronjob->method('handleCronjob')->willThrowException(new \Error('Test-Error'));

        $this->assertFalse($oCronjob->startCronjob());
    }
}
