<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml;

class Audit extends \Magento\Backend\Block\Template
{
    protected $moduleList;
    /**
     * @var \Magento\Framework\App\DeploymentConfig
     */
    protected $deploymentConfig;

    public function __construct(
        \Magento\Backend\Block\Template\Context $context,
        \Magento\Framework\Module\ModuleListInterface $moduleList,
        \Magento\Framework\App\DeploymentConfig $deploymentConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->moduleList = $moduleList;
        $this->deploymentConfig = $deploymentConfig;
    }

    public function getModules()
    {
        // Read all modules (enabled and disabled) from deployment config
        $allModules = (array)$this->deploymentConfig->get('modules');

        $modules = [];
        foreach ($allModules as $name => $status) {
            // Skip core Magento modules, only show custom / third‑party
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
        return $this->getUrl('*/*/run');
    }

    public function getDiAjaxUrl()
    {
        return $this->getUrl('*/*/di');
    }

    public function getExportUrl()
    {
        return $this->getUrl('*/*/export');
    }
}

