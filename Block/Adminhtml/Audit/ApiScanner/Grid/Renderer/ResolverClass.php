<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class ResolverClass extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $class = $row->getData('resolver_class');
        if (!$class) {
            return '<small>' . __('No resolver specified') . '</small>';
        }
        return '<code style="font-size: 10px;">' . $this->escapeHtml($class) . '</code>';
    }
}

