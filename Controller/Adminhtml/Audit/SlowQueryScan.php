<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class SlowQueryScan extends \Magento\Backend\App\Action
{
    protected $slowQueryScanner;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\SlowQueryScanner $slowQueryScanner
    ) {
        parent::__construct($context);
        $this->slowQueryScanner = $slowQueryScanner;
    }

    public function execute()
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        try {
            $scanResults = $this->slowQueryScanner->scan();
            
            return $result->setData([
                'success' => true,
                'data' => $scanResults
            ]);
        } catch (\Exception $e) {
            return $result->setData([
                'success' => false,
                'message' => 'Error scanning slow queries: ' . $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::audit');
    }
}

