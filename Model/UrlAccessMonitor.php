<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\HTTP\PhpEnvironment\RemoteAddress;
use Magento\Framework\Stdlib\DateTime\DateTime;

class UrlAccessMonitor
{
    protected $resourceConnection;
    protected $remoteAddress;
    protected $dateTime;
    protected $connection;

    public function __construct(
        ResourceConnection $resourceConnection,
        RemoteAddress $remoteAddress,
        DateTime $dateTime
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->remoteAddress = $remoteAddress;
        $this->dateTime = $dateTime;
        $this->connection = $resourceConnection->getConnection();
    }

    /**
     * Track URL access
     */
    public function trackUrlAccess($url, $method = 'GET', $statusCode = 200, $responseTime = null, $userAgent = null, $referer = null)
    {
        try {
            $tableName = $this->resourceConnection->getTableName('codeaudit_url_access');
            $this->createUrlAccessTableIfNotExists($tableName);

            $ip = $this->remoteAddress->getRemoteAddress();
            $timestamp = $this->dateTime->gmtDate();

            $this->connection->insert($tableName, [
                'url' => $url,
                'method' => $method,
                'ip_address' => $ip,
                'status_code' => $statusCode,
                'response_time' => $responseTime,
                'user_agent' => $userAgent,
                'referer' => $referer,
                'created_at' => $timestamp
            ]);
        } catch (\Exception $e) {
            // Silently fail to avoid breaking the application
        }
    }

    /**
     * Get suspicious URL access patterns
     */
    public function getSuspiciousAccess($hours = 24, $minRequests = 10)
    {
        $tableName = $this->resourceConnection->getTableName('codeaudit_url_access');
        $this->createUrlAccessTableIfNotExists($tableName);

        $since = $this->dateTime->gmtDate('Y-m-d H:i:s', strtotime("-{$hours} hours"));

        $suspicious = [];

        // 1. Multiple 404 errors from same IP
        $query = $this->connection->select()
            ->from($tableName, [
                'ip_address',
                'count' => 'COUNT(*)',
                'urls' => 'GROUP_CONCAT(DISTINCT url)'
            ])
            ->where('status_code = ?', 404)
            ->where('created_at >= ?', $since)
            ->group('ip_address')
            ->having('count >= ?', $minRequests);

        $results = $this->connection->fetchAll($query);
        foreach ($results as $row) {
            $suspicious[] = [
                'type' => 'Multiple 404 Errors',
                'severity' => 'Medium',
                'ip_address' => $row['ip_address'],
                'count' => $row['count'],
                'urls' => $row['urls'],
                'description' => "IP {$row['ip_address']} generated {$row['count']} 404 errors - possible scanning/reconnaissance",
                'recommendation' => 'Review access logs and consider blocking this IP if unauthorized'
            ];
        }

        // 2. Rapid requests from same IP (potential DDoS or brute force)
        $query = $this->connection->select()
            ->from($tableName, [
                'ip_address',
                'count' => 'COUNT(*)',
                'avg_response_time' => 'AVG(response_time)',
                'urls' => 'GROUP_CONCAT(DISTINCT url)'
            ])
            ->where('created_at >= ?', $since)
            ->group('ip_address')
            ->having('count >= ?', $minRequests * 5); // 5x threshold for rapid requests

        $results = $this->connection->fetchAll($query);
        foreach ($results as $row) {
            $suspicious[] = [
                'type' => 'Rapid Requests',
                'severity' => 'High',
                'ip_address' => $row['ip_address'],
                'count' => $row['count'],
                'avg_response_time' => round($row['avg_response_time'], 2),
                'urls' => $row['urls'],
                'description' => "IP {$row['ip_address']} made {$row['count']} requests in {$hours} hours - possible automated attack",
                'recommendation' => 'Implement rate limiting and review if this is legitimate traffic'
            ];
        }

        // 3. Access to suspicious URLs (admin, config, backup files)
        $suspiciousPatterns = [
            '/admin.*\.php/i',
            '/wp-admin/i',
            '/\.env$/i',
            '/config\.php/i',
            '/\.git/i',
            '/backup/i',
            '/\.sql$/i',
            '/phpmyadmin/i',
            '/\.bak$/i',
            '/shell\.php/i',
            '/c99\.php/i'
        ];

        foreach ($suspiciousPatterns as $pattern) {
            // Convert regex pattern to LIKE pattern for MySQL compatibility
            $likePattern = str_replace(['/', '^', '$', 'i'], ['', '', '', ''], $pattern);
            $likePattern = str_replace(['.*', '.'], ['%', '_'], $likePattern);
            
            $query = $this->connection->select()
                ->from($tableName, [
                    'url',
                    'ip_address',
                    'count' => 'COUNT(*)',
                    'status_codes' => 'GROUP_CONCAT(DISTINCT status_code)'
                ])
                ->where('url LIKE ?', $likePattern)
                ->where('created_at >= ?', $since)
                ->group(['url', 'ip_address']);

            $results = $this->connection->fetchAll($query);
            foreach ($results as $row) {
                $suspicious[] = [
                    'type' => 'Suspicious URL Access',
                    'severity' => 'High',
                    'url' => $row['url'],
                    'ip_address' => $row['ip_address'],
                    'count' => $row['count'],
                    'status_codes' => $row['status_codes'],
                    'description' => "Access attempt to suspicious URL: {$row['url']}",
                    'recommendation' => 'Review this access immediately. Block IP if unauthorized.'
                ];
            }
        }

        // 4. Unusual user agents (scanners, bots, empty)
        $query = $this->connection->select()
            ->from($tableName, [
                'user_agent',
                'ip_address',
                'count' => 'COUNT(*)',
                'urls' => 'GROUP_CONCAT(DISTINCT url)'
            ])
            ->where('created_at >= ?', $since)
            ->where('(user_agent IS NULL OR user_agent = "" OR user_agent LIKE ? OR user_agent LIKE ?)', 
                ['%scanner%', '%bot%'])
            ->group(['user_agent', 'ip_address'])
            ->having('count >= ?', 5);

        $results = $this->connection->fetchAll($query);
        foreach ($results as $row) {
            $suspicious[] = [
                'type' => 'Suspicious User Agent',
                'severity' => 'Medium',
                'user_agent' => $row['user_agent'] ?: 'Empty',
                'ip_address' => $row['ip_address'],
                'count' => $row['count'],
                'urls' => $row['urls'],
                'description' => "Suspicious user agent detected: " . ($row['user_agent'] ?: 'Empty'),
                'recommendation' => 'Review this traffic - may be automated scanner or bot'
            ];
        }

        // 5. SQL injection patterns in URLs
        $sqlPatterns = [
            '/union.*select/i',
            '/select.*from/i',
            '/insert.*into/i',
            '/delete.*from/i',
            '/drop.*table/i',
            '/exec.*\(/i',
            '/\' OR \'1\'=\'1/i',
            '/\' OR 1=1/i'
        ];

        foreach ($sqlPatterns as $pattern) {
            // Use LIKE for better MySQL compatibility
            $likePattern = '%' . str_replace(['/', '^', '$', 'i', '.*', '.'], ['', '', '', '', '%', '_'], $pattern) . '%';
            
            $query = $this->connection->select()
                ->from($tableName, [
                    'url',
                    'ip_address',
                    'count' => 'COUNT(*)'
                ])
                ->where('url LIKE ?', $likePattern)
                ->where('created_at >= ?', $since)
                ->group(['url', 'ip_address']);

            $results = $this->connection->fetchAll($query);
            foreach ($results as $row) {
                $suspicious[] = [
                    'type' => 'SQL Injection Attempt',
                    'severity' => 'Critical',
                    'url' => $row['url'],
                    'ip_address' => $row['ip_address'],
                    'count' => $row['count'],
                    'description' => "Possible SQL injection attempt in URL: " . substr($row['url'], 0, 200),
                    'recommendation' => 'BLOCK THIS IP IMMEDIATELY. Review application for SQL injection vulnerabilities.'
                ];
            }
        }

        // 6. XSS patterns in URLs
        $xssPatterns = [
            '/<script/i',
            '/javascript:/i',
            '/onerror=/i',
            '/onload=/i',
            '/onclick=/i',
            '/alert\s*\(/i'
        ];

        foreach ($xssPatterns as $pattern) {
            // Use LIKE for better MySQL compatibility
            $likePattern = '%' . str_replace(['/', '^', '$', 'i', '.*', '.'], ['', '', '', '', '%', '_'], $pattern) . '%';
            
            $query = $this->connection->select()
                ->from($tableName, [
                    'url',
                    'ip_address',
                    'count' => 'COUNT(*)'
                ])
                ->where('url LIKE ?', $likePattern)
                ->where('created_at >= ?', $since)
                ->group(['url', 'ip_address']);

            $results = $this->connection->fetchAll($query);
            foreach ($results as $row) {
                $suspicious[] = [
                    'type' => 'XSS Attempt',
                    'severity' => 'High',
                    'url' => $row['url'],
                    'ip_address' => $row['ip_address'],
                    'count' => $row['count'],
                    'description' => "Possible XSS attempt in URL: " . substr($row['url'], 0, 200),
                    'recommendation' => 'Block this IP and review application for XSS vulnerabilities'
                ];
            }
        }

        return [
            'suspicious_access' => $suspicious,
            'summary' => $this->generateSummary($suspicious),
            'time_range' => "Last {$hours} hours"
        ];
    }

    /**
     * Get URL access statistics
     */
    public function getUrlStatistics($hours = 24)
    {
        $tableName = $this->resourceConnection->getTableName('codeaudit_url_access');
        $this->createUrlAccessTableIfNotExists($tableName);

        $since = $this->dateTime->gmtDate('Y-m-d H:i:s', strtotime("-{$hours} hours"));

        $query = $this->connection->select()
            ->from($tableName, [
                'url',
                'count' => 'COUNT(*)',
                'unique_ips' => 'COUNT(DISTINCT ip_address)',
                'avg_response_time' => 'AVG(response_time)',
                'status_200' => 'SUM(CASE WHEN status_code = 200 THEN 1 ELSE 0 END)',
                'status_404' => 'SUM(CASE WHEN status_code = 404 THEN 1 ELSE 0 END)',
                'status_500' => 'SUM(CASE WHEN status_code = 500 THEN 1 ELSE 0 END)'
            ])
            ->where('created_at >= ?', $since)
            ->group('url')
            ->order('count DESC')
            ->limit(100);

        return $this->connection->fetchAll($query);
    }

    /**
     * Create URL access table if it doesn't exist
     */
    protected function createUrlAccessTableIfNotExists($tableName)
    {
        if (!$this->connection->isTableExists($tableName)) {
            $this->connection->query("
                CREATE TABLE IF NOT EXISTS `{$tableName}` (
                    `id` INT(11) UNSIGNED NOT NULL AUTO_INCREMENT,
                    `url` TEXT NOT NULL,
                    `method` VARCHAR(10) NOT NULL DEFAULT 'GET',
                    `ip_address` VARCHAR(45) NOT NULL,
                    `status_code` INT(3) NOT NULL,
                    `response_time` DECIMAL(10,2) DEFAULT NULL,
                    `user_agent` TEXT DEFAULT NULL,
                    `referer` TEXT DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_ip_address` (`ip_address`),
                    KEY `idx_url` (`url`(255)),
                    KEY `idx_created_at` (`created_at`),
                    KEY `idx_status_code` (`status_code`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        }
    }

    /**
     * Generate summary statistics
     */
    protected function generateSummary($suspicious)
    {
        $summary = [
            'total' => count($suspicious),
            'critical' => 0,
            'high' => 0,
            'medium' => 0,
            'low' => 0
        ];

        foreach ($suspicious as $item) {
            $severity = strtolower($item['severity'] ?? 'medium');
            if (isset($summary[$severity])) {
                $summary[$severity]++;
            }
        }

        return $summary;
    }
}

