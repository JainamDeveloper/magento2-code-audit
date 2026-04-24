<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner;

use Magento\Backend\Block\Template\Context;
use Anvayapravaha\CodeAudit\Model\ApiScanner as ApiScannerModel;

class Index extends \Magento\Backend\Block\Template
{
    protected $apiScanner;

    public function __construct(
        Context $context,
        ApiScannerModel $apiScanner,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->apiScanner = $apiScanner;
        $this->setData('api_scanner', $apiScanner);
    }

    /**
     * Get caching implementation guide
     *
     * @return array
     */
    public function getCachingGuide()
    {
        return $this->apiScanner->getCachingGuide();
    }
}

