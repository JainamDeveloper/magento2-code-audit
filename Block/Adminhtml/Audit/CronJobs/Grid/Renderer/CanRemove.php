<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class CanRemove extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $canRemove = $row->getData('can_remove');
        if ($canRemove) {
            return '<span style="background-color: #28a745; color: white; padding: 4px 8px; border-radius: 3px; font-size: 11px; font-weight: bold;">' . 
                   __('Yes') . '</span>';
        } else {
            return '<span style="background-color: #dc3545; color: white; padding: 4px 8px; border-radius: 3px; font-size: 11px; font-weight: bold;">' . 
                   __('No') . '</span>';
        }
    }
}

