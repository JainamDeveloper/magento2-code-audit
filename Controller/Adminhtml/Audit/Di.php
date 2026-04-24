<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\Controller\ResultFactory;

class Di extends \Magento\Backend\App\Action
{
    /**
     * @var \Anvayapravaha\CodeAudit\Model\DiScanner
     */
    protected $diScanner;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Anvayapravaha\CodeAudit\Model\DiScanner $diScanner
    ) {
        parent::__construct($context);
        $this->diScanner = $diScanner;
    }

    public function execute()
    {
        $module = $this->getRequest()->getParam('module', 'all');

        try {
            $results = $this->diScanner->scan($module);

            return $this->resultFactory->create(ResultFactory::TYPE_JSON)->setData([
                'success' => true,
                'data'    => $results,
                'count'   => count($results)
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


