<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class RemovalExplanation extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $explanation = $row->getData('removal_explanation');
        return '<span style="font-size: 11px; color: #666;">' . $this->escapeHtml($explanation) . '</span>';
    }
}

