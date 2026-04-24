<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Cache\Frontend\Pool;
use Magento\Framework\App\State;

class PerformanceMonitor
{
    protected $resourceConnection;
    protected $scopeConfig;
    protected $storeManager;
    protected $cacheTypeList;
    protected $cacheFrontendPool;
    protected $appState;

    public function __construct(
        ResourceConnection $resourceConnection,
        ScopeConfigInterface $scopeConfig,
        StoreManagerInterface $storeManager,
        TypeListInterface $cacheTypeList,
        Pool $cacheFrontendPool,
        State $appState
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->scopeConfig = $scopeConfig;
        $this->storeManager = $storeManager;
        $this->cacheTypeList = $cacheTypeList;
        $this->cacheFrontendPool = $cacheFrontendPool;
        $this->appState = $appState;
    }

    /**
     * Get real-time performance metrics
     *
     * @return array
     */
    public function getRealTimeMetrics()
    {
        $metrics = [
            'timestamp' => date('Y-m-d H:i:s'),
            'server' => [],
            'database' => [],
            'cache' => [],
            'application' => [],
            'frontend' => []
        ];

        try {
            $metrics['server'] = $this->getServerMetrics();
        } catch (\Throwable $e) {
            $metrics['server'] = ['cpu_usage' => 0, 'memory_usage' => 0, 'disk_usage' => 0, 'opcache_enabled' => false, 'php_version' => PHP_VERSION, 'php_memory_limit' => ini_get('memory_limit')];
        }

        try {
            $metrics['database'] = $this->getDatabaseMetrics();
        } catch (\Throwable $e) {
            $metrics['database'] = ['connection_count' => 0, 'query_cache_enabled' => false, 'slow_query_log_enabled' => false];
        }

        try {
            $metrics['cache'] = $this->getCacheMetrics();
        } catch (\Throwable $e) {
            $metrics['cache'] = ['full_page_cache_enabled' => false, 'cache_types' => []];
        }

        try {
            $metrics['application'] = $this->getApplicationMetrics();
        } catch (\Throwable $e) {
            $metrics['application'] = ['production_mode' => false, 'minify_css' => false, 'minify_js' => false, 'base_url' => ''];
        }

        try {
            $metrics['frontend'] = $this->getFrontendMetrics();
        } catch (\Throwable $e) {
            $metrics['frontend'] = ['response_time' => 500, 'cdn_enabled' => false];
        }

        try {
            $metrics['performance_score'] = $this->calculatePerformanceScore($metrics);
        } catch (\Throwable $e) {
            $metrics['performance_score'] = 50; // Default score
        }

        try {
            $metrics['improvements'] = $this->getImprovementAreas($metrics);
        } catch (\Throwable $e) {
            $metrics['improvements'] = [];
        }

        return $metrics;
    }

    /**
     * Get server performance metrics
     *
     * @return array
     */
    protected function getServerMetrics()
    {
        return [
            'cpu_usage' => $this->getCpuUsage(),
            'memory_usage' => $this->getMemoryUsage(),
            'disk_usage' => $this->getDiskUsage(),
            'load_average' => $this->getLoadAverage(),
            'php_version' => PHP_VERSION,
            'php_memory_limit' => ini_get('memory_limit'),
            'opcache_enabled' => function_exists('opcache_get_status') && opcache_get_status() !== false
        ];
    }

    /**
     * Get database performance metrics
     *
     * @return array
     */
    protected function getDatabaseMetrics()
    {
        $metrics = [
            'connection_count' => 0,
            'slow_queries' => 0,
            'query_cache_hit_rate' => 0,
            'table_cache_hit_rate' => 0,
            'slow_query_log_enabled' => false,
            'query_cache_enabled' => false
        ];

        try {
            $connection = $this->resourceConnection->getConnection();
            
            // Get connection count
            try {
                $result = $connection->fetchRow("SHOW STATUS LIKE 'Threads_connected'");
                $metrics['connection_count'] = isset($result['Value']) ? (int)$result['Value'] : 0;
            } catch (\Throwable $e) {
                // Skip if query fails
            }

            // Check for slow queries
            try {
                $slowQueryLog = $connection->fetchRow("SHOW VARIABLES LIKE 'slow_query_log'");
                $metrics['slow_query_log_enabled'] = isset($slowQueryLog['Value']) && 
                    (strpos($slowQueryLog['Value'], 'ON') !== false || $slowQueryLog['Value'] == '1');
            } catch (\Throwable $e) {
                // Use default
            }

            // Get query cache status
            try {
                $queryCache = $connection->fetchRow("SHOW VARIABLES LIKE 'query_cache_type'");
                $metrics['query_cache_enabled'] = isset($queryCache['Value']) && 
                    (strpos($queryCache['Value'], 'ON') !== false || $queryCache['Value'] == '1');
            } catch (\Throwable $e) {
                // Use default
            }
        } catch (\Throwable $e) {
            // Return defaults if we can't get connection
        }

        return $metrics;
    }

    /**
     * Get cache performance metrics
     *
     * @return array
     */
    protected function getCacheMetrics()
    {
        $metrics = [
            'full_page_cache_enabled' => false,
            'cache_types' => []
        ];

        try {
            $metrics['full_page_cache_enabled'] = $this->scopeConfig->isSetFlag('system/full_page_cache/caching_application');
        } catch (\Exception $e) {
            // Use default
        }

        try {
            $cacheTypes = [
                'config', 'layout', 'block_html', 'collections', 'reflection',
                'db_ddl', 'eav', 'config_integration', 'config_integration_api',
                'translate', 'config_webservice_api', 'full_page'
            ];

            foreach ($cacheTypes as $cacheType) {
                try {
                    $status = $this->cacheTypeList->getStatus([$cacheType]);
                    $metrics['cache_types'][$cacheType] = isset($status[$cacheType]) ? (int)$status[$cacheType] : 0;
                } catch (\Exception $e) {
                    $metrics['cache_types'][$cacheType] = 0;
                }
            }
        } catch (\Exception $e) {
            // Set default empty cache types if we can't get cache status
            $metrics['cache_types'] = [];
        }

        return $metrics;
    }

    /**
     * Get application performance metrics
     *
     * @return array
     */
    protected function getApplicationMetrics()
    {
        $store = $this->storeManager->getStore();
        
        return [
            'mode' => $this->scopeConfig->getValue('dev/debug/template_hints_storefront'),
            'production_mode' => $this->isProductionMode(),
            'compilation_enabled' => $this->scopeConfig->isSetFlag('dev/template/allow_symlink'),
            'minify_html' => $this->scopeConfig->isSetFlag('dev/template/minify_html'),
            'minify_css' => $this->scopeConfig->isSetFlag('dev/css/minify_files'),
            'minify_js' => $this->scopeConfig->isSetFlag('dev/js/minify_files'),
            'merge_css' => $this->scopeConfig->isSetFlag('dev/css/merge_css_files'),
            'merge_js' => $this->scopeConfig->isSetFlag('dev/js/merge_files'),
            'base_url' => $store->getBaseUrl()
        ];
    }

    /**
     * Get frontend performance metrics
     *
     * @return array
     */
    protected function getFrontendMetrics()
    {
        $metrics = [
            'cdn_enabled' => false,
            'lazy_loading' => false,
            'image_optimization' => false,
            'response_time' => 500
        ];

        try {
            $store = $this->storeManager->getStore();
            $baseUrl = $store->getBaseUrl();
            
            if ($baseUrl) {
                $metrics['response_time'] = $this->measureResponseTime($baseUrl);
            }

            // Check for CDN
            $mediaUrl = $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_MEDIA);
            if ($mediaUrl && (strpos($mediaUrl, 'cdn') !== false || strpos($mediaUrl, 'cloudfront') !== false)) {
                $metrics['cdn_enabled'] = true;
            }
        } catch (\Exception $e) {
            // Use defaults if we can't get metrics
        }

        return $metrics;
    }

    /**
     * Measure response time for a URL
     *
     * @param string $url
     * @return float
     */
    protected function measureResponseTime($url)
    {
        try {
            if (empty($url)) {
                return 500;
            }
            // Use file_get_contents with context for simpler measurement
            $startTime = microtime(true);
            $context = stream_context_create([
                'http' => [
                    'timeout' => 5,
                    'method' => 'GET',
                    'header' => 'User-Agent: Magento Performance Monitor'
                ]
            ]);
            @file_get_contents($url, false, $context);
            $endTime = microtime(true);
            return round(($endTime - $startTime) * 1000, 2); // Convert to milliseconds
        } catch (\Exception $e) {
            // Return a default value if measurement fails
            return 500; // Default response time in ms
        }
    }

    /**
     * Calculate overall performance score (0-100)
     *
     * @param array $metrics
     * @return int
     */
    protected function calculatePerformanceScore($metrics)
    {
        $score = 100;

        // Server metrics (20 points)
        if ($metrics['server']['cpu_usage'] > 80) $score -= 5;
        if ($metrics['server']['memory_usage'] > 80) $score -= 5;
        if (!$metrics['server']['opcache_enabled']) $score -= 10;

        // Database metrics (20 points)
        if ($metrics['database']['connection_count'] > 50) $score -= 5;
        if (!$metrics['database']['query_cache_enabled']) $score -= 10;
        if (!$metrics['database']['slow_query_log_enabled']) $score -= 5;

        // Cache metrics (25 points)
        if (!$metrics['cache']['full_page_cache_enabled']) $score -= 15;
        $enabledCacheTypes = is_array($metrics['cache']['cache_types']) ? 
            array_sum($metrics['cache']['cache_types']) : 0;
        if ($enabledCacheTypes < 5) $score -= 10;

        // Application metrics (20 points)
        if (!$metrics['application']['production_mode']) $score -= 10;
        if (!$metrics['application']['minify_css']) $score -= 5;
        if (!$metrics['application']['minify_js']) $score -= 5;

        // Frontend metrics (15 points)
        if ($metrics['frontend']['response_time'] > 2000) $score -= 10;
        if (!$metrics['frontend']['cdn_enabled']) $score -= 5;

        return max(0, min(100, $score));
    }

    /**
     * Get areas of improvement
     *
     * @param array $metrics
     * @return array
     */
    protected function getImprovementAreas($metrics)
    {
        $improvements = [];

        // Server improvements
        if (!$metrics['server']['opcache_enabled']) {
            $improvements[] = [
                'category' => 'Server',
                'priority' => 'High',
                'issue' => 'OPcache Not Enabled',
                'description' => 'Enable PHP OPcache to improve performance by caching compiled PHP code.',
                'impact' => 'High'
            ];
        }

        if ($metrics['server']['memory_usage'] > 80) {
            $improvements[] = [
                'category' => 'Server',
                'priority' => 'High',
                'issue' => 'High Memory Usage',
                'description' => 'Server memory usage is above 80%. Consider optimizing or increasing memory.',
                'impact' => 'High'
            ];
        }

        // Database improvements
        if (!$metrics['database']['query_cache_enabled']) {
            $improvements[] = [
                'category' => 'Database',
                'priority' => 'High',
                'issue' => 'Query Cache Disabled',
                'description' => 'Enable MySQL query cache to improve database performance.',
                'impact' => 'High'
            ];
        }

        if ($metrics['database']['connection_count'] > 50) {
            $improvements[] = [
                'category' => 'Database',
                'priority' => 'Medium',
                'issue' => 'High Connection Count',
                'description' => 'Database has many active connections. Consider connection pooling.',
                'impact' => 'Medium'
            ];
        }

        // Cache improvements
        if (!$metrics['cache']['full_page_cache_enabled']) {
            $improvements[] = [
                'category' => 'Caching',
                'priority' => 'Critical',
                'issue' => 'Full Page Cache Disabled',
                'description' => 'Enable Full Page Cache for significant performance improvement.',
                'impact' => 'Critical'
            ];
        }

        // Application improvements
        if (!$metrics['application']['production_mode']) {
            $improvements[] = [
                'category' => 'Application',
                'priority' => 'High',
                'issue' => 'Not in Production Mode',
                'description' => 'Switch to production mode for better performance.',
                'impact' => 'High'
            ];
        }

        if (!$metrics['application']['minify_css']) {
            $improvements[] = [
                'category' => 'Application',
                'priority' => 'Medium',
                'issue' => 'CSS Minification Disabled',
                'description' => 'Enable CSS minification to reduce file sizes.',
                'impact' => 'Medium'
            ];
        }

        if (!$metrics['application']['minify_js']) {
            $improvements[] = [
                'category' => 'Application',
                'priority' => 'Medium',
                'issue' => 'JavaScript Minification Disabled',
                'description' => 'Enable JavaScript minification to reduce file sizes.',
                'impact' => 'Medium'
            ];
        }

        // Frontend improvements
        if ($metrics['frontend']['response_time'] > 2000) {
            $improvements[] = [
                'category' => 'Frontend',
                'priority' => 'High',
                'issue' => 'Slow Response Time',
                'description' => 'Page response time is above 2 seconds. Optimize server and database queries.',
                'impact' => 'High'
            ];
        }

        if (!$metrics['frontend']['cdn_enabled']) {
            $improvements[] = [
                'category' => 'Frontend',
                'priority' => 'Medium',
                'issue' => 'CDN Not Configured',
                'description' => 'Use a CDN to serve static assets and improve global performance.',
                'impact' => 'Medium'
            ];
        }

        return $improvements;
    }

    /**
     * Get CPU usage percentage
     *
     * @return float
     */
    protected function getCpuUsage()
    {
        if (function_exists('sys_getloadavg')) {
            $load = sys_getloadavg();
            return isset($load[0]) ? round($load[0] * 100, 2) : 0;
        }
        return 0;
    }

    /**
     * Get memory usage percentage
     *
     * @return float
     */
    protected function getMemoryUsage()
    {
        $memoryUsage = memory_get_usage(true);
        $memoryLimit = $this->parseMemoryLimit(ini_get('memory_limit'));
        if ($memoryLimit > 0) {
            return round(($memoryUsage / $memoryLimit) * 100, 2);
        }
        return 0;
    }

    /**
     * Get disk usage percentage
     *
     * @return float
     */
    protected function getDiskUsage()
    {
        $totalSpace = disk_total_space('.');
        $freeSpace = disk_free_space('.');
        if ($totalSpace > 0) {
            return round((($totalSpace - $freeSpace) / $totalSpace) * 100, 2);
        }
        return 0;
    }

    /**
     * Get load average
     *
     * @return array
     */
    protected function getLoadAverage()
    {
        if (function_exists('sys_getloadavg')) {
            return sys_getloadavg();
        }
        return [0, 0, 0];
    }

    /**
     * Parse memory limit string to bytes
     *
     * @param string $memoryLimit
     * @return int
     */
    protected function parseMemoryLimit($memoryLimit)
    {
        $memoryLimit = trim($memoryLimit);
        $last = strtolower($memoryLimit[strlen($memoryLimit) - 1]);
        $value = (int)$memoryLimit;
        
        switch ($last) {
            case 'g':
                $value *= 1024;
            case 'm':
                $value *= 1024;
            case 'k':
                $value *= 1024;
        }
        
        return $value;
    }

    /**
     * Check if in production mode
     *
     * @return bool
     */
    protected function isProductionMode()
    {
        try {
            return $this->appState->getMode() === State::MODE_PRODUCTION;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Store current metrics to history
     *
     * @return void
     */
    public function storeMetricsToHistory()
    {
        try {
            $metrics = $this->getRealTimeMetrics();
            $historyFile = BP . '/var/codeaudit_performance_history.json';
            $historyDir = dirname($historyFile);
            
            // Create directory if it doesn't exist
            if (!is_dir($historyDir)) {
                @mkdir($historyDir, 0755, true);
            }
            
            // Read existing history
            $history = [];
            if (file_exists($historyFile)) {
                $content = @file_get_contents($historyFile);
                if ($content) {
                    $history = json_decode($content, true) ?: [];
                }
            }
            
            // Add current metrics
            $history[] = [
                'timestamp' => time(),
                'datetime' => date('Y-m-d H:i:s'),
                'score' => $metrics['performance_score'] ?? 0,
                'response_time' => $metrics['frontend']['response_time'] ?? 0,
                'cpu_usage' => $metrics['server']['cpu_usage'] ?? 0,
                'memory_usage' => $metrics['server']['memory_usage'] ?? 0,
                'disk_usage' => $metrics['server']['disk_usage'] ?? 0,
                'db_connections' => $metrics['database']['connection_count'] ?? 0
            ];
            
            // Keep only last 1000 entries (to prevent file from growing too large)
            if (count($history) > 1000) {
                $history = array_slice($history, -1000);
            }
            
            // Save to file
            @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT));
        } catch (\Exception $e) {
            // Silently fail - history is not critical
        }
    }

    /**
     * Get performance history (last N minutes)
     *
     * @param int $minutes
     * @return array
     */
    public function getPerformanceHistory($minutes = 60)
    {
        try {
            $historyFile = BP . '/var/codeaudit_performance_history.json';
            
            if (!file_exists($historyFile)) {
                return [];
            }
            
            $content = @file_get_contents($historyFile);
            if (!$content) {
                return [];
            }
            
            $history = json_decode($content, true) ?: [];
            
            // Filter by time range
            $cutoffTime = time() - ($minutes * 60);
            $filteredHistory = array_filter($history, function($entry) use ($cutoffTime) {
                return isset($entry['timestamp']) && $entry['timestamp'] >= $cutoffTime;
            });
            
            // Sort by timestamp
            usort($filteredHistory, function($a, $b) {
                return ($a['timestamp'] ?? 0) - ($b['timestamp'] ?? 0);
            });
            
            return array_values($filteredHistory);
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Identify page type from URL
     *
     * @param string $url
     * @return array
     */
    public function identifyPageType($url)
    {
        $pageInfo = [
            'type' => 'Unknown',
            'category' => 'Unknown',
            'url' => $url,
            'details' => []
        ];

        try {
            $parsedUrl = parse_url($url);
            $path = isset($parsedUrl['path']) ? trim($parsedUrl['path'], '/') : '';
            
            // Remove index.php if present
            $path = str_replace('index.php/', '', $path);
            $path = str_replace('index.php', '', $path);
            $path = trim($path, '/');
            
            // Homepage
            if (empty($path) || $path === '') {
                $pageInfo['type'] = 'Homepage';
                $pageInfo['category'] = 'Frontend';
                $pageInfo['details'] = ['description' => 'Main homepage of the store'];
                return $pageInfo;
            }

            // Product page - typically /product-name.html or /catalog/product/view/id/123
            if (preg_match('/catalog\/product\/view|\.html$|^[^\/]+\.html$/i', $path) || 
                preg_match('/\/p\//', $path) || 
                preg_match('/product\//', $path) ||
                preg_match('/\/catalog\/product\/view\/id\//', $path)) {
                $pageInfo['type'] = 'Product Details Page';
                $pageInfo['category'] = 'Catalog';
                if (preg_match('/id\/(\d+)/', $path, $matches)) {
                    $pageInfo['details']['product_id'] = $matches[1];
                }
                if (preg_match('/([^\/]+)\.html$/', $path, $matches)) {
                    $pageInfo['details']['product_url_key'] = $matches[1];
                }
                return $pageInfo;
            }

            // Category page - typically /category-name.html or /catalog/category/view/id/123
            if (preg_match('/catalog\/category\/view|category\/|categories\//i', $path) ||
                preg_match('/\/c\//', $path) ||
                preg_match('/\/catalog\/category\/view\/id\//', $path)) {
                $pageInfo['type'] = 'Category Page';
                $pageInfo['category'] = 'Catalog';
                if (preg_match('/id\/(\d+)/', $path, $matches)) {
                    $pageInfo['details']['category_id'] = $matches[1];
                }
                if (preg_match('/([^\/]+)\.html$/', $path, $matches)) {
                    $pageInfo['details']['category_url_key'] = $matches[1];
                }
                return $pageInfo;
            }

            // CMS page - typically /page-identifier or /cms/page/view/page_id/123
            if (preg_match('/cms\/page\/view|^[a-z0-9\-]+$/', $path) && 
                !preg_match('/catalog|product|category|checkout|customer|account|admin/i', $path)) {
                $pageInfo['type'] = 'CMS Page';
                $pageInfo['category'] = 'Content';
                if (preg_match('/page_id\/(\d+)/', $path, $matches)) {
                    $pageInfo['details']['page_id'] = $matches[1];
                } else {
                    $pageInfo['details']['page_identifier'] = $path;
                }
                return $pageInfo;
            }

            // Checkout pages
            if (preg_match('/checkout|cart|onepage/i', $path)) {
                $pageInfo['type'] = 'Checkout Page';
                $pageInfo['category'] = 'Checkout';
                if (strpos($path, 'cart') !== false) {
                    $pageInfo['type'] = 'Shopping Cart';
                }
                return $pageInfo;
            }

            // Customer account pages
            if (preg_match('/customer|account|login|register|dashboard/i', $path)) {
                $pageInfo['type'] = 'Customer Account Page';
                $pageInfo['category'] = 'Customer';
                if (strpos($path, 'login') !== false) {
                    $pageInfo['type'] = 'Login Page';
                } elseif (strpos($path, 'register') !== false) {
                    $pageInfo['type'] = 'Registration Page';
                } elseif (strpos($path, 'dashboard') !== false) {
                    $pageInfo['type'] = 'Customer Dashboard';
                }
                return $pageInfo;
            }

            // Search page
            if (preg_match('/catalogsearch|search/i', $path)) {
                $pageInfo['type'] = 'Search Results Page';
                $pageInfo['category'] = 'Search';
                return $pageInfo;
            }

            // Admin pages
            if (preg_match('/admin|backend/i', $path)) {
                $pageInfo['type'] = 'Admin Page';
                $pageInfo['category'] = 'Backend';
                return $pageInfo;
            }

        } catch (\Exception $e) {
            // Return default if identification fails
        }

        return $pageInfo;
    }

    /**
     * Get performance metrics for a specific URL
     *
     * @param string $url
     * @return array
     */
    public function getUrlPerformanceMetrics($url)
    {
        $pageInfo = $this->identifyPageType($url);
        
        $metrics = [
            'url' => $url,
            'page_type' => $pageInfo['type'],
            'page_category' => $pageInfo['category'],
            'page_details' => $pageInfo['details'],
            'timestamp' => date('Y-m-d H:i:s'),
            'response_time' => 0,
            'ttfb' => 0,
            'status_code' => 0,
            'page_size' => 0,
            'analysis' => [],
            'performance_score' => 0,
            'recommendations' => [],
            'improvements' => []
        ];

        try {
            // Measure TTFB and full response time
            $startTime = microtime(true);
            $ttfbTime = 0;
            
            $context = stream_context_create([
                'http' => [
                    'timeout' => 10,
                    'method' => 'GET',
                    'header' => 'User-Agent: Magento Performance Monitor',
                    'ignore_errors' => true
                ]
            ]);
            
            // Use curl for better TTFB measurement if available
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HEADER => true,
                    CURLOPT_NOBODY => false,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_USERAGENT => 'Magento Performance Monitor',
                    CURLOPT_FOLLOWLOCATION => true
                ]);
                
                $content = curl_exec($ch);
                
                if ($content !== false) {
                    // Get curl info before closing
                    $ttfbTime = curl_getinfo($ch, CURLINFO_STARTTRANSFER_TIME) * 1000; // Convert to ms
                    $totalTime = curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000; // Convert to ms
                    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                    $headerSize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
                    curl_close($ch);
                    
                    // Extract body from response (remove headers)
                    $body = substr($content, $headerSize);
                    
                    $metrics['response_time'] = round($totalTime, 2);
                    $metrics['ttfb'] = round($ttfbTime, 2);
                    $metrics['status_code'] = (int)$statusCode;
                    $metrics['page_size'] = strlen($body);
                    $content = $body;
                } else {
                    curl_close($ch);
                }
            } else {
                // Fallback to file_get_contents
                $content = @file_get_contents($url, false, $context);
                $endTime = microtime(true);
                
                if ($content !== false) {
                    $metrics['response_time'] = round(($endTime - $startTime) * 1000, 2);
                    $metrics['ttfb'] = round($metrics['response_time'] * 0.3, 2); // Estimate TTFB as 30% of total
                    $metrics['page_size'] = strlen($content);
                    
                    // Get HTTP response code
                    if (isset($http_response_header)) {
                        foreach ($http_response_header as $header) {
                            if (preg_match('/HTTP\/\d\.\d\s+(\d+)/', $header, $matches)) {
                                $metrics['status_code'] = (int)$matches[1];
                                break;
                            }
                        }
                    }
                }
            }
            
            if ($content !== false && $metrics['status_code'] == 200) {
                // Analyze content for performance issues
                $metrics['analysis'] = $this->analyzePageContent($content, $pageInfo['type']);
                
                // Calculate performance score for this URL
                $metrics['performance_score'] = $this->calculateUrlPerformanceScore($metrics);
                
                // Get page-specific recommendations
                $metrics['recommendations'] = $this->getPageSpecificRecommendations($pageInfo, $metrics);
                
                // Get improvement areas
                $metrics['improvements'] = $this->getUrlImprovementAreas($metrics);
                
                // Track URL performance for reporting
                try {
                    $objectManager = \Magento\Framework\App\ObjectManager::getInstance();
                    $urlTracker = $objectManager->get(\Anvayapravaha\CodeAudit\Model\UrlPerformanceTracker::class);
                    $urlTracker->trackUrl(
                        $url,
                        $metrics['response_time'],
                        $metrics['ttfb'],
                        $metrics['status_code'],
                        $metrics['page_size']
                    );
                } catch (\Exception $e) {
                    // Silently fail - tracking is not critical
                }
            }
        } catch (\Exception $e) {
            $metrics['error'] = $e->getMessage();
        }

        return $metrics;
    }

    /**
     * Calculate performance score for a URL (0-100)
     *
     * @param array $metrics
     * @return int
     */
    protected function calculateUrlPerformanceScore($metrics)
    {
        $score = 100;
        
        // Response time scoring (40 points)
        $responseTime = $metrics['response_time'] ?? 0;
        if ($responseTime > 3000) {
            $score -= 30; // Very slow
        } elseif ($responseTime > 2000) {
            $score -= 20; // Slow
        } elseif ($responseTime > 1000) {
            $score -= 10; // Moderate
        } elseif ($responseTime > 500) {
            $score -= 5; // Acceptable
        }
        
        // TTFB scoring (30 points)
        $ttfb = $metrics['ttfb'] ?? 0;
        if ($ttfb > 600) {
            $score -= 25; // Very slow TTFB
        } elseif ($ttfb > 400) {
            $score -= 15; // Slow TTFB
        } elseif ($ttfb > 200) {
            $score -= 8; // Moderate TTFB
        } elseif ($ttfb > 100) {
            $score -= 3; // Acceptable TTFB
        }
        
        // Page size scoring (15 points)
        $pageSize = $metrics['page_size'] ?? 0;
        $pageSizeMB = $pageSize / 1024 / 1024;
        if ($pageSizeMB > 3) {
            $score -= 12; // Very large page
        } elseif ($pageSizeMB > 2) {
            $score -= 8; // Large page
        } elseif ($pageSizeMB > 1) {
            $score -= 4; // Moderate size
        }
        
        // Content analysis scoring (15 points)
        $analysis = $metrics['analysis'] ?? [];
        
        // Too many images
        $imageCount = $analysis['image_count'] ?? 0;
        if ($imageCount > 50) {
            $score -= 5;
        } elseif ($imageCount > 30) {
            $score -= 3;
        }
        
        // Too many scripts
        $scriptCount = $analysis['script_count'] ?? 0;
        if ($scriptCount > 30) {
            $score -= 5;
        } elseif ($scriptCount > 20) {
            $score -= 3;
        }
        
        // Unoptimized images
        $unoptimizedImages = $analysis['unoptimized_images'] ?? 0;
        if ($unoptimizedImages > 10) {
            $score -= 5;
        } elseif ($unoptimizedImages > 5) {
            $score -= 2;
        }
        
        // Ensure score is between 0 and 100
        return max(0, min(100, (int)$score));
    }

    /**
     * Get improvement areas for URL metrics
     *
     * @param array $metrics
     * @return array
     */
    protected function getUrlImprovementAreas($metrics)
    {
        $improvements = [];
        
        // Response time improvements
        $responseTime = $metrics['response_time'] ?? 0;
        if ($responseTime > 2000) {
            $improvements[] = [
                'category' => 'Performance',
                'priority' => 'Critical',
                'issue' => 'Very Slow Page Load',
                'description' => "Page response time is {$responseTime}ms. Target is under 1000ms. Consider server optimization, caching, and CDN.",
                'impact' => 'Critical'
            ];
        } elseif ($responseTime > 1000) {
            $improvements[] = [
                'category' => 'Performance',
                'priority' => 'High',
                'issue' => 'Slow Page Load',
                'description' => "Page response time is {$responseTime}ms. Consider optimizing server response and enabling caching.",
                'impact' => 'High'
            ];
        }
        
        // TTFB improvements
        $ttfb = $metrics['ttfb'] ?? 0;
        if ($ttfb > 600) {
            $improvements[] = [
                'category' => 'Performance',
                'priority' => 'Critical',
                'issue' => 'Very Slow Time To First Byte (TTFB)',
                'description' => "TTFB is {$ttfb}ms. Target is under 200ms. Check server performance, database queries, and PHP execution time.",
                'impact' => 'Critical'
            ];
        } elseif ($ttfb > 400) {
            $improvements[] = [
                'category' => 'Performance',
                'priority' => 'High',
                'issue' => 'Slow Time To First Byte (TTFB)',
                'description' => "TTFB is {$ttfb}ms. Optimize server response time and database queries.",
                'impact' => 'High'
            ];
        } elseif ($ttfb > 200) {
            $improvements[] = [
                'category' => 'Performance',
                'priority' => 'Medium',
                'issue' => 'Moderate Time To First Byte (TTFB)',
                'description' => "TTFB is {$ttfb}ms. Consider further optimization to get under 200ms.",
                'impact' => 'Medium'
            ];
        }
        
        // Page size improvements
        $pageSize = $metrics['page_size'] ?? 0;
        $pageSizeMB = round($pageSize / 1024 / 1024, 2);
        if ($pageSizeMB > 3) {
            $improvements[] = [
                'category' => 'Performance',
                'priority' => 'High',
                'issue' => 'Very Large Page Size',
                'description' => "Page size is {$pageSizeMB}MB. Optimize images, minify CSS/JS, and enable compression.",
                'impact' => 'High'
            ];
        } elseif ($pageSizeMB > 2) {
            $improvements[] = [
                'category' => 'Performance',
                'priority' => 'Medium',
                'issue' => 'Large Page Size',
                'description' => "Page size is {$pageSizeMB}MB. Consider image optimization and asset minification.",
                'impact' => 'Medium'
            ];
        }
        
        // Content analysis improvements
        $analysis = $metrics['analysis'] ?? [];
        
        if (isset($analysis['image_count']) && $analysis['image_count'] > 30) {
            $improvements[] = [
                'category' => 'Media',
                'priority' => 'Medium',
                'issue' => 'Too Many Images',
                'description' => "Page has {$analysis['image_count']} images. Consider lazy loading and image optimization.",
                'impact' => 'Medium'
            ];
        }
        
        if (isset($analysis['script_count']) && $analysis['script_count'] > 20) {
            $improvements[] = [
                'category' => 'Frontend',
                'priority' => 'Medium',
                'issue' => 'Too Many Scripts',
                'description' => "Page has {$analysis['script_count']} scripts. Consider bundling and deferring non-critical scripts.",
                'impact' => 'Medium'
            ];
        }
        
        if (isset($analysis['unoptimized_images']) && $analysis['unoptimized_images'] > 5) {
            $improvements[] = [
                'category' => 'Frontend',
                'priority' => 'Medium',
                'issue' => 'Images Without Dimensions',
                'description' => "{$analysis['unoptimized_images']} images are missing width/height attributes, causing layout shift.",
                'impact' => 'Medium'
            ];
        }
        
        return $improvements;
    }

    /**
     * Analyze page content for performance issues
     *
     * @param string $content
     * @param string $pageType
     * @return array
     */
    protected function analyzePageContent($content, $pageType)
    {
        $analysis = [
            'image_count' => 0,
            'unoptimized_images' => 0,
            'script_count' => 0,
            'css_count' => 0,
            'inline_styles' => 0,
            'external_resources' => 0,
            'large_images' => false
        ];

        try {
            // Count images
            preg_match_all('/<img[^>]+>/i', $content, $images);
            $analysis['image_count'] = count($images[0]);
            
            // Check for images without width/height (causes layout shift)
            foreach ($images[0] as $img) {
                if (!preg_match('/\b(width|height)\s*=/i', $img)) {
                    $analysis['unoptimized_images']++;
                }
            }
            
            // Count scripts
            preg_match_all('/<script[^>]*>/i', $content, $scripts);
            $analysis['script_count'] = count($scripts[0]);
            
            // Count CSS files
            preg_match_all('/<link[^>]*rel\s*=\s*["\']stylesheet["\'][^>]*>/i', $content, $css);
            $analysis['css_count'] = count($css[0]);
            
            // Count inline styles
            preg_match_all('/<style[^>]*>/i', $content, $inlineStyles);
            $analysis['inline_styles'] = count($inlineStyles[0]);
            
            // Count external resources (simplified check)
            try {
                $store = $this->storeManager->getStore();
                $baseHost = parse_url($store->getBaseUrl(), PHP_URL_HOST);
                if ($baseHost) {
                    preg_match_all('/https?:\/\/(?!' . preg_quote($baseHost, '/') . ')/i', $content, $external);
                    $analysis['external_resources'] = count($external[0]);
                } else {
                    preg_match_all('/https?:\/\//i', $content, $external);
                    $analysis['external_resources'] = count($external[0]);
                }
            } catch (\Exception $e) {
                preg_match_all('/https?:\/\//i', $content, $external);
                $analysis['external_resources'] = count($external[0]);
            }
            
        } catch (\Exception $e) {
            // Return defaults if analysis fails
        }

        return $analysis;
    }

    /**
     * Get page-specific performance recommendations
     *
     * @param array $pageInfo
     * @param array $metrics
     * @return array
     */
    protected function getPageSpecificRecommendations($pageInfo, $metrics)
    {
        $recommendations = [];

        // Response time recommendations
        if ($metrics['response_time'] > 2000) {
            $recommendations[] = [
                'priority' => 'High',
                'issue' => 'Slow Page Load',
                'description' => "Page response time is {$metrics['response_time']}ms. Target is under 1000ms for good user experience.",
                'category' => 'Performance'
            ];
        } elseif ($metrics['response_time'] > 1000) {
            $recommendations[] = [
                'priority' => 'Medium',
                'issue' => 'Moderate Page Load Time',
                'description' => "Page response time is {$metrics['response_time']}ms. Consider optimization to get under 1000ms.",
                'category' => 'Performance'
            ];
        }

        // Page type specific recommendations
        if ($pageInfo['type'] === 'Product Details Page') {
            if (isset($metrics['analysis']['image_count']) && $metrics['analysis']['image_count'] > 10) {
                $recommendations[] = [
                    'priority' => 'Medium',
                    'issue' => 'Too Many Product Images',
                    'description' => "Product page has {$metrics['analysis']['image_count']} images. Consider lazy loading or image optimization.",
                    'category' => 'Media'
                ];
            }
        }

        if ($pageInfo['type'] === 'Category Page') {
            if (isset($metrics['analysis']['script_count']) && $metrics['analysis']['script_count'] > 20) {
                $recommendations[] = [
                    'priority' => 'Medium',
                    'issue' => 'Too Many Scripts',
                    'description' => "Category page has {$metrics['analysis']['script_count']} scripts. Consider bundling or deferring non-critical scripts.",
                    'category' => 'Frontend'
                ];
            }
        }

        if (isset($metrics['analysis']['unoptimized_images']) && $metrics['analysis']['unoptimized_images'] > 0) {
            $recommendations[] = [
                'priority' => 'Medium',
                'issue' => 'Images Without Dimensions',
                'description' => "{$metrics['analysis']['unoptimized_images']} images are missing width/height attributes, causing layout shift.",
                'category' => 'Frontend'
            ];
        }

        if (isset($metrics['analysis']['external_resources']) && $metrics['analysis']['external_resources'] > 50) {
            $recommendations[] = [
                'priority' => 'Low',
                'issue' => 'Many External Resources',
                'description' => "Page loads {$metrics['analysis']['external_resources']} external resources. Consider using CDN or hosting locally.",
                'category' => 'Network'
            ];
        }

        if (isset($metrics['page_size']) && $metrics['page_size'] > 2 * 1024 * 1024) {
            $sizeMB = round($metrics['page_size'] / 1024 / 1024, 2);
            $recommendations[] = [
                'priority' => 'Medium',
                'issue' => 'Large Page Size',
                'description' => "Page size is {$sizeMB}MB. Consider optimizing images, minifying CSS/JS, and enabling compression.",
                'category' => 'Performance'
            ];
        }

        return $recommendations;
    }
}

