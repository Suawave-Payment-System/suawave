<?php

declare(strict_types=1);

namespace Suawave\Payment\Test\Unit;

use Suawave\Payment\Model\Config;
use Magento\Framework\App\Config\ScopeConfigInterface;

final class ShopConfig implements ScopeConfigInterface
{
    public const TRON = 'TBGHBoMgSxw5vqEJnHCNtkwwjeuUvAR7RK';
    public const EVM = '0x5aAeb6053F3E94C9b9A09f33669435E7Ef1BeAed';

    public function __construct(public array $values)
    {
    }

    public static function config(array $values, string $baseUrl = 'https://shop.example/'): Config
    {
        $prefixed = [];
        foreach ($values as $field => $value) {
            $prefixed['payment/suawave/' . $field] = $value;
        }
        return new Config(new self($prefixed), new StoreStub($baseUrl));
    }

    public function getValue($path, $scopeType = 'default', $scopeCode = null)
    {
        return $this->values[$path] ?? null;
    }
}
