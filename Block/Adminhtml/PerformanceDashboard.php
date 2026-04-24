<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml;

class PerformanceDashboard extends \Magento\Backend\Block\Template
{
    protected $formKey;

    public function __construct(
        \Magento\Backend\Block\Template\Context $context,
        \Magento\Framework\Data\Form\FormKey $formKey,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->formKey = $formKey;
    }

    public function getAjaxUrl()
    {
        return $this->getUrl('*/*/performancemonitor');
    }

    public function getFormKey()
    {
        return $this->formKey->getFormKey();
    }
}

