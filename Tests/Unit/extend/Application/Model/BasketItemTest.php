<?php

namespace Mollie\Payment\Tests\Unit\extend\Application\Model;

use Mollie\Payment\Application\Model\Cronjob\FinishOrders;
use Mollie\Payment\Application\Model\ExpressOrderCreator;
use OxidEsales\Eshop\Application\Model\BasketItem;
use OxidEsales\Eshop\Core\DatabaseProvider;
use OxidEsales\Eshop\Core\Exception\NoArticleException;
use OxidEsales\TestingLibrary\UnitTestCase;

class BasketItemTest extends UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        FinishOrders::mollieSetFinishingOrder(false); // the product check is skipped while orders are finished, too

        DatabaseProvider::getDb()->execute("INSERT INTO oxarticles (OXID, OXSHOPID, OXACTIVE, OXTITLE) VALUES ('mollieinactivetest', 1, 0, 'Inactive article')");
    }

    protected function tearDown(): void
    {
        $this->setCreatingExpressOrder(false);
        DatabaseProvider::getDb()->execute("DELETE FROM oxarticles WHERE OXID = 'mollieinactivetest'");

        parent::tearDown();
    }

    /**
     * @param  bool $blCreatingOrder
     * @return void
     */
    protected function setCreatingExpressOrder($blCreatingOrder)
    {
        $oProperty = new \ReflectionProperty(ExpressOrderCreator::class, 'blCreatingOrder');
        $oProperty->setAccessible(true);
        $oProperty->setValue(null, $blCreatingOrder);
    }

    /**
     * @return \Mollie\Payment\extend\Application\Model\BasketItem
     */
    protected function getBasketItem()
    {
        oxNew(BasketItem::class); // builds the module class chain
        $sParentClass = 'Mollie\Payment\extend\Application\Model\BasketItem_parent';
        if (!class_exists($sParentClass, false)) {
            class_alias(BasketItem::class, $sParentClass);
        }
        return new \Mollie\Payment\extend\Application\Model\BasketItem();
    }

    public function testGetArticleChecksVisibility()
    {
        $this->expectException(NoArticleException::class);

        $this->getBasketItem()->getArticle(true, 'mollieinactivetest');
    }

    public function testGetArticleWhileCreatingExpressOrder()
    {
        $this->setCreatingExpressOrder(true);

        $oArticle = $this->getBasketItem()->getArticle(true, 'mollieinactivetest');

        $this->assertEquals('mollieinactivetest', $oArticle->getId());
    }
}
