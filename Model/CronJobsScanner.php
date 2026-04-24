<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;

class CronJobsScanner
{
    protected $directoryList;
    protected $fileDriver;
    protected $rootPath;

    public function __construct(
        DirectoryList $directoryList,
        File $fileDriver
    ) {
        $this->directoryList = $directoryList;
        $this->fileDriver = $fileDriver;
        $this->rootPath = $this->directoryList->getRoot();
    }

    /**
     * Get all cron jobs from crontab.xml files
     *
     * @return array
     */
    public function getAllCronJobs()
    {
        $cronJobs = [];
        
        // Find all crontab.xml files
        $crontabFiles = $this->findCrontabFiles();
        
        foreach ($crontabFiles as $file) {
            $jobs = $this->parseCrontabFile($file);
            $cronJobs = array_merge($cronJobs, $jobs);
        }
        
        // Sort by schedule frequency
        usort($cronJobs, function($a, $b) {
            return strcmp($a['schedule'], $b['schedule']);
        });
        
        return $cronJobs;
    }

    /**
     * Find all crontab.xml files in the codebase
     *
     * @return array
     */
    protected function findCrontabFiles()
    {
        $files = [];
        $paths = [
            $this->rootPath . '/app/code',
            $this->rootPath . '/vendor'
        ];
        
        foreach ($paths as $basePath) {
            if ($this->fileDriver->isExists($basePath)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($basePath, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );
                
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getFilename() === 'crontab.xml') {
                        $files[] = $file->getPathname();
                    }
                }
            }
        }
        
        return $files;
    }

    /**
     * Parse a crontab.xml file
     *
     * @param string $filePath
     * @return array
     */
    protected function parseCrontabFile($filePath)
    {
        $jobs = [];
        
        if (!$this->fileDriver->isExists($filePath)) {
            return $jobs;
        }
        
        try {
            $xml = simplexml_load_file($filePath);
            if ($xml === false) {
                return $jobs;
            }
            
            // Extract module name from path
            $moduleName = $this->extractModuleName($filePath);
            
            foreach ($xml->group as $group) {
                $groupId = (string)$group['id'];
                
                foreach ($group->job as $job) {
                    $jobName = (string)$job['name'];
                    $instance = (string)$job['instance'];
                    $method = (string)$job['method'];
                    $schedule = (string)$job->schedule;
                    
                    $canRemove = $this->canRemoveCron($moduleName, $filePath);
                    $cronType = $this->getCronType($moduleName, $filePath);
                    
                    $jobs[] = [
                        'name' => $jobName,
                        'group' => $groupId,
                        'instance' => $instance,
                        'method' => $method,
                        'schedule' => $schedule,
                        'schedule_human' => $this->parseCronSchedule($schedule),
                        'file' => $filePath,
                        'module' => $moduleName,
                        'can_remove' => $canRemove,
                        'removal_explanation' => $this->getRemovalExplanation($canRemove, $moduleName, $filePath),
                        'cron_type' => $cronType,
                        'usage_description' => $this->analyzeCronUsage($instance, $method),
                        'file_relative' => str_replace($this->rootPath . '/', '', $filePath)
                    ];
                }
            }
        } catch (\Exception $e) {
            // Log error but continue
        }
        
        return $jobs;
    }

    /**
     * Extract module name from file path
     *
     * @param string $filePath
     * @return string
     */
    protected function extractModuleName($filePath)
    {
        // Extract module name from path like: app/code/Vendor/Module/etc/crontab.xml
        if (preg_match('#/([^/]+/[^/]+)/etc/crontab\.xml$#', $filePath, $matches)) {
            return str_replace('/', '_', $matches[1]);
        }
        return 'Unknown';
    }

    /**
     * Get cron type (core, vendor, custom)
     *
     * @param string $moduleName
     * @param string $filePath
     * @return string
     */
    protected function getCronType($moduleName, $filePath)
    {
        if (strpos($moduleName, 'Magento_') === 0) {
            return 'core';
        } elseif (strpos($filePath, '/vendor/') !== false) {
            return 'vendor';
        } else {
            return 'custom';
        }
    }

    /**
     * Get explanation for why cron can/cannot be removed
     *
     * @param bool $canRemove
     * @param string $moduleName
     * @param string $filePath
     * @return string
     */
    protected function getRemovalExplanation($canRemove, $moduleName, $filePath)
    {
        if (!$canRemove) {
            return __('Core Magento functionality - required for system operation. Removing may break core features.');
        }
        
        if (strpos($filePath, '/vendor/') !== false) {
            return __('Third-party extension. Can be disabled by removing from crontab.xml, but may affect extension functionality.');
        }
        
        return __('Custom module. Can be safely removed if no longer needed. Disable by removing from crontab.xml.');
    }

    /**
     * Analyze cron usage by examining the class file
     *
     * @param string $instanceClass
     * @param string $method
     * @return string
     */
    protected function analyzeCronUsage($instanceClass, $method)
    {
        $usage = __('Unable to determine usage');
        
        try {
            // Try to find the implementation file
            $classFile = $this->findClassFile($instanceClass);
            if ($classFile && $this->fileDriver->isExists($classFile)) {
                $content = $this->fileDriver->fileGetContents($classFile);
                
                // Look for docblock comments
                if (preg_match('/\/\*\*.*?@.*?description.*?\*\/(.*?)public\s+function\s+' . preg_quote($method) . '/s', $content, $matches)) {
                    $docblock = $matches[0];
                    if (preg_match('/@description\s+(.+?)(?:\n|\*|$)/i', $docblock, $descMatches)) {
                        $usage = trim($descMatches[1]);
                    } elseif (preg_match('/\/\*\*\s*\*\s*(.+?)\s*\*\//s', $docblock, $descMatches)) {
                        $usage = trim($descMatches[1]);
                    }
                }
                
                // Try to infer from method name and class name
                if ($usage === __('Unable to determine usage')) {
                    $usage = $this->inferUsageFromName($instanceClass, $method, $content);
                }
            } else {
                // Infer from class and method names
                $usage = $this->inferUsageFromName($instanceClass, $method, '');
            }
        } catch (\Exception $e) {
            // Use inference as fallback
            $usage = $this->inferUsageFromName($instanceClass, $method, '');
        }
        
        return $usage;
    }

    /**
     * Infer usage from class and method names
     *
     * @param string $instanceClass
     * @param string $method
     * @param string $content
     * @return string
     */
    protected function inferUsageFromName($instanceClass, $method, $content)
    {
        $className = basename(str_replace('\\', '/', $instanceClass));
        $methodLower = strtolower($method);
        $classLower = strtolower($className);
        
        // Common patterns
        $patterns = [
            'update' => __('Updates data or status'),
            'clean' => __('Cleans up old data or cache'),
            'sync' => __('Synchronizes data with external systems'),
            'send' => __('Sends notifications or emails'),
            'process' => __('Processes queued items or tasks'),
            'generate' => __('Generates reports or files'),
            'backup' => __('Creates backups'),
            'index' => __('Rebuilds search indexes'),
            'expire' => __('Expires or invalidates old records'),
            'notify' => __('Sends notifications'),
            'import' => __('Imports data'),
            'export' => __('Exports data'),
            'refresh' => __('Refreshes cache or data'),
            'validate' => __('Validates data'),
            'reindex' => __('Rebuilds indexes'),
        ];
        
        foreach ($patterns as $pattern => $description) {
            if (strpos($methodLower, $pattern) !== false || strpos($classLower, $pattern) !== false) {
                return $description;
            }
        }
        
        // Check for specific class patterns
        if (strpos($classLower, 'status') !== false) {
            return __('Updates order or entity status');
        }
        if (strpos($classLower, 'stock') !== false) {
            return __('Updates stock quantities or availability');
        }
        if (strpos($classLower, 'reward') !== false || strpos($classLower, 'point') !== false) {
            return __('Processes reward points or loyalty program');
        }
        if (strpos($classLower, 'notification') !== false || strpos($classLower, 'push') !== false) {
            return __('Sends push notifications');
        }
        if (strpos($classLower, 'shipment') !== false) {
            return __('Processes shipments or shipping updates');
        }
        
        return __('Automated task: ' . $className . '::' . $method . '()');
    }

    /**
     * Find class file from class name
     *
     * @param string $className
     * @return string|null
     */
    protected function findClassFile($className)
    {
        if (empty($className)) {
            return null;
        }
        
        $className = str_replace('\\', '/', $className);
        $paths = [
            $this->rootPath . '/app/code/' . $className . '.php',
            $this->rootPath . '/vendor/' . $className . '.php',
            $this->rootPath . '/generated/code/' . $className . '.php'
        ];
        
        foreach ($paths as $path) {
            if ($this->fileDriver->isExists($path)) {
                return $path;
            }
        }
        
        // Try to find in subdirectories
        $classParts = explode('/', $className);
        $classNameOnly = array_pop($classParts);
        $namespacePath = implode('/', $classParts);
        
        $searchPaths = [
            $this->rootPath . '/app/code/' . $namespacePath,
            $this->rootPath . '/vendor/' . $namespacePath
        ];
        
        foreach ($searchPaths as $basePath) {
            if ($this->fileDriver->isExists($basePath)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($basePath, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );
                
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getFilename() === $classNameOnly . '.php') {
                        return $file->getPathname();
                    }
                }
            }
        }
        
        return null;
    }

    /**
     * Parse cron schedule to human readable format
     *
     * @param string $schedule
     * @return string
     */
    protected function parseCronSchedule($schedule)
    {
        $parts = explode(' ', trim($schedule));
        if (count($parts) !== 5) {
            return $schedule;
        }
        
        list($minute, $hour, $day, $month, $weekday) = $parts;
        
        $description = [];
        
        // Every minute
        if ($minute === '*' && $hour === '*' && $day === '*' && $month === '*' && $weekday === '*') {
            return 'Every minute';
        }
        
        // Every X minutes
        if (preg_match('/^\*\/(\d+)$/', $minute, $matches) && $hour === '*' && $day === '*' && $month === '*' && $weekday === '*') {
            return "Every {$matches[1]} minutes";
        }
        
        // Every hour
        if ($minute === '0' && $hour === '*' && $day === '*' && $month === '*' && $weekday === '*') {
            return 'Every hour';
        }
        
        // Every X hours
        if ($minute === '0' && preg_match('/^\*\/(\d+)$/', $hour, $matches) && $day === '*' && $month === '*' && $weekday === '*') {
            return "Every {$matches[1]} hours";
        }
        
        // Daily
        if ($minute !== '*' && $hour !== '*' && $day === '*' && $month === '*' && $weekday === '*') {
            return "Daily at {$hour}:{$minute}";
        }
        
        // Weekly
        if ($minute !== '*' && $hour !== '*' && $day === '*' && $month === '*' && $weekday !== '*') {
            $days = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
            $dayName = isset($days[$weekday]) ? $days[$weekday] : $weekday;
            return "Weekly on {$dayName} at {$hour}:{$minute}";
        }
        
        // Monthly
        if ($minute !== '*' && $hour !== '*' && $day !== '*' && $month === '*' && $weekday === '*') {
            return "Monthly on day {$day} at {$hour}:{$minute}";
        }
        
        return $schedule;
    }

    /**
     * Check if cron can be safely removed
     *
     * @param string $moduleName
     * @param string $filePath
     * @return bool
     */
    protected function canRemoveCron($moduleName, $filePath)
    {
        // Core Magento modules should not be removed
        if (strpos($moduleName, 'Magento_') === 0) {
            return false;
        }
        
        // Third-party vendor modules - can be removed but with caution
        if (strpos($filePath, '/vendor/') !== false) {
            return true; // Can be disabled by removing from crontab.xml
        }
        
        // Custom modules - can be removed
        if (strpos($filePath, '/app/code/') !== false) {
            return true;
        }
        
        return true;
    }

    /**
     * Get system crontab if available
     *
     * @return array
     */
    public function getSystemCrontab()
    {
        $crontab = [];
        
        // Try to read system crontab
        $output = [];
        $returnVar = 0;
        @exec('crontab -l 2>/dev/null', $output, $returnVar);
        
        if ($returnVar === 0 && !empty($output)) {
            foreach ($output as $line) {
                $line = trim($line);
                // Skip comments and empty lines
                if (empty($line) || strpos($line, '#') === 0) {
                    continue;
                }
                
                // Parse cron line
                $parts = preg_split('/\s+/', $line, 6);
                if (count($parts) >= 6) {
                    $schedule = implode(' ', array_slice($parts, 0, 5));
                    $command = $parts[5];
                    
                    $crontab[] = [
                        'schedule' => $schedule,
                        'schedule_human' => $this->parseCronSchedule($schedule),
                        'command' => $command,
                        'type' => 'system'
                    ];
                }
            }
        }
        
        return $crontab;
    }

    /**
     * Get cron.php usage information
     *
     * @return array
     */
    public function getCronPhpInfo()
    {
        $cronPhpPath = $this->rootPath . '/pub/cron.php';
        $info = [
            'exists' => $this->fileDriver->isExists($cronPhpPath),
            'path' => $cronPhpPath,
            'path_relative' => 'pub/cron.php',
            'recommended_schedule' => '*/1 * * * *',
            'description' => 'Magento cron entry point - should be called every minute by system crontab'
        ];
        
        return $info;
    }
}

