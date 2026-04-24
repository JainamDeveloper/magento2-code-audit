<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class ServiceClass extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $class = $row->getData('service_class');
        $method = $row->getData('service_method');
        return '<code style="font-size: 10px;">' . 
               $this->escapeHtml($class) . '<br>::' . 
               $this->escapeHtml($method) . '()</code>';
    }
}

