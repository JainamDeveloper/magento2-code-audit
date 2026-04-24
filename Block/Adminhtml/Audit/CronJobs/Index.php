<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs;

use Magento\Backend\Block\Template\Context;
use Anvayapravaha\CodeAudit\Model\CronJobsScanner;

class Index extends \Magento\Backend\Block\Template
{
    protected $cronJobsScanner;

    public function __construct(
        Context $context,
        CronJobsScanner $cronJobsScanner,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->cronJobsScanner = $cronJobsScanner;
    }

    /**
     * Get system crontab
     *
     * @return array
     */
    public function getSystemCrontab()
    {
        return $this->cronJobsScanner->getSystemCrontab();
    }

    /**
     * Get cron.php info
     *
     * @return array
     */
    public function getCronPhpInfo()
    {
        return $this->cronJobsScanner->getCronPhpInfo();
    }
}

