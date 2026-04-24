<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class Module extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $module = $row->getData('module');
        $file = $row->getData('file');
        
        $badgeClass = 'badge-custom';
        if (strpos($module, 'Magento_') === 0) {
            $badgeClass = 'badge-not-removable';
        } elseif (strpos($file, '/vendor/') !== false) {
            $badgeClass = 'badge-vendor';
        }
        
        $badgeColors = [
            'badge-not-removable' => '#dc3545',
            'badge-vendor' => '#ffc107',
            'badge-custom' => '#17a2b8'
        ];
        
        $color = $badgeColors[$badgeClass] ?? '#6c757d';
        
        return '<span style="background-color: ' . $color . '; color: white; padding: 4px 8px; border-radius: 3px; font-size: 11px; font-weight: bold;">' . 
               $this->escapeHtml($module) . '</span>';
    }
}

