<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class PerformanceMonitor extends \Magento\Backend\App\Action
{
    protected $performanceMonitor;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\PerformanceMonitor $performanceMonitor
    ) {
        parent::__construct($context);
        $this->performanceMonitor = $performanceMonitor;
    }

    public function execute()
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $action = $this->getRequest()->getParam('action', 'metrics');

        try {
            if ($action === 'metrics') {
                $metrics = $this->performanceMonitor->getRealTimeMetrics();
                // Store metrics to history
                $this->performanceMonitor->storeMetricsToHistory();
                return $result->setData([
                    'success' => true,
                    'data' => $metrics
                ]);
            } elseif ($action === 'url_scan') {
                $url = $this->getRequest()->getParam('url', '');
                if (empty($url)) {
                    return $result->setData([
                        'success' => false,
                        'message' => 'URL parameter is required'
                    ]);
                }
                $urlMetrics = $this->performanceMonitor->getUrlPerformanceMetrics($url);
                return $result->setData([
                    'success' => true,
                    'data' => $urlMetrics
                ]);
            } elseif ($action === 'identify_page') {
                $url = $this->getRequest()->getParam('url', '');
                if (empty($url)) {
                    return $result->setData([
                        'success' => false,
                        'message' => 'URL parameter is required'
                    ]);
                }
                $pageInfo = $this->performanceMonitor->identifyPageType($url);
                return $result->setData([
                    'success' => true,
                    'data' => $pageInfo
                ]);
            } elseif ($action === 'history') {
                $minutes = (int)$this->getRequest()->getParam('minutes', 60);
                $history = $this->performanceMonitor->getPerformanceHistory($minutes);
                return $result->setData([
                    'success' => true,
                    'data' => $history
                ]);
            } else {
                return $result->setData([
                    'success' => false,
                    'message' => 'Invalid action'
                ]);
            }
        } catch (\Exception $e) {
            $errorMessage = 'Error: ' . $e->getMessage();
            if (strpos($e->getMessage(), 'Argument') !== false && strpos($e->getMessage(), 'Curl') !== false) {
                $errorMessage .= '. Please run: php bin/magento cache:flush && rm -rf generated/code';
            }
            return $result->setData([
                'success' => false,
                'message' => $errorMessage,
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
        }
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::audit');
    }
}

