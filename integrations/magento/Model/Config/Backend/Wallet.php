<?php

declare(strict_types=1);

namespace Suawave\Payment\Model\Config\Backend;

use Suawave\Payment\Core\Networks;
use Magento\Framework\App\Config\Value;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

class Wallet extends Value
{
    public function beforeSave()
    {
        $address = trim((string) $this->getValue());
        $this->setValue($address);
        $path = (string) $this->getPath();
        $network = Networks::forField(substr($path, (int) strrpos($path, '/') + 1));
        if ($address !== '' && $network !== null && !Networks::isValidAddress($network, $address)) {
            throw new LocalizedException(new Phrase(
                'The %1 is not a valid address: %2. Check it in your wallet and paste it again.',
                [Networks::walletLabel($network), Networks::addressHint($network)]
            ));
        }
        return parent::beforeSave();
    }
}
