<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class Schedule extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $schedule = $row->getData('schedule');
        return '<span style="background-color: #6c757d; color: white; padding: 4px 8px; border-radius: 3px; font-family: monospace; font-size: 11px;">' . 
               $this->escapeHtml($schedule) . '</span>';
    }
}

