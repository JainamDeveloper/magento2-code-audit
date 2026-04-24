<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\Filesystem\DirectoryList;

class DiScanner
{
    protected $moduleList;
    protected $componentRegistrar;

    public function __construct(
        \Magento\Framework\Module\ModuleListInterface $moduleList,
        \Magento\Framework\Component\ComponentRegistrarInterface $componentRegistrar
    ) {
        $this->moduleList = $moduleList;
        $this->componentRegistrar = $componentRegistrar;
    }

    /**
     * Scan a specific module or 'all' for DI‑related configuration:
     *  - preferences & plugins in di.xml
     *  - observers in events.xml
     *  - RequireJS mixins in requirejs-config.js
     *
     * @param string $moduleName
     * @return array
     */
    public function scan($moduleName)
    {
        $results = [];

        if ($moduleName === 'all') {
            $modules = $this->moduleList->getNames();
            foreach ($modules as $mod) {
                $results = array_merge($results, $this->scanSingleModule($mod));
            }
        } else {
            $results = $this->scanSingleModule($moduleName);
        }

        return $results;
    }

    protected function scanSingleModule($moduleName)
    {
        $path = $this->componentRegistrar->getPath(
            \Magento\Framework\Component\ComponentRegistrar::MODULE,
            $moduleName
        );

        if (!$path || !is_dir($path)) {
            return [];
        }

        $issues = [];

        // Scan di.xml (global, frontend, adminhtml)
        $diFiles = glob($path . '/etc/di.xml');
        $diFiles = array_merge($diFiles, glob($path . '/etc/frontend/di.xml'));
        $diFiles = array_merge($diFiles, glob($path . '/etc/adminhtml/di.xml'));

        foreach (array_unique($diFiles) as $filePath) {
            $issues = array_merge($issues, $this->scanDiFile($moduleName, $filePath));
        }

        // Scan events.xml
        $eventFiles = glob($path . '/etc/events.xml');
        $eventFiles = array_merge($eventFiles, glob($path . '/etc/frontend/events.xml'));
        $eventFiles = array_merge($eventFiles, glob($path . '/etc/adminhtml/events.xml'));

        foreach (array_unique($eventFiles) as $filePath) {
            $issues = array_merge($issues, $this->scanEventsFile($moduleName, $filePath));
        }

        // Scan RequireJS configs for mixins
        $requireJsFiles = glob($path . '/view/*/requirejs-config.js');
        foreach ($requireJsFiles as $filePath) {
            $issues = array_merge($issues, $this->scanRequireJsFile($moduleName, $filePath));
        }

        return $issues;
    }

    protected function scanDiFile($moduleName, $filePath)
    {
        $issues = [];
        if (!is_readable($filePath)) {
            return $issues;
        }

        $xmlContent = file_get_contents($filePath);
        if (trim($xmlContent) === '') {
            return $issues;
        }

        try {
            $xml = @simplexml_load_string($xmlContent);
        } catch (\Exception $e) {
            return $issues;
        }

        if (!$xml) {
            return $issues;
        }

        $relativeFile = str_replace(BP . '/', '', $filePath);

        // Preferences
        foreach ($xml->xpath('//preference') as $pref) {
            $for = (string)$pref['for'];
            $type = (string)$pref['type'];

            $issues[] = [
                'module'   => $moduleName,
                'file'     => $relativeFile,
                'line'     => 0,
                'category' => 'dependency_injection',
                'issue'    => 'preference',
                'target'   => $for,
                'message'  => sprintf('Preference: %s ⇒ %s', $for, $type),
                'severity' => 'Medium',
                'content'  => sprintf('<preference for="%s" type="%s" />', $for, $type)
            ];
        }

        // Plugins
        foreach ($xml->xpath('//type') as $typeNode) {
            $subject = (string)$typeNode['name'];
            if (!isset($typeNode->plugin)) {
                continue;
            }
            foreach ($typeNode->plugin as $plugin) {
                $name   = (string)$plugin['name'];
                $type   = (string)$plugin['type'];
                $sort   = (string)$plugin['sortOrder'];
                $disabled = (string)$plugin['disabled'];

                $details = sprintf('Plugin "%s" (%s) on %s', $name, $type, $subject);
                if ($sort !== '') {
                    $details .= sprintf(' [sortOrder=%s]', $sort);
                }
                if ($disabled === 'true' || $disabled === '1') {
                    $details .= ' [disabled]';
                }

                $issues[] = [
                    'module'   => $moduleName,
                    'file'     => $relativeFile,
                    'line'     => 0,
                    'category' => 'dependency_injection',
                    'issue'    => 'plugin',
                    'target'   => $subject,
                    'message'  => $details,
                    'severity' => 'Medium',
                    'content'  => $details
                ];
            }
        }

        return $issues;
    }

    protected function scanEventsFile($moduleName, $filePath)
    {
        $issues = [];
        if (!is_readable($filePath)) {
            return $issues;
        }

        $xmlContent = file_get_contents($filePath);
        if (trim($xmlContent) === '') {
            return $issues;
        }

        try {
            $xml = @simplexml_load_string($xmlContent);
        } catch (\Exception $e) {
            return $issues;
        }

        if (!$xml) {
            return $issues;
        }

        $relativeFile = str_replace(BP . '/', '', $filePath);

        foreach ($xml->xpath('//event') as $event) {
            $eventName = (string)$event['name'];
            if (!isset($event->observer)) {
                continue;
            }

            foreach ($event->observer as $observer) {
                $name = (string)$observer['name'];
                $instance = (string)$observer['instance'];

                $details = sprintf('Observer "%s" (%s) for event "%s"', $name, $instance, $eventName);

                $issues[] = [
                    'module'   => $moduleName,
                    'file'     => $relativeFile,
                    'line'     => 0,
                    'category' => 'dependency_injection',
                    'issue'    => 'observer',
                    'target'   => $instance,
                    'message'  => $details,
                    'severity' => 'Low',
                    'content'  => $details
                ];
            }
        }

        return $issues;
    }

    protected function scanRequireJsFile($moduleName, $filePath)
    {
        $issues = [];
        if (!is_readable($filePath)) {
            return $issues;
        }

        $content = file_get_contents($filePath);
        if (strpos($content, 'mixins') === false) {
            return $issues;
        }

        $relativeFile = str_replace(BP . '/', '', $filePath);

        $issues[] = [
            'module'   => $moduleName,
            'file'     => $relativeFile,
            'line'     => 0,
            'category' => 'dependency_injection',
            'issue'    => 'requirejs_mixins',
            'target'   => '',
            'message'  => 'RequireJS mixins configuration detected. Review JS overrides and ensure compatibility.',
            'severity' => 'Low',
            'content'  => 'mixins: { ... }'
        ];

        return $issues;
    }
}


