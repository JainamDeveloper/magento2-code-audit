<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class ClassMethod extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $instance = $row->getData('instance');
        $method = $row->getData('method');
        return '<code style="font-size: 10px;">' . 
               $this->escapeHtml($instance) . '<br>::' . 
               $this->escapeHtml($method) . '()</code>';
    }
}

