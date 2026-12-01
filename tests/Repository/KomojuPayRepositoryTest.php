<?php

namespace Tests\Komoju42\Repository;

use PHPUnit\Framework\TestCase;
use Plugin\Komoju42\Entity\KomojuPay;
use Plugin\Komoju42\Repository\KomojuPayRepository;

class KomojuPayRepositoryTest extends TestCase
{
    public function testEnabledMethodNamesComeFromEnabledMethodsOnly()
    {
        $repository = $this->getMockBuilder(KomojuPayRepository::class)
            ->disableOriginalConstructor()->onlyMethods(['findBy'])->getMock();
        $repository->expects($this->once())->method('findBy')->with(['enabled' => true])
            ->willReturn([(new KomojuPay())->setName('konbini'), (new KomojuPay())->setName('paypay')]);

        $this->assertSame(['konbini', 'paypay'], $repository->getEnabledMethodsString());
    }
}
