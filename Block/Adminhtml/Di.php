<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml;

class Di extends \Magento\Backend\Block\Template
{
    /**
     * @var \Magento\Framework\App\DeploymentConfig
     */
    protected $deploymentConfig;

    public function __construct(
        \Magento\Backend\Block\Template\Context $context,
        \Magento\Framework\App\DeploymentConfig $deploymentConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->deploymentConfig = $deploymentConfig;
    }

    public function getModules()
    {
        $allModules = (array)$this->deploymentConfig->get('modules');

        $modules = [];
        foreach ($allModules as $name => $status) {
            if (strpos($name, 'Magento_') === 0) {
                continue;
            }

            $modules[] = [
                'name'    => $name,
                'enabled' => (bool)$status
            ];
        }

        usort($modules, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        return $modules;
    }

    public function getAjaxUrl()
    {
        return $this->getUrl('*/*/di');
    }
}


