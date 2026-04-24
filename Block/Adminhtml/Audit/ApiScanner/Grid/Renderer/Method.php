<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class Method extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $method = strtolower($row->getData('method'));
        $colors = [
            'get' => '#61affe',
            'post' => '#49cc90',
            'put' => '#fca130',
            'delete' => '#f93e3e'
        ];
        $color = $colors[$method] ?? '#6c757d';
        
        return '<span style="background-color: ' . $color . '; color: white; padding: 4px 8px; border-radius: 3px; font-family: monospace; font-size: 10px; font-weight: bold;">' . 
               $this->escapeHtml($row->getData('method')) . '</span>';
    }
}

