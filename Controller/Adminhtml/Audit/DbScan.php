<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class DbScan extends \Magento\Backend\App\Action
{
    protected $dbScanner;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\DbScanner $dbScanner
    ) {
        parent::__construct($context);
        $this->dbScanner = $dbScanner;
    }

    public function execute()
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        
        try {
            // Validate request
            if (!$this->getRequest()->isPost()) {
                return $result->setData([
                    'success' => false,
                    'message' => 'Invalid request method. POST required.'
                ]);
            }

            $results = $this->dbScanner->scan();
            $recommendations = $this->dbScanner->getPreventionRecommendations();

            return $result->setData([
                'success' => true,
                'data' => $results,
                'recommendations' => $recommendations,
                'count' => count($results)
            ]);
        } catch (\Exception $e) {
            $errorMessage = 'An error occurred while scanning the database: ' . $e->getMessage();
            
            // Include file and line in development mode
            if ($this->_objectManager->get(\Magento\Framework\App\State::class)->getMode() !== \Magento\Framework\App\State::MODE_PRODUCTION) {
                $errorMessage .= ' (File: ' . $e->getFile() . ', Line: ' . $e->getLine() . ')';
            }
            
            return $result->setData([
                'success' => false,
                'message' => $errorMessage
            ]);
        }
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::audit');
    }
}

