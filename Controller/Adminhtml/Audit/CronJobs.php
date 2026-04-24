<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

class CronJobs extends \Magento\Backend\App\Action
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
        $resultPage->setActiveMenu('Anvayapravaha_CodeAudit::security_tools');
        $resultPage->getConfig()->getTitle()->prepend(__('Cron Jobs Manager'));
        return $resultPage;
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::cron_jobs');
    }
}

