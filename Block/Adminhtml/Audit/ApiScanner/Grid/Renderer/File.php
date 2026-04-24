<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer;

use Magento\Backend\Block\Widget\Grid\Column\Renderer\AbstractRenderer;
use Magento\Framework\DataObject;

class File extends AbstractRenderer
{
    public function render(DataObject $row)
    {
        $file = $row->getData('file_relative');
        return '<code style="font-size: 10px;">' . $this->escapeHtml($file) . '</code>';
    }
}

