<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class FileIntegrityScan extends \Magento\Backend\App\Action
{
    protected $fileIntegrityScanner;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\FileIntegrityScanner $fileIntegrityScanner
    ) {
        parent::__construct($context);
        $this->fileIntegrityScanner = $fileIntegrityScanner;
    }

    public function execute()
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $action = $this->getRequest()->getParam('action', 'compare');

        try {
            if ($action === 'scan') {
                // Create/update baseline
                $scanResults = $this->fileIntegrityScanner->scanFiles();
                return $result->setData([
                    'success' => true,
                    'action' => 'scan',
                    'data' => $scanResults,
                    'message' => 'Baseline created successfully. ' . $scanResults['total_files'] . ' files scanned.'
                ]);
            } elseif ($action === 'compare') {
                // Compare with baseline
                $compareResults = $this->fileIntegrityScanner->compareWithBaseline();
                
                if (isset($compareResults['error'])) {
                    return $result->setData([
                        'success' => false,
                        'message' => $compareResults['error']
                    ]);
                }

                return $result->setData([
                    'success' => true,
                    'action' => 'compare',
                    'data' => $compareResults
                ]);
            } elseif ($action === 'baseline_info') {
                // Get baseline info
                $baselineInfo = $this->fileIntegrityScanner->getBaselineInfo();
                return $result->setData([
                    'success' => true,
                    'action' => 'baseline_info',
                    'data' => $baselineInfo
                ]);
            } else {
                return $result->setData([
                    'success' => false,
                    'message' => 'Invalid action. Use "scan" or "compare".'
                ]);
            }
        } catch (\Exception $e) {
            $errorMessage = 'An error occurred: ' . $e->getMessage();
            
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

