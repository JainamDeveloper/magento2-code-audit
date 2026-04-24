<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class Run extends \Magento\Backend\App\Action
{
    protected $scanner;
    protected $jsonHelper;
    protected $session;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\Scanner $scanner,
        \Magento\Framework\Json\Helper\Data $jsonHelper,
        \Magento\Backend\Model\Session $session
    ) {
        parent::__construct($context);
        $this->scanner = $scanner;
        $this->jsonHelper = $jsonHelper;
        $this->session = $session;
    }

    public function execute()
    {
        $module = $this->getRequest()->getParam('module', 'all');
        
        try {
            $results = $this->scanner->scanModule($module);

            // Sort results by severity (Critical > High > Medium > Low)
            $severityOrder = [
                'Critical' => 4,
                'CRITICAL' => 4,
                'High'     => 3,
                'HIGH'     => 3,
                'Medium'   => 2,
                'MEDIUM'   => 2,
                'Low'      => 1,
                'LOW'      => 1
            ];

            usort($results, function ($a, $b) use ($severityOrder) {
                $aVal = $severityOrder[$a['severity']] ?? 0;
                $bVal = $severityOrder[$b['severity']] ?? 0;

                if ($aVal === $bVal) {
                    // Fallback: sort by category then file then line
                    $catCmp = strcmp((string)$a['category'], (string)$b['category']);
                    if ($catCmp !== 0) {
                        return $catCmp;
                    }
                    $fileCmp = strcmp((string)$a['file'], (string)$b['file']);
                    if ($fileCmp !== 0) {
                        return $fileCmp;
                    }
                    return (int)$a['line'] <=> (int)$b['line'];
                }

                return $bVal <=> $aVal;
            });
            
            // Store results in session for export
            $this->session->setAuditResults($results);

            return $this->resultFactory->create(ResultFactory::TYPE_JSON)->setData([
                'success' => true,
                'data' => $results,
                'count' => count($results)
            ]);
        } catch (\Exception $e) {
            return $this->resultFactory->create(ResultFactory::TYPE_JSON)->setData([
                'success' => false,
                'message' => $e->getMessage()
            ]);
        }
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::audit');
    }
}

