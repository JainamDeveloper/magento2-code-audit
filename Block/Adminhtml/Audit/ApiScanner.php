<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit;

use Magento\Backend\Block\Template\Context;
use Anvayapravaha\CodeAudit\Model\ApiScanner as ApiScannerModel;

class ApiScanner extends \Magento\Backend\Block\Template
{
    protected $apiScanner;

    public function __construct(
        Context $context,
        ApiScannerModel $apiScanner,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->apiScanner = $apiScanner;
    }

    /**
     * Get all REST APIs
     *
     * @return array
     */
    public function getRestApis()
    {
        return $this->apiScanner->getAllRestApis();
    }

    /**
     * Get all GraphQL APIs
     *
     * @return array
     */
    public function getGraphQlApis()
    {
        return $this->apiScanner->getAllGraphQlApis();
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

