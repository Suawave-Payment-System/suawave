<?php

declare(strict_types=1);

namespace Suawave\Payment\Block\Adminhtml\System\Config;

use Suawave\Payment\Model\Ui\ConfigProvider;
use Magento\Framework\Data\Form\Element\AbstractElement;

class Fieldset extends \Magento\Config\Block\System\Config\Form\Fieldset
{
    public function render(AbstractElement $element)
    {
        $logo = '<img src="' . $this->escapeUrl($this->getViewFileUrl(ConfigProvider::LOGO)) . '"'
            . ' alt="Suawave" height="20" style="vertical-align:middle;margin-right:8px"/>';
        $element->setLegend($logo . $this->escapeHtml((string) $element->getLegend()));
        return parent::render($element);
    }
}
