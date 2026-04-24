<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class CachingStatus extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $cachingStatus = $row->getData('caching_status');
        
        // Fallback to has_caching if caching_status not available
        if (!$cachingStatus) {
            $caching = $row->getData('has_caching');
            if (is_array($caching) && isset($caching['has_caching']) && $caching['has_caching']) {
                $cachingStatus = 'cached';
            } else {
                $cachingStatus = 'not_cached';
            }
        }
        
        if ($cachingStatus === 'cached') {
            return '<span style="background-color: #28a745; color: white; padding: 4px 8px; border-radius: 3px; font-size: 11px; font-weight: bold;">' . 
                   __('Cached') . '</span>';
        } else {
            return '<span style="background-color: #dc3545; color: white; padding: 4px 8px; border-radius: 3px; font-size: 11px; font-weight: bold;">' . 
                   __('Not Cached') . '</span>';
        }
    }
}

