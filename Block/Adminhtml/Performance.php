<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml;

use Magento\Framework\App\DeploymentConfig;

class Performance extends \Magento\Backend\Block\Template
{
    protected $formKey;
    protected $deploymentConfig;

    public function __construct(
        \Magento\Backend\Block\Template\Context $context,
        \Magento\Framework\Data\Form\FormKey $formKey,
        DeploymentConfig $deploymentConfig,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->formKey = $formKey;
        $this->deploymentConfig = $deploymentConfig;
    }

    public function getAjaxUrl()
    {
        return $this->getUrl('*/*/performancescan');
    }

    public function getFormKey()
    {
        return $this->formKey->getFormKey();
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
                'name' => $name,
                'enabled' => (bool)$status
            ];
        }

        usort($modules, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        return $modules;
    }
}

