<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem\DirectoryList;

class SlowQueryScanner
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
     * Scan for slow database queries
     *
     * @return array
     */
    public function scan()
    {
        $results = [
            'slow_queries' => [],
            'running_queries' => [],
            'summary' => [
                'total_slow_queries' => 0,
                'total_running_queries' => 0,
                'longest_query_time' => 0,
                'average_query_time' => 0,
                'slow_query_log_enabled' => false,
                'slow_query_log_file' => null,
                'long_query_time' => 0
            ],
            'recommendations' => []
        ];

        try {
            $connection = $this->resourceConnection->getConnection();
            
            // Check slow query log configuration
            $slowQueryConfig = $this->checkSlowQueryLogConfig($connection);
            $results['summary'] = array_merge($results['summary'], $slowQueryConfig);
            
            // Get currently running slow queries
            $results['running_queries'] = $this->getRunningQueries($connection);
            $results['summary']['total_running_queries'] = count($results['running_queries']);
            
            // Parse slow query log if enabled
            if ($results['summary']['slow_query_log_enabled'] && $results['summary']['slow_query_log_file']) {
                $results['slow_queries'] = $this->parseSlowQueryLog($results['summary']['slow_query_log_file']);
                $results['summary']['total_slow_queries'] = count($results['slow_queries']);
                
                if ($results['summary']['total_slow_queries'] > 0) {
                    $queryTimes = array_column($results['slow_queries'], 'query_time');
                    $results['summary']['longest_query_time'] = max($queryTimes);
                    $results['summary']['average_query_time'] = round(array_sum($queryTimes) / count($queryTimes), 2);
                }
            }
            
            // Get query statistics
            $queryStats = $this->getQueryStatistics($connection);
            $results['query_statistics'] = $queryStats;
            
            // Generate recommendations
            $results['recommendations'] = $this->generateRecommendations($results);
            
        } catch (\Exception $e) {
            $results['error'] = $e->getMessage();
        }

        return $results;
    }

    /**
     * Check slow query log configuration
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @return array
     */
    protected function checkSlowQueryLogConfig($connection)
    {
        $config = [
            'slow_query_log_enabled' => false,
            'slow_query_log_file' => null,
            'long_query_time' => 10
        ];

        try {
            // Check if slow query log is enabled
            $slowQueryLog = $connection->fetchRow("SHOW VARIABLES LIKE 'slow_query_log'");
            $config['slow_query_log_enabled'] = isset($slowQueryLog['Value']) && 
                (strpos($slowQueryLog['Value'], 'ON') !== false || $slowQueryLog['Value'] == '1');
            
            // Get slow query log file path
            if ($config['slow_query_log_enabled']) {
                $logFile = $connection->fetchRow("SHOW VARIABLES LIKE 'slow_query_log_file'");
                if (isset($logFile['Value'])) {
                    $config['slow_query_log_file'] = $logFile['Value'];
                }
            }
            
            // Get long_query_time threshold
            $longQueryTime = $connection->fetchRow("SHOW VARIABLES LIKE 'long_query_time'");
            if (isset($longQueryTime['Value'])) {
                $config['long_query_time'] = (float)$longQueryTime['Value'];
            }
            
        } catch (\Exception $e) {
            // Use defaults if we can't check
        }

        return $config;
    }

    /**
     * Get currently running queries
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @return array
     */
    protected function getRunningQueries($connection)
    {
        $queries = [];

        try {
            $processList = $connection->fetchAll("SHOW FULL PROCESSLIST");
            
            foreach ($processList as $process) {
                $time = isset($process['Time']) ? (int)$process['Time'] : 0;
                
                // Only include queries that are running for more than 1 second
                if ($time > 1 && !empty($process['Info'])) {
                    $query = [
                        'id' => $process['Id'] ?? 0,
                        'user' => $process['User'] ?? '',
                        'host' => $process['Host'] ?? '',
                        'database' => $process['db'] ?? '',
                        'command' => $process['Command'] ?? '',
                        'time' => $time,
                        'state' => $process['State'] ?? '',
                        'query' => $process['Info'] ?? '',
                        'query_preview' => $this->truncateQuery($process['Info'] ?? '')
                    ];
                    
                    // Determine severity
                    if ($time > 30) {
                        $query['severity'] = 'Critical';
                    } elseif ($time > 10) {
                        $query['severity'] = 'High';
                    } elseif ($time > 5) {
                        $query['severity'] = 'Medium';
                    } else {
                        $query['severity'] = 'Low';
                    }
                    
                    $queries[] = $query;
                }
            }
            
            // Sort by time descending
            usort($queries, function($a, $b) {
                return $b['time'] - $a['time'];
            });
            
        } catch (\Exception $e) {
            // Return empty array if we can't get process list
        }

        return $queries;
    }

    /**
     * Parse slow query log file
     *
     * @param string $logFile
     * @return array
     */
    protected function parseSlowQueryLog($logFile)
    {
        $queries = [];

        try {
            if (!file_exists($logFile) || !is_readable($logFile)) {
                return $queries;
            }
            
            $content = @file_get_contents($logFile);
            if (!$content) {
                return $queries;
            }
            
            // Parse MySQL slow query log format
            // Format: # Time: YYYY-MM-DD HH:MM:SS.######
            //         # User@Host: user[user] @ host [IP]
            //         # Query_time: X.XXXXXX  Lock_time: X.XXXXXX Rows_sent: X  Rows_examined: X
            //         SET timestamp=XXXXXXXX;
            //         SELECT ...
            
            $lines = explode("\n", $content);
            $currentQuery = null;
            $queryLines = [];
            
            foreach ($lines as $line) {
                $line = trim($line);
                
                if (empty($line)) {
                    continue;
                }
                
                // Start of new query block
                if (preg_match('/^# Time: (.+)$/', $line, $matches)) {
                    // Save previous query if exists
                    if ($currentQuery && !empty($queryLines)) {
                        $currentQuery['query'] = implode("\n", $queryLines);
                        $currentQuery['query_preview'] = $this->truncateQuery($currentQuery['query']);
                        $queries[] = $currentQuery;
                    }
                    
                    // Start new query
                    $currentQuery = [
                        'timestamp' => $matches[1],
                        'query_time' => 0,
                        'lock_time' => 0,
                        'rows_sent' => 0,
                        'rows_examined' => 0,
                        'query' => '',
                        'query_preview' => ''
                    ];
                    $queryLines = [];
                }
                // Query time information
                elseif (preg_match('/^# Query_time: ([\d.]+)\s+Lock_time: ([\d.]+)\s+Rows_sent: (\d+)\s+Rows_examined: (\d+)/', $line, $matches)) {
                    if ($currentQuery) {
                        $currentQuery['query_time'] = (float)$matches[1];
                        $currentQuery['lock_time'] = (float)$matches[2];
                        $currentQuery['rows_sent'] = (int)$matches[3];
                        $currentQuery['rows_examined'] = (int)$matches[4];
                        
                        // Determine severity
                        if ($currentQuery['query_time'] > 10) {
                            $currentQuery['severity'] = 'Critical';
                        } elseif ($currentQuery['query_time'] > 5) {
                            $currentQuery['severity'] = 'High';
                        } elseif ($currentQuery['query_time'] > 2) {
                            $currentQuery['severity'] = 'Medium';
                        } else {
                            $currentQuery['severity'] = 'Low';
                        }
                    }
                }
                // User@Host information
                elseif (preg_match('/^# User@Host: (.+)$/', $line, $matches)) {
                    if ($currentQuery) {
                        $currentQuery['user_host'] = $matches[1];
                    }
                }
                // Actual query (not starting with #)
                elseif ($currentQuery && !preg_match('/^#/', $line) && !preg_match('/^SET timestamp=/', $line)) {
                    $queryLines[] = $line;
                }
            }
            
            // Save last query
            if ($currentQuery && !empty($queryLines)) {
                $currentQuery['query'] = implode("\n", $queryLines);
                $currentQuery['query_preview'] = $this->truncateQuery($currentQuery['query']);
                $queries[] = $currentQuery;
            }
            
            // Sort by query_time descending and limit to last 100
            usort($queries, function($a, $b) {
                return $b['query_time'] <=> $a['query_time'];
            });
            
            $queries = array_slice($queries, 0, 100);
            
        } catch (\Exception $e) {
            // Return empty array if parsing fails
        }

        return $queries;
    }

    /**
     * Get query statistics
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @return array
     */
    protected function getQueryStatistics($connection)
    {
        $stats = [
            'total_queries' => 0,
            'slow_queries' => 0,
            'queries_per_second' => 0,
            'table_locks_waited' => 0,
            'created_tmp_tables' => 0,
            'created_tmp_disk_tables' => 0,
            'select_full_join' => 0,
            'select_scan' => 0
        ];

        try {
            // Get various MySQL status variables
            $statusVars = [
                'Questions' => 'total_queries',
                'Slow_queries' => 'slow_queries',
                'Table_locks_waited' => 'table_locks_waited',
                'Created_tmp_tables' => 'created_tmp_tables',
                'Created_tmp_disk_tables' => 'created_tmp_disk_tables',
                'Select_full_join' => 'select_full_join',
                'Select_scan' => 'select_scan'
            ];
            
            foreach ($statusVars as $varName => $key) {
                $result = $connection->fetchRow("SHOW STATUS LIKE '{$varName}'");
                if (isset($result['Value'])) {
                    $stats[$key] = (int)$result['Value'];
                }
            }
            
            // Calculate queries per second (approximate)
            $uptime = $connection->fetchRow("SHOW STATUS LIKE 'Uptime'");
            if (isset($uptime['Value']) && $uptime['Value'] > 0) {
                $stats['queries_per_second'] = round($stats['total_queries'] / $uptime['Value'], 2);
            }
            
        } catch (\Exception $e) {
            // Use defaults if we can't get stats
        }

        return $stats;
    }

    /**
     * Generate recommendations
     *
     * @param array $results
     * @return array
     */
    protected function generateRecommendations($results)
    {
        $recommendations = [];

        // Slow query log disabled
        if (!$results['summary']['slow_query_log_enabled']) {
            $recommendations[] = [
                'priority' => 'High',
                'issue' => 'Slow Query Log Disabled',
                'description' => 'Enable slow query log to identify performance bottlenecks. Set long_query_time to 2 seconds.',
                'category' => 'Configuration',
                'command' => "SET GLOBAL slow_query_log = 'ON'; SET GLOBAL long_query_time = 2;"
            ];
        }

        // Long query time threshold too high
        if ($results['summary']['long_query_time'] > 5) {
            $recommendations[] = [
                'priority' => 'Medium',
                'issue' => 'Long Query Time Threshold Too High',
                'description' => "Current threshold is {$results['summary']['long_query_time']} seconds. Consider lowering to 2 seconds for better monitoring.",
                'category' => 'Configuration',
                'command' => "SET GLOBAL long_query_time = 2;"
            ];
        }

        // Running slow queries
        if ($results['summary']['total_running_queries'] > 0) {
            $criticalCount = count(array_filter($results['running_queries'], function($q) {
                return $q['severity'] === 'Critical';
            }));
            
            if ($criticalCount > 0) {
                $recommendations[] = [
                    'priority' => 'Critical',
                    'issue' => 'Critical Slow Queries Running',
                    'description' => "{$criticalCount} critical slow queries are currently running. Review and optimize these queries immediately.",
                    'category' => 'Performance'
                ];
            }
        }

        // Many slow queries in log
        if ($results['summary']['total_slow_queries'] > 50) {
            $recommendations[] = [
                'priority' => 'High',
                'issue' => 'High Number of Slow Queries',
                'description' => "Found {$results['summary']['total_slow_queries']} slow queries in log. Review and optimize frequently executed queries.",
                'category' => 'Performance'
            ];
        }

        // Query statistics recommendations
        if (isset($results['query_statistics'])) {
            $stats = $results['query_statistics'];
            
            // High number of temporary disk tables
            if ($stats['created_tmp_disk_tables'] > 1000) {
                $recommendations[] = [
                    'priority' => 'Medium',
                    'issue' => 'Many Temporary Disk Tables',
                    'description' => "{$stats['created_tmp_disk_tables']} temporary tables created on disk. Increase tmp_table_size and max_heap_table_size.",
                    'category' => 'Configuration',
                    'command' => "SET GLOBAL tmp_table_size = 256M; SET GLOBAL max_heap_table_size = 256M;"
                ];
            }
            
            // Many full table scans
            if ($stats['select_scan'] > 10000) {
                $recommendations[] = [
                    'priority' => 'High',
                    'issue' => 'Many Full Table Scans',
                    'description' => "{$stats['select_scan']} full table scans detected. Add proper indexes to frequently queried columns.",
                    'category' => 'Database'
                ];
            }
            
            // Many full joins
            if ($stats['select_full_join'] > 1000) {
                $recommendations[] = [
                    'priority' => 'Medium',
                    'issue' => 'Many Full Joins',
                    'description' => "{$stats['select_full_join']} full joins detected. Optimize JOIN queries and add proper indexes.",
                    'category' => 'Database'
                ];
            }
        }

        return $recommendations;
    }

    /**
     * Truncate query for preview
     *
     * @param string $query
     * @param int $length
     * @return string
     */
    protected function truncateQuery($query, $length = 150)
    {
        $query = trim($query);
        if (strlen($query) <= $length) {
            return $query;
        }
        return substr($query, 0, $length) . '...';
    }
}

