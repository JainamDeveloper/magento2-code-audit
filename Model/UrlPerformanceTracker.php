<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem\DirectoryList;

class UrlPerformanceTracker
{
    protected $resourceConnection;
    protected $directoryList;

    public function __construct(
        ResourceConnection $resourceConnection,
        DirectoryList $directoryList
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->directoryList = $directoryList;
    }


    /**
     * Track URL performance
     *
     * @param string $url
     * @param float $responseTime
     * @param float $ttfb
     * @param int $statusCode
     * @param int $pageSize
     * @return void
     */
    public function trackUrl($url, $responseTime, $ttfb = 0, $statusCode = 200, $pageSize = 0)
    {
        try {
            $historyFile = $this->directoryList->getRoot() . '/var/codeaudit_url_performance.json';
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
            
            // Normalize URL (remove query params for grouping)
            $normalizedUrl = $this->normalizeUrl($url);
            
            // Initialize URL entry if not exists
            if (!isset($history[$normalizedUrl])) {
                $history[$normalizedUrl] = [
                    'url' => $normalizedUrl,
                    'page_type' => 'Unknown',
                    'visits' => 0,
                    'total_response_time' => 0,
                    'total_ttfb' => 0,
                    'min_response_time' => PHP_INT_MAX,
                    'max_response_time' => 0,
                    'min_ttfb' => PHP_INT_MAX,
                    'max_ttfb' => 0,
                    'status_codes' => [],
                    'last_visited' => null,
                    'first_visited' => null,
                    'samples' => []
                ];
            }
            
            // Update statistics
            $entry = &$history[$normalizedUrl];
            $entry['visits']++;
            $entry['total_response_time'] += $responseTime;
            $entry['total_ttfb'] += $ttfb;
            $entry['min_response_time'] = min($entry['min_response_time'], $responseTime);
            $entry['max_response_time'] = max($entry['max_response_time'], $responseTime);
            if ($ttfb > 0) {
                $entry['min_ttfb'] = min($entry['min_ttfb'], $ttfb);
                $entry['max_ttfb'] = max($entry['max_ttfb'], $ttfb);
            }
            
            // Track status codes
            if (!isset($entry['status_codes'][$statusCode])) {
                $entry['status_codes'][$statusCode] = 0;
            }
            $entry['status_codes'][$statusCode]++;
            
            // Update timestamps
            $now = date('Y-m-d H:i:s');
            if (!$entry['first_visited']) {
                $entry['first_visited'] = $now;
            }
            $entry['last_visited'] = $now;
            
            // Store sample (keep last 50 samples per URL)
            $entry['samples'][] = [
                'timestamp' => $now,
                'response_time' => $responseTime,
                'ttfb' => $ttfb,
                'status_code' => $statusCode,
                'page_size' => $pageSize,
                'full_url' => $url
            ];
            
            if (count($entry['samples']) > 50) {
                $entry['samples'] = array_slice($entry['samples'], -50);
            }
            
            // Identify page type if not set
            if ($entry['page_type'] === 'Unknown') {
                $pageInfo = $this->identifyPageType($normalizedUrl);
                $entry['page_type'] = $pageInfo['type'];
            }
            
            // Keep only last 1000 URLs (to prevent file from growing too large)
            if (count($history) > 1000) {
                // Sort by last_visited and keep most recent
                uasort($history, function($a, $b) {
                    return strtotime($b['last_visited']) - strtotime($a['last_visited']);
                });
                $history = array_slice($history, 0, 1000, true);
            }
            
            // Save to file
            @file_put_contents($historyFile, json_encode($history, JSON_PRETTY_PRINT));
            
        } catch (\Exception $e) {
            // Silently fail - tracking is not critical
        }
    }

    /**
     * Get URL performance report
     *
     * @param array $filters
     * @return array
     */
    public function getUrlPerformanceReport($filters = [])
    {
        $report = [
            'urls' => [],
            'summary' => [
                'total_urls' => 0,
                'total_visits' => 0,
                'average_response_time' => 0,
                'average_ttfb' => 0,
                'slowest_url' => null,
                'fastest_url' => null
            ]
        ];

        try {
            $historyFile = $this->directoryList->getRoot() . '/var/codeaudit_url_performance.json';
            
            if (!file_exists($historyFile)) {
                return $report;
            }
            
            $content = @file_get_contents($historyFile);
            if (!$content) {
                return $report;
            }
            
            $history = json_decode($content, true) ?: [];
            
            // Process each URL
            foreach ($history as $url => $data) {
                // Calculate averages
                $avgResponseTime = $data['visits'] > 0 ? round($data['total_response_time'] / $data['visits'], 2) : 0;
                $avgTtfb = $data['visits'] > 0 && $data['total_ttfb'] > 0 ? round($data['total_ttfb'] / $data['visits'], 2) : 0;
                
                $urlData = [
                    'url' => $url,
                    'page_type' => $data['page_type'] ?? 'Unknown',
                    'visits' => $data['visits'] ?? 0,
                    'average_response_time' => $avgResponseTime,
                    'average_ttfb' => $avgTtfb,
                    'min_response_time' => $data['min_response_time'] == PHP_INT_MAX ? 0 : $data['min_response_time'],
                    'max_response_time' => $data['max_response_time'] ?? 0,
                    'min_ttfb' => $data['min_ttfb'] == PHP_INT_MAX ? 0 : $data['min_ttfb'],
                    'max_ttfb' => $data['max_ttfb'] ?? 0,
                    'status_codes' => $data['status_codes'] ?? [],
                    'last_visited' => $data['last_visited'] ?? null,
                    'first_visited' => $data['first_visited'] ?? null,
                    'performance_score' => $this->calculateUrlScore($avgResponseTime, $avgTtfb),
                    'samples_count' => count($data['samples'] ?? [])
                ];
                
                // Apply filters
                if (isset($filters['min_visits']) && $urlData['visits'] < $filters['min_visits']) {
                    continue;
                }
                
                if (isset($filters['min_response_time']) && $urlData['average_response_time'] < $filters['min_response_time']) {
                    continue;
                }
                
                if (isset($filters['page_type']) && $urlData['page_type'] !== $filters['page_type']) {
                    continue;
                }
                
                if (isset($filters['search']) && stripos($urlData['url'], $filters['search']) === false) {
                    continue;
                }
                
                $report['urls'][] = $urlData;
            }
            
            // Sort by average response time (slowest first)
            usort($report['urls'], function($a, $b) {
                return $b['average_response_time'] <=> $a['average_response_time'];
            });
            
            // Calculate summary
            if (!empty($report['urls'])) {
                $report['summary']['total_urls'] = count($report['urls']);
                $report['summary']['total_visits'] = array_sum(array_column($report['urls'], 'visits'));
                $report['summary']['average_response_time'] = round(
                    array_sum(array_column($report['urls'], 'average_response_time')) / count($report['urls']),
                    2
                );
                $report['summary']['average_ttfb'] = round(
                    array_sum(array_filter(array_column($report['urls'], 'average_ttfb'))) / 
                    count(array_filter(array_column($report['urls'], 'average_ttfb'), function($v) { return $v > 0; })),
                    2
                );
                $report['summary']['slowest_url'] = $report['urls'][0]['url'];
                $report['summary']['fastest_url'] = end($report['urls'])['url'];
            }
            
        } catch (\Exception $e) {
            $report['error'] = $e->getMessage();
        }

        return $report;
    }

    /**
     * Get detailed performance data for a specific URL
     *
     * @param string $url
     * @return array|null
     */
    public function getUrlDetails($url)
    {
        try {
            $normalizedUrl = $this->normalizeUrl($url);
            $historyFile = $this->directoryList->getRoot() . '/var/codeaudit_url_performance.json';
            
            if (!file_exists($historyFile)) {
                return null;
            }
            
            $content = @file_get_contents($historyFile);
            if (!$content) {
                return null;
            }
            
            $history = json_decode($content, true) ?: [];
            
            if (isset($history[$normalizedUrl])) {
                $data = $history[$normalizedUrl];
                $avgResponseTime = $data['visits'] > 0 ? round($data['total_response_time'] / $data['visits'], 2) : 0;
                $avgTtfb = $data['visits'] > 0 && $data['total_ttfb'] > 0 ? round($data['total_ttfb'] / $data['visits'], 2) : 0;
                
                $performanceScore = $this->calculateUrlScore($avgResponseTime, $avgTtfb);
                $recommendations = $this->getUrlRecommendations($avgResponseTime, $avgTtfb, $data['page_type'] ?? 'Unknown', $data);
                
                return [
                    'url' => $normalizedUrl,
                    'page_type' => $data['page_type'] ?? 'Unknown',
                    'visits' => $data['visits'] ?? 0,
                    'average_response_time' => $avgResponseTime,
                    'average_ttfb' => $avgTtfb,
                    'min_response_time' => $data['min_response_time'] == PHP_INT_MAX ? 0 : $data['min_response_time'],
                    'max_response_time' => $data['max_response_time'] ?? 0,
                    'min_ttfb' => $data['min_ttfb'] == PHP_INT_MAX ? 0 : $data['min_ttfb'],
                    'max_ttfb' => $data['max_ttfb'] ?? 0,
                    'status_codes' => $data['status_codes'] ?? [],
                    'last_visited' => $data['last_visited'] ?? null,
                    'first_visited' => $data['first_visited'] ?? null,
                    'performance_score' => $performanceScore,
                    'samples' => $data['samples'] ?? [],
                    'recommendations' => $recommendations
                ];
            }
            
        } catch (\Exception $e) {
            // Return null on error
        }

        return null;
    }

    /**
     * Normalize URL (remove query params, fragments)
     *
     * @param string $url
     * @return string
     */
    protected function normalizeUrl($url)
    {
        $parsed = parse_url($url);
        $normalized = '';
        
        if (isset($parsed['scheme'])) {
            $normalized .= $parsed['scheme'] . '://';
        }
        
        if (isset($parsed['host'])) {
            $normalized .= $parsed['host'];
        }
        
        if (isset($parsed['path'])) {
            $normalized .= $parsed['path'];
        }
        
        return rtrim($normalized, '/') ?: '/';
    }

    /**
     * Identify page type from URL
     *
     * @param string $url
     * @return array
     */
    protected function identifyPageType($url)
    {
        $pageInfo = ['type' => 'Unknown'];
        
        try {
            $parsedUrl = parse_url($url);
            $path = isset($parsedUrl['path']) ? trim($parsedUrl['path'], '/') : '';
            
            if (empty($path)) {
                $pageInfo['type'] = 'Homepage';
            } elseif (preg_match('/catalog\/product|\.html$|^[^\/]+\.html$/i', $path)) {
                $pageInfo['type'] = 'Product Details Page';
            } elseif (preg_match('/catalog\/category|category\//i', $path)) {
                $pageInfo['type'] = 'Category Page';
            } elseif (preg_match('/cms\/page|^[a-z0-9\-]+$/i', $path) && !preg_match('/catalog|product|category/i', $path)) {
                $pageInfo['type'] = 'CMS Page';
            } elseif (preg_match('/checkout|cart/i', $path)) {
                $pageInfo['type'] = 'Checkout Page';
            } elseif (preg_match('/customer|account/i', $path)) {
                $pageInfo['type'] = 'Customer Account Page';
            } elseif (preg_match('/catalogsearch|search/i', $path)) {
                $pageInfo['type'] = 'Search Results Page';
            }
        } catch (\Exception $e) {
            // Use default
        }
        
        return $pageInfo;
    }

    /**
     * Calculate performance score for URL
     *
     * @param float $avgResponseTime
     * @param float $avgTtfb
     * @return int
     */
    protected function calculateUrlScore($avgResponseTime, $avgTtfb)
    {
        $score = 100;
        
        // Response time scoring
        if ($avgResponseTime > 3000) {
            $score -= 40;
        } elseif ($avgResponseTime > 2000) {
            $score -= 30;
        } elseif ($avgResponseTime > 1000) {
            $score -= 20;
        } elseif ($avgResponseTime > 500) {
            $score -= 10;
        }
        
        // TTFB scoring
        if ($avgTtfb > 600) {
            $score -= 30;
        } elseif ($avgTtfb > 400) {
            $score -= 20;
        } elseif ($avgTtfb > 200) {
            $score -= 10;
        } elseif ($avgTtfb > 100) {
            $score -= 5;
        }
        
        return max(0, min(100, (int)$score));
    }

    /**
     * Get recommendations for URL performance improvements
     *
     * @param float $avgResponseTime
     * @param float $avgTtfb
     * @param string $pageType
     * @param array $data
     * @return array
     */
    protected function getUrlRecommendations($avgResponseTime, $avgTtfb, $pageType, $data)
    {
        $recommendations = [];
        
        // Response time recommendations
        if ($avgResponseTime > 3000) {
            $recommendations[] = [
                'priority' => 'Critical',
                'category' => 'Response Time',
                'issue' => 'Very Slow Response Time',
                'description' => 'Response time exceeds 3000ms, which significantly impacts user experience.',
                'impact' => 'High',
                'actions' => [
                    'Enable Full Page Cache (FPC) for this page type',
                    'Optimize database queries (check for N+1 queries)',
                    'Enable Redis/Memcached for session and cache storage',
                    'Review and optimize third-party extensions',
                    'Consider using Varnish for static content caching',
                    'Enable production mode and compile code'
                ]
            ];
        } elseif ($avgResponseTime > 2000) {
            $recommendations[] = [
                'priority' => 'High',
                'category' => 'Response Time',
                'issue' => 'Slow Response Time',
                'description' => 'Response time exceeds 2000ms. Target should be under 1000ms for optimal performance.',
                'impact' => 'Medium',
                'actions' => [
                    'Enable Full Page Cache if not already enabled',
                    'Optimize database queries and add indexes if needed',
                    'Review server resources (CPU, memory)',
                    'Enable OPcache for PHP',
                    'Minify CSS and JavaScript files'
                ]
            ];
        } elseif ($avgResponseTime > 1000) {
            $recommendations[] = [
                'priority' => 'Medium',
                'category' => 'Response Time',
                'issue' => 'Moderate Response Time',
                'description' => 'Response time is acceptable but can be improved. Target is under 1000ms.',
                'impact' => 'Low',
                'actions' => [
                    'Enable Full Page Cache',
                    'Optimize images and enable lazy loading',
                    'Enable browser caching',
                    'Review and optimize database queries'
                ]
            ];
        }
        
        // TTFB recommendations
        if ($avgTtfb > 600) {
            $recommendations[] = [
                'priority' => 'Critical',
                'category' => 'Time To First Byte',
                'issue' => 'Very Slow TTFB',
                'description' => 'TTFB exceeds 600ms, indicating server-side performance issues.',
                'impact' => 'High',
                'actions' => [
                    'Optimize PHP execution time (review code, enable OPcache)',
                    'Check database query performance and add indexes',
                    'Enable Redis/Memcached for faster data retrieval',
                    'Review server resources and consider upgrading',
                    'Enable production mode and disable debug mode',
                    'Consider using a CDN for static assets'
                ]
            ];
        } elseif ($avgTtfb > 400) {
            $recommendations[] = [
                'priority' => 'High',
                'category' => 'Time To First Byte',
                'issue' => 'Slow TTFB',
                'description' => 'TTFB exceeds 400ms. Target should be under 200ms for optimal performance.',
                'impact' => 'Medium',
                'actions' => [
                    'Enable OPcache and optimize PHP configuration',
                    'Review database connection pooling',
                    'Enable Full Page Cache',
                    'Optimize server-side code execution'
                ]
            ];
        } elseif ($avgTtfb > 200) {
            $recommendations[] = [
                'priority' => 'Medium',
                'category' => 'Time To First Byte',
                'issue' => 'Moderate TTFB',
                'description' => 'TTFB is acceptable but can be improved. Target is under 200ms.',
                'impact' => 'Low',
                'actions' => [
                    'Enable OPcache',
                    'Review database query optimization',
                    'Enable Full Page Cache'
                ]
            ];
        }
        
        // Page type specific recommendations
        if ($pageType === 'Category Page' && $avgResponseTime > 1000) {
            $recommendations[] = [
                'priority' => 'High',
                'category' => 'Page Type Optimization',
                'issue' => 'Category Page Performance',
                'description' => 'Category pages can be slow due to product listing queries.',
                'impact' => 'Medium',
                'actions' => [
                    'Enable category page caching',
                    'Limit number of products per page',
                    'Optimize category product collection queries',
                    'Enable Elasticsearch for product search',
                    'Use layered navigation caching'
                ]
            ];
        }
        
        if ($pageType === 'Product Details Page' && $avgResponseTime > 1000) {
            $recommendations[] = [
                'priority' => 'High',
                'category' => 'Page Type Optimization',
                'issue' => 'Product Page Performance',
                'description' => 'Product pages can be slow due to related products, reviews, and images.',
                'impact' => 'Medium',
                'actions' => [
                    'Enable product page caching',
                    'Optimize product image loading (lazy load, WebP format)',
                    'Limit related/upsell/cross-sell products',
                    'Enable product reviews caching',
                    'Optimize product attribute loading'
                ]
            ];
        }
        
        // If no specific issues, provide general optimization tips
        if (empty($recommendations)) {
            $recommendations[] = [
                'priority' => 'Low',
                'category' => 'General Optimization',
                'issue' => 'Performance is Good',
                'description' => 'Your page performance is within acceptable ranges. Consider these optimizations for even better results.',
                'impact' => 'Low',
                'actions' => [
                    'Enable Full Page Cache for better performance',
                    'Optimize images and use modern formats (WebP)',
                    'Enable browser caching headers',
                    'Minify CSS and JavaScript',
                    'Consider using a CDN for static assets'
                ]
            ];
        }
        
        return $recommendations;
    }
}

