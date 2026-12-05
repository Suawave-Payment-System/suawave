<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Magento\Framework\Notification\MessageInterface;

class TestModeNotice implements MessageInterface
{
    public function __construct(
        private readonly Config $config
    ) {
    }

    public function getIdentity()
    {
        return 'suawave_test_mode_on';
    }

    public function isDisplayed()
    {
        return $this->config->testMode();
    }

    public function getText()
    {
        return (string) __(
            'Suawave test mode is on: checkout uses %1 with mock chains and no real money, and live payments are refused. Turn it off under Stores > Configuration > Sales > Payment Methods > Suawave payments before taking real payments.',
            Config::TEST_BASE_URL
        );
    }

    public function getSeverity()
    {
        return self::SEVERITY_MAJOR;
    }
}
