<?php

declare(strict_types=1);

namespace Suawave\Payment\Model;

use Suawave\Payment\Core\PublicKeyProviderInterface;
use Magento\Framework\Notification\MessageInterface;

class SetupNotice implements MessageInterface
{
    private ?string $text = null;

    public function __construct(
        private readonly Config $config,
        private readonly PublicKeyProviderInterface $keys
    ) {
    }

    public function getIdentity()
    {
        return 'suawave_setup_incomplete';
    }

    public function isDisplayed()
    {
        return $this->problem() !== '';
    }

    public function getText()
    {
        return $this->problem();
    }

    public function getSeverity()
    {
        return self::SEVERITY_MAJOR;
    }

    private function problem(): string
    {
        if ($this->text !== null) {
            return $this->text;
        }
        $this->text = '';
        if (!$this->config->isActive()) {
            return $this->text;
        }
        if ($this->config->coins() === []) {
            $this->text = (string) __(
                'Suawave payments is enabled but has no wallet, so customers do not see it. Paste your wallet address under Stores > Configuration > Sales > Payment Methods > Suawave payments.'
            );
        } elseif ($this->keys->pinned() === '') {
            $this->text = (string) __(
                'Suawave payments is hidden at checkout: the signing key could not be fetched from %1 yet. The module retries by itself; check that this server can reach that address.',
                $this->config->baseUrl()
            );
        }
        return $this->text;
    }
}
