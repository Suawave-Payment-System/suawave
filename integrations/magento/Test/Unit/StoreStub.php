<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Magento\Store\Model\StoreManagerInterface;

final class StoreStub implements StoreManagerInterface
{
    public function __construct(public string $baseUrl = 'https://shop.example/', public int $id = 1)
    {
    }

    public function getStore($storeId = null)
    {
        return $this;
    }

    public function getId()
    {
        return $this->id;
    }

    public function getStoreId()
    {
        return $this->id;
    }

    public function getBaseUrl($type = 'link', $secure = null)
    {
        return $this->baseUrl;
    }
}
