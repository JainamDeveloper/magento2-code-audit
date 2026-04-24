<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\Module\Dir\Reader;

class ApiSecurityScanner
{
    protected $directoryList;
    protected $fileDriver;
    protected $moduleReader;
    protected $rootPath;

    public function __construct(
        DirectoryList $directoryList,
        File $fileDriver,
        Reader $moduleReader
    ) {
        $this->directoryList = $directoryList;
        $this->fileDriver = $fileDriver;
        $this->moduleReader = $moduleReader;
        $this->rootPath = $directoryList->getRoot();
    }

    /**
     * Scan all API endpoints for security vulnerabilities
     */
    public function scanApiEndpoints()
    {
        $vulnerabilities = [];
        $webapiFiles = $this->findWebApiFiles();
        
        foreach ($webapiFiles as $file) {
            $fileVulns = $this->analyzeWebApiFile($file);
            if (!empty($fileVulns)) {
                $vulnerabilities = array_merge($vulnerabilities, $fileVulns);
            }
        }

        return [
            'total_apis' => $this->countTotalApis($webapiFiles),
            'vulnerabilities' => $vulnerabilities,
            'summary' => $this->generateSummary($vulnerabilities)
        ];
    }

    /**
     * Find all webapi.xml files
     */
    protected function findWebApiFiles()
    {
        $webapiFiles = [];
        $appCodePath = $this->rootPath . '/app/code';
        $vendorPath = $this->rootPath . '/vendor/magento';
        
        // Scan app/code
        if ($this->fileDriver->isDirectory($appCodePath)) {
            $webapiFiles = array_merge($webapiFiles, $this->globRecursive($appCodePath . '/**/etc/webapi.xml'));
        }
        
        // Scan vendor/magento (optional, can be limited)
        if ($this->fileDriver->isDirectory($vendorPath)) {
            $vendorFiles = $this->globRecursive($vendorPath . '/**/etc/webapi.xml');
            // Limit vendor files to avoid too many results
            $webapiFiles = array_merge($webapiFiles, array_slice($vendorFiles, 0, 50));
        }

        return $webapiFiles;
    }

    /**
     * Recursive glob function
     */
    protected function globRecursive($pattern, $flags = 0)
    {
        $files = glob($pattern, $flags);
        if ($files === false) {
            $files = [];
        }
        $dirs = glob(dirname($pattern) . '/*', GLOB_ONLYDIR | GLOB_NOSORT);
        if ($dirs === false) {
            $dirs = [];
        }
        foreach ($dirs as $dir) {
            $files = array_merge($files, $this->globRecursive($dir . '/' . basename($pattern), $flags));
        }
        return $files;
    }

    /**
     * Analyze a webapi.xml file for vulnerabilities
     */
    protected function analyzeWebApiFile($filePath)
    {
        $vulnerabilities = [];
        
        try {
            $content = $this->fileDriver->fileGetContents($filePath);
            $xml = simplexml_load_string($content);
            
            if (!$xml) {
                return $vulnerabilities;
            }

            $moduleName = $this->extractModuleName($filePath);
            
            foreach ($xml->route as $route) {
                $url = (string)$route['url'];
                $method = (string)$route['method'];
                $resource = (string)$route->resources->resource['ref'];
                
                $routeVulns = $this->checkRouteSecurity($route, $url, $method, $resource, $moduleName, $filePath);
                $vulnerabilities = array_merge($vulnerabilities, $routeVulns);
            }
        } catch (\Exception $e) {
            // Skip files that can't be parsed
        }

        return $vulnerabilities;
    }

    /**
     * Check individual route for security issues
     */
    protected function checkRouteSecurity($route, $url, $method, $resource, $moduleName, $filePath)
    {
        $vulnerabilities = [];
        
        // Check 1: Anonymous access to sensitive endpoints
        if ($resource === 'anonymous' || $resource === 'annonymous') {
            $sensitivePatterns = [
                '/delete|remove|destroy/i',
                '/update|modify|change/i',
                '/admin|user|customer/i',
                '/order|payment|cart/i',
                '/password|token|auth/i'
            ];
            
            foreach ($sensitivePatterns as $pattern) {
                if (preg_match($pattern, $url)) {
                    $vulnerabilities[] = [
                        'type' => 'Anonymous Access to Sensitive Endpoint',
                        'severity' => 'High',
                        'url' => $url,
                        'method' => $method,
                        'module' => $moduleName,
                        'file' => $filePath,
                        'issue' => "Endpoint allows anonymous access but appears to handle sensitive operations",
                        'recommendation' => 'Require authentication (self or admin resource) for this endpoint'
                    ];
                    break;
                }
            }
            
            // Check for POST/PUT/DELETE with anonymous access
            if (in_array(strtoupper($method), ['POST', 'PUT', 'DELETE', 'PATCH'])) {
                $vulnerabilities[] = [
                    'type' => 'Anonymous Write Access',
                    'severity' => 'High',
                    'url' => $url,
                    'method' => $method,
                    'module' => $moduleName,
                    'file' => $filePath,
                    'issue' => "Write operation ({$method}) allows anonymous access",
                    'recommendation' => 'Require authentication for write operations'
                ];
            }
        }

        // Check 2: Missing authentication on admin endpoints
        if (preg_match('/admin|backend|manage/i', $url) && $resource === 'anonymous') {
            $vulnerabilities[] = [
                'type' => 'Admin Endpoint Without Authentication',
                'severity' => 'Critical',
                'url' => $url,
                'method' => $method,
                'module' => $moduleName,
                'file' => $filePath,
                'issue' => 'Admin endpoint allows anonymous access',
                'recommendation' => 'Require admin authentication for this endpoint'
            ];
        }

        // Check 3: GET method with sensitive data exposure
        if (strtoupper($method) === 'GET' && preg_match('/(password|token|secret|key|credit|card|ssn)/i', $url)) {
            $vulnerabilities[] = [
                'type' => 'Sensitive Data in URL',
                'severity' => 'High',
                'url' => $url,
                'method' => $method,
                'module' => $moduleName,
                'file' => $filePath,
                'issue' => 'GET endpoint may expose sensitive data in URL or response',
                'recommendation' => 'Use POST for sensitive data or ensure proper access control'
            ];
        }

        // Check 4: Missing rate limiting indicators (no rate limit config visible)
        // This is informational as rate limiting is usually configured elsewhere

        return $vulnerabilities;
    }

    /**
     * Extract module name from file path
     */
    protected function extractModuleName($filePath)
    {
        if (preg_match('#/([^/]+)/([^/]+)/etc/webapi\.xml#', $filePath, $matches)) {
            return $matches[1] . '_' . $matches[2];
        }
        return basename(dirname(dirname($filePath)));
    }

    /**
     * Count total APIs
     */
    protected function countTotalApis($webapiFiles)
    {
        $count = 0;
        foreach ($webapiFiles as $file) {
            try {
                $content = $this->fileDriver->fileGetContents($file);
                $xml = simplexml_load_string($content);
                if ($xml) {
                    $count += count($xml->route);
                }
            } catch (\Exception $e) {
                // Skip
            }
        }
        return $count;
    }

    /**
     * Generate summary statistics
     */
    protected function generateSummary($vulnerabilities)
    {
        $summary = [
            'total' => count($vulnerabilities),
            'critical' => 0,
            'high' => 0,
            'medium' => 0,
            'low' => 0
        ];

        foreach ($vulnerabilities as $vuln) {
            $severity = strtolower($vuln['severity'] ?? 'medium');
            if (isset($summary[$severity])) {
                $summary[$severity]++;
            }
        }

        return $summary;
    }
}

