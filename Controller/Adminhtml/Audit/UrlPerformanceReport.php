<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class UrlPerformanceReport extends \Magento\Backend\App\Action
{
    protected $urlTracker;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\UrlPerformanceTracker $urlTracker
    ) {
        parent::__construct($context);
        $this->urlTracker = $urlTracker;
    }

    public function execute()
    {
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $action = $this->getRequest()->getParam('action', 'report');

        try {
            if ($action === 'report') {
                $filters = [
                    'min_visits' => (int)$this->getRequest()->getParam('min_visits', 0),
                    'min_response_time' => (float)$this->getRequest()->getParam('min_response_time', 0),
                    'page_type' => $this->getRequest()->getParam('page_type', ''),
                    'search' => $this->getRequest()->getParam('search', '')
                ];
                
                $report = $this->urlTracker->getUrlPerformanceReport($filters);
                
                return $result->setData([
                    'success' => true,
                    'data' => $report
                ]);
            } elseif ($action === 'details') {
                $url = $this->getRequest()->getParam('url', '');
                if (empty($url)) {
                    return $result->setData([
                        'success' => false,
                        'message' => 'URL parameter is required'
                    ]);
                }
                
                $details = $this->urlTracker->getUrlDetails($url);
                
                return $result->setData([
                    'success' => true,
                    'data' => $details
                ]);
            } else {
                return $result->setData([
                    'success' => false,
                    'message' => 'Invalid action'
                ]);
            }
        } catch (\Exception $e) {
            return $result->setData([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ]);
        }
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::audit');
    }
}

