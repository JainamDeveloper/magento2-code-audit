<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

class PerformanceDashboard extends \Magento\Backend\App\Action
{
    protected $resultPageFactory;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Magento\Framework\View\Result\PageFactory $resultPageFactory
    ) {
        parent::__construct($context);
        $this->resultPageFactory = $resultPageFactory;
    }

    public function execute()
    {
        $resultPage = $this->resultPageFactory->create();
        $resultPage->setActiveMenu('Anvayapravaha_CodeAudit::audit');
        $resultPage->getConfig()->getTitle()->prepend(__('Real-Time Performance Dashboard'));
        return $resultPage;
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::audit');
    }
}

