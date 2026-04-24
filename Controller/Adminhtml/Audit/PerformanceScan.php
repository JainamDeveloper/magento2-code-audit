<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class PerformanceScan extends \Magento\Backend\App\Action
{
    protected $performanceScanner;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\PerformanceScanner $performanceScanner
    ) {
        parent::__construct($context);
        $this->performanceScanner = $performanceScanner;
    }

    public function execute()
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $scanType = $this->getRequest()->getParam('scan_type', 'code');
        $module = $this->getRequest()->getParam('module', 'all');

        try {
            $results = [];
            $recommendations = $this->performanceScanner->getRecommendations();

            if ($scanType === 'code' || $scanType === 'all') {
                $codeResults = $this->performanceScanner->scanCode($module);
                $results = array_merge($results, $codeResults);
            }

            if ($scanType === 'database' || $scanType === 'all') {
                $dbResults = $this->performanceScanner->scanDatabase();
                $results = array_merge($results, $dbResults);
            }

            if ($scanType === 'filesystem' || $scanType === 'all') {
                $fsResults = $this->performanceScanner->scanFileSystem();
                $results = array_merge($results, $fsResults);
            }

            // Sort by severity
            usort($results, function($a, $b) {
                $severityMap = ['Critical' => 4, 'High' => 3, 'Medium' => 2, 'Low' => 1];
                $aSev = $severityMap[$a['severity']] ?? 0;
                $bSev = $severityMap[$b['severity']] ?? 0;
                return $bSev <=> $aSev;
            });

            return $result->setData([
                'success' => true,
                'data' => $results,
                'recommendations' => $recommendations,
                'count' => count($results)
            ]);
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

