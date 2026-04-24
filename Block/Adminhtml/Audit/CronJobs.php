<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit;

use Magento\Backend\Block\Template\Context;
use Anvayapravaha\CodeAudit\Model\CronJobsScanner;

class CronJobs extends \Magento\Backend\Block\Template
{
    protected $cronJobsScanner;

    public function __construct(
        Context $context,
        \Anvayapravaha\CodeAudit\Model\CronJobsScanner $cronJobsScanner,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->cronJobsScanner = $cronJobsScanner;
    }

    /**
     * Get all cron jobs
     *
     * @return array
     */
    public function getCronJobs()
    {
        return $this->cronJobsScanner->getAllCronJobs();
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

