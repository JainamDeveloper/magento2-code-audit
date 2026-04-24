<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class ModuleType extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $type = $row->getData('module_type');
        $colors = [
            'core' => '#dc3545',
            'vendor' => '#ffc107',
            'custom' => '#17a2b8'
        ];
        $labels = [
            'core' => __('Core Magento'),
            'vendor' => __('Third-Party/Vendor'),
            'custom' => __('Custom Module')
        ];
        
        $color = $colors[$type] ?? '#6c757d';
        $label = $labels[$type] ?? $type;
        
        return '<span style="background-color: ' . $color . '; color: white; padding: 4px 8px; border-radius: 3px; font-size: 11px; font-weight: bold;">' . 
               $this->escapeHtml($label) . '</span>';
    }
}

