<?php

declare(strict_types=1);

namespace Magento\Framework {
    if (!interface_exists(UrlInterface::class, false)) {
        interface UrlInterface
        {
            public const URL_TYPE_LINK = 'link';
        }
    }

    if (!class_exists(Phrase::class, false)) {
        class Phrase
        {
            public function __construct(private string $text, private array $arguments = [])
            {
            }

            public function render(): string
            {
                return __($this->text, ...$this->arguments);
            }

            public function __toString(): string
            {
                return $this->render();
            }
        }
    }
}

namespace Magento\Framework\Exception {
    if (!class_exists(LocalizedException::class, false)) {
        class LocalizedException extends \Exception
        {
            public function __construct(\Magento\Framework\Phrase $phrase)
            {
                parent::__construct($phrase->render());
            }
        }
    }
}

namespace Magento\Store\Model {
    if (!interface_exists(StoreManagerInterface::class, false)) {
        interface StoreManagerInterface
        {
            public function getStore($storeId = null);
        }
    }
}

namespace Magento\Quote\Api\Data {
    if (!interface_exists(PaymentInterface::class, false)) {
        interface PaymentInterface
        {
            public const KEY_ADDITIONAL_DATA = 'additional_data';
        }
    }
}

namespace Magento\Payment\Observer {
    if (!class_exists(AbstractDataAssignObserver::class, false)) {
        abstract class AbstractDataAssignObserver implements \Magento\Framework\Event\ObserverInterface
        {
            public const METHOD_CODE = 'method';
            public const DATA_CODE = 'data';
            public const MODEL_CODE = 'payment_model';

            protected function readDataArgument(\Magento\Framework\Event\Observer $observer)
            {
                return $observer->getEvent()->getData(self::DATA_CODE);
            }

            protected function readPaymentModelArgument(\Magento\Framework\Event\Observer $observer)
            {
                return $observer->getEvent()->getData(self::MODEL_CODE);
            }
        }
    }
}

namespace Magento\Checkout\Model {
    if (!interface_exists(ConfigProviderInterface::class, false)) {
        interface ConfigProviderInterface
        {
            public function getConfig();
        }
    }
}

namespace Magento\Framework\View\Asset {
    if (!class_exists(Repository::class, false)) {
        class Repository
        {
            public function getUrlWithParams($fileId, array $params)
            {
                return 'https://shop.example/static/frontend/' . str_replace('::', '/', $fileId);
            }
        }
    }
}

namespace Magento\Framework\App {
    if (!class_exists(ResourceConnection::class, false)) {
        class ResourceConnection
        {
            public function getConnection()
            {
                return null;
            }

            public function getTableName(string $name): string
            {
                return $name;
            }
        }
    }
}

namespace Magento\Framework\App\Config {
    if (!class_exists(Value::class, false)) {
        class Value extends \Magento\Framework\Model\AbstractModel
        {
            protected $_eventPrefix = 'config_data';
            protected $_eventObject = 'config_data';
            protected $_config;
            protected $cacheTypeList;

            public function getValue()
            {
                return $this->getData('value');
            }

            public function setValue($value)
            {
                return $this->setData('value', $value);
            }

            public function getPath()
            {
                return $this->getData('path');
            }

            public function beforeSave()
            {
                return $this;
            }
        }
    }
}

namespace Magento\Framework\Data\Form\Element {
    if (!class_exists(AbstractElement::class, false)) {
        class AbstractElement extends \Magento\Framework\DataObject
        {
            public function getLegend()
            {
                return $this->getData('legend');
            }

            public function setLegend($legend)
            {
                return $this->setData('legend', $legend);
            }
        }
    }
}

namespace Magento\Backend\Block {
    if (!class_exists(AbstractBlock::class, false)) {
        class AbstractBlock extends \Magento\Framework\View\Element\AbstractBlock
        {
            protected $_authorization;
        }
    }
}

namespace Magento\Config\Block\System\Config\Form {
    if (!class_exists(Fieldset::class, false)) {
        class Fieldset extends \Magento\Backend\Block\AbstractBlock
        {
            protected $_authSession;
            protected $_jsHelper;
            protected $isCollapsedDefault = false;
            private $secureRenderer;

            public function render(\Magento\Framework\Data\Form\Element\AbstractElement $element)
            {
                return '<legend>' . $element->getLegend() . '</legend>';
            }

            public function getViewFileUrl($fileId, array $params = [])
            {
                return 'https://shop.example/static/adminhtml/' . str_replace('::', '/', $fileId);
            }

            public function escapeUrl($value)
            {
                return htmlspecialchars((string) $value, ENT_QUOTES);
            }

            public function escapeHtml($value)
            {
                return htmlspecialchars((string) $value, ENT_QUOTES);
            }
        }
    }
}

namespace Magento\Framework\Setup {
    if (!interface_exists(ModuleDataSetupInterface::class, false)) {
        interface ModuleDataSetupInterface
        {
            public function getConnection();

            public function getTable($tableName);
        }
    }
}

namespace Magento\Framework\Setup\Patch {
    if (!interface_exists(DataPatchInterface::class, false)) {
        interface DataPatchInterface
        {
            public static function getDependencies();

            public function getAliases();

            public function apply();
        }
    }
}
