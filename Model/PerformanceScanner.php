<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

class PerformanceScanner
{
    protected $resourceConnection;
    protected $directoryList;
    protected $fileDriver;

    protected $performanceRules = [
        'n_plus_one_queries' => [
            'pattern' => '/foreach\s*\([^)]+\)\s*\{[^}]*->(?:load|getCollection|fetchAll|fetchRow)\(/s',
            'message' => 'N+1 query problem: Collection loaded inside loop. Load collections before loops.',
            'severity' => 'Critical',
            'category' => 'Database'
        ],
        'collection_load_in_loop' => [
            'pattern' => '/foreach\s*\([^)]+\)\s*\{[^}]*->load\(\)/s',
            'message' => 'Collection ->load() called inside loop. Load data before the loop.',
            'severity' => 'Critical',
            'category' => 'Database'
        ],
        'unfiltered_collection' => [
            'pattern' => '/->getCollection\(\)\s*->(?:load|getItems|getFirstItem|getLastItem)\(\)/',
            'message' => 'Unfiltered collection loaded. Add filters before loading to reduce memory usage.',
            'severity' => 'High',
            'category' => 'Database'
        ],
        'missing_pagination' => [
            'pattern' => '/->getCollection\(\)\s*->(?:load|getItems)\(\)/',
            'message' => 'Large collection loaded without pagination. Use setPageSize() and setCurPage() for large datasets.',
            'severity' => 'High',
            'category' => 'Database'
        ],
        'raw_sql_in_loop' => [
            'pattern' => '/foreach\s*\([^)]+\)\s*\{[^}]*->(?:query|fetchAll|fetchRow|fetchOne)\(/s',
            'message' => 'Raw SQL query executed inside loop. Move query outside loop or use batch processing.',
            'severity' => 'Critical',
            'category' => 'Database'
        ],
        'logger_in_loop' => [
            'pattern' => '/foreach\s*\([^)]+\)\s*\{[^}]*->(?:critical|error|warning|info|debug)\(/s',
            'message' => 'Logger called inside loop. This can cause performance issues with large datasets.',
            'severity' => 'Medium',
            'category' => 'Logging'
        ],
        'missing_cache_tags' => [
            'pattern' => '/->save\([^)]*\)(?!.*cache.*tag)/s',
            'message' => 'Model save without cache tags. Use cache tags for proper cache invalidation.',
            'severity' => 'Medium',
            'category' => 'Caching'
        ],
        'large_image_upload' => [
            'pattern' => '/move_uploaded_file|file_put_contents.*\.(jpg|jpeg|png|gif)/i',
            'message' => 'Image upload without size validation. Validate and resize images before saving.',
            'severity' => 'Medium',
            'category' => 'Media'
        ],
        'missing_index_hint' => [
            'pattern' => '/->getCollection\(\)(?!.*->addFieldToFilter)/',
            'message' => 'Collection query may benefit from database indexes. Ensure proper indexes exist.',
            'severity' => 'Low',
            'category' => 'Database'
        ],
        'heavy_observer' => [
            'pattern' => '/->load\(\)|->getCollection\(\)->load\(\)/',
            'message' => 'Heavy operations in observer. Consider using async processing for heavy operations.',
            'severity' => 'Medium',
            'category' => 'Events'
        ],
        'missing_lazy_loading' => [
            'pattern' => '/->getData\(\)|->get[A-Z]\w+\(\)/',
            'message' => 'Consider lazy loading for large object graphs to reduce memory usage.',
            'severity' => 'Low',
            'category' => 'Memory'
        ],
        'unoptimized_join' => [
            'pattern' => '/->getCollection\(\)->join\(/',
            'message' => 'Collection join detected. Ensure proper indexes exist on joined columns.',
            'severity' => 'Medium',
            'category' => 'Database'
        ],
        'missing_full_page_cache' => [
            'pattern' => '/class\s+\w+\s+extends\s+\w+Controller/',
            'message' => 'Controller may benefit from Full Page Cache. Implement cacheable actions where possible.',
            'severity' => 'Low',
            'category' => 'Caching'
        ],
        'large_array_operations' => [
            'pattern' => '/array_merge\(.*\$_(?:GET|POST|REQUEST)/',
            'message' => 'Large array operations with user input. Consider limiting array size.',
            'severity' => 'Medium',
            'category' => 'Memory'
        ],
        'missing_compression' => [
            'pattern' => '/\.(js|css)\s*["\']/',
            'message' => 'JavaScript/CSS files should be minified and compressed for production.',
            'severity' => 'Low',
            'category' => 'Frontend'
        ]
    ];

    public function __construct(
        ResourceConnection $resourceConnection,
        DirectoryList $directoryList,
        File $fileDriver
    ) {
        $this->resourceConnection = $resourceConnection;
        $this->directoryList = $directoryList;
        $this->fileDriver = $fileDriver;
    }

    /**
     * Scan codebase for performance issues
     *
     * @param string|null $moduleName
     * @return array
     */
    public function scanCode($moduleName = null)
    {
        $results = [];
        $rootPath = $this->directoryList->getRoot();
        
        $scanPaths = [];
        if ($moduleName && $moduleName !== 'all') {
            $modulePath = $rootPath . '/app/code/' . str_replace('_', '/', $moduleName);
            if ($this->fileDriver->isExists($modulePath)) {
                $scanPaths[] = $modulePath;
            }
        } else {
            $scanPaths[] = $rootPath . '/app/code';
        }

        foreach ($scanPaths as $scanPath) {
            $this->scanDirectory($scanPath, $rootPath, $results);
        }

        return $results;
    }

    /**
     * Scan database for performance issues
     *
     * @return array
     */
    public function scanDatabase()
    {
        $results = [];
        $connection = $this->resourceConnection->getConnection();

        try {
            // Check for missing indexes on frequently used columns
            $results = array_merge($results, $this->checkMissingIndexes($connection));
            
            // Check for large tables without proper partitioning
            $results = array_merge($results, $this->checkLargeTables($connection));
            
            // Check for tables with many indexes (over-indexing)
            $results = array_merge($results, $this->checkOverIndexing($connection));
            
            // Check for slow query patterns
            $results = array_merge($results, $this->checkSlowQueries($connection));
        } catch (\Exception $e) {
            $results[] = [
                'file' => 'Database',
                'line' => 0,
                'issue' => 'database_scan_error',
                'message' => 'Error scanning database: ' . $e->getMessage(),
                'severity' => 'High',
                'category' => 'Database'
            ];
        }

        return $results;
    }

    /**
     * Scan file system for performance issues
     *
     * @return array
     */
    public function scanFileSystem()
    {
        $results = [];
        $rootPath = $this->directoryList->getRoot();

        // Check for large log files
        $logPath = $rootPath . '/var/log';
        if ($this->fileDriver->isExists($logPath)) {
            $results = array_merge($results, $this->checkLargeLogFiles($logPath, $rootPath));
        }

        // Check for unminified JS/CSS
        $staticPath = $rootPath . '/pub/static';
        if ($this->fileDriver->isExists($staticPath)) {
            $results = array_merge($results, $this->checkUnminifiedAssets($staticPath, $rootPath));
        }

        // Check for large media files
        $mediaPath = $rootPath . '/pub/media';
        if ($this->fileDriver->isExists($mediaPath)) {
            $results = array_merge($results, $this->checkLargeMediaFiles($mediaPath, $rootPath));
        }

        return $results;
    }

    /**
     * Get performance recommendations
     *
     * @return array
     */
    public function getRecommendations()
    {
        return [
            [
                'title' => 'Enable Full Page Cache',
                'description' => 'Enable Magento Full Page Cache (FPC) to cache entire page HTML. This significantly improves page load times.',
                'priority' => 'High',
                'category' => 'Caching'
            ],
            [
                'title' => 'Enable Varnish Cache',
                'description' => 'Use Varnish as a reverse proxy cache for even better performance. Varnish can serve cached pages without hitting PHP.',
                'priority' => 'High',
                'category' => 'Caching'
            ],
            [
                'title' => 'Enable Redis/Memcached',
                'description' => 'Use Redis or Memcached for session and cache storage instead of filesystem. Much faster for high-traffic sites.',
                'priority' => 'High',
                'category' => 'Caching'
            ],
            [
                'title' => 'Optimize Database Indexes',
                'description' => 'Review and add indexes on frequently queried columns. Use EXPLAIN to identify slow queries.',
                'priority' => 'High',
                'category' => 'Database'
            ],
            [
                'title' => 'Enable Production Mode',
                'description' => 'Run Magento in production mode (not developer mode) for better performance. Disable debug mode.',
                'priority' => 'High',
                'category' => 'Configuration'
            ],
            [
                'title' => 'Enable CSS/JS Minification',
                'description' => 'Enable CSS and JavaScript minification in Stores > Configuration > Advanced > Developer > JavaScript/CSS Settings.',
                'priority' => 'Medium',
                'category' => 'Frontend'
            ],
            [
                'title' => 'Enable CSS/JS Bundling',
                'description' => 'Enable CSS and JavaScript bundling to reduce HTTP requests. Combine multiple files into single requests.',
                'priority' => 'Medium',
                'category' => 'Frontend'
            ],
            [
                'title' => 'Optimize Images',
                'description' => 'Compress and optimize product images. Use WebP format where possible. Implement lazy loading for images.',
                'priority' => 'Medium',
                'category' => 'Media'
            ],
            [
                'title' => 'Use CDN',
                'description' => 'Implement Content Delivery Network (CDN) for static assets (images, CSS, JS) to reduce server load and improve global performance.',
                'priority' => 'Medium',
                'category' => 'Infrastructure'
            ],
            [
                'title' => 'Database Query Optimization',
                'description' => 'Review slow query log. Avoid N+1 queries. Use indexes properly. Consider query result caching.',
                'priority' => 'High',
                'category' => 'Database'
            ],
            [
                'title' => 'Enable OPcache',
                'description' => 'Enable PHP OPcache to cache compiled PHP code in memory. Reduces file I/O and improves execution speed.',
                'priority' => 'High',
                'category' => 'PHP'
            ],
            [
                'title' => 'Optimize Cron Jobs',
                'description' => 'Review and optimize cron jobs. Ensure they run efficiently and don\'t overlap. Consider async processing for heavy tasks.',
                'priority' => 'Medium',
                'category' => 'Cron'
            ],
            [
                'title' => 'Clean Old Logs',
                'description' => 'Regularly clean old log files. Large log files can slow down file system operations.',
                'priority' => 'Low',
                'category' => 'Maintenance'
            ],
            [
                'title' => 'Use Elasticsearch',
                'description' => 'For large catalogs, use Elasticsearch instead of MySQL for search. Much faster search performance.',
                'priority' => 'Medium',
                'category' => 'Search'
            ],
            [
                'title' => 'Database Connection Pooling',
                'description' => 'Configure database connection pooling to reuse connections and reduce connection overhead.',
                'priority' => 'Medium',
                'category' => 'Database'
            ]
        ];
    }

    /**
     * Recursively scan directory for performance issues
     *
     * @param string $dirPath
     * @param string $rootPath
     * @param array &$results
     * @return void
     */
    protected function scanDirectory($dirPath, $rootPath, &$results)
    {
        try {
            if (!$this->fileDriver->isExists($dirPath) || !$this->fileDriver->isDirectory($dirPath)) {
                return;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $dirPath,
                    RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS
                )
            );

            foreach ($iterator as $file) {
                if ($file->isDir() || $file->getExtension() !== 'php') {
                    continue;
                }

                $filePath = str_replace('\\', '/', $file->getRealPath());
                $relativePath = str_replace($rootPath . '/', '', $filePath);

                try {
                    $content = $this->fileDriver->fileGetContents($filePath);
                    $lines = explode("\n", $content);

                    foreach ($this->performanceRules as $ruleKey => $rule) {
                        if (preg_match_all($rule['pattern'], $content, $matches, PREG_OFFSET_CAPTURE)) {
                            foreach ($matches[0] as $match) {
                                $offset = $match[1];
                                $lineNum = substr_count(substr($content, 0, $offset), "\n") + 1;
                                $lineContent = isset($lines[$lineNum - 1]) ? trim($lines[$lineNum - 1]) : '';

                                $results[] = [
                                    'file' => $relativePath,
                                    'line' => $lineNum,
                                    'issue' => $ruleKey,
                                    'message' => $rule['message'],
                                    'severity' => $rule['severity'],
                                    'category' => $rule['category'],
                                    'content' => substr($lineContent, 0, 150)
                                ];
                            }
                        }
                    }
                } catch (\Exception $e) {
                    // Skip files we can't read
                    continue;
                }
            }
        } catch (\Exception $e) {
            return;
        }
    }

    /**
     * Check for missing indexes
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @return array
     */
    protected function checkMissingIndexes($connection)
    {
        $results = [];
        try {
            $tables = $connection->fetchCol("SHOW TABLES");
            foreach ($tables as $table) {
                // Check for tables with many rows but few indexes
                $rowCount = $connection->fetchOne("SELECT COUNT(*) FROM `{$table}`");
                if ($rowCount > 10000) {
                    $indexes = $connection->fetchAll("SHOW INDEXES FROM `{$table}`");
                    $indexCount = count($indexes);
                    if ($indexCount < 3) {
                        $results[] = [
                            'file' => "Database: {$table}",
                            'line' => 0,
                            'issue' => 'missing_indexes',
                            'message' => "Large table '{$table}' ({$rowCount} rows) has only {$indexCount} indexes. Consider adding indexes on frequently queried columns.",
                            'severity' => 'High',
                            'category' => 'Database'
                        ];
                    }
                }
            }
        } catch (\Exception $e) {
            // Skip if we can't check
        }
        return $results;
    }

    /**
     * Check for large tables
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @return array
     */
    protected function checkLargeTables($connection)
    {
        $results = [];
        try {
            $tables = $connection->fetchCol("SHOW TABLES");
            foreach ($tables as $table) {
                $tableSize = $connection->fetchOne(
                    "SELECT ROUND(((data_length + index_length) / 1024 / 1024), 2) AS size_mb 
                     FROM information_schema.TABLES 
                     WHERE table_schema = DATABASE() AND table_name = ?",
                    [$table]
                );
                if ($tableSize > 100) { // Tables larger than 100MB
                    $results[] = [
                        'file' => "Database: {$table}",
                        'line' => 0,
                        'issue' => 'large_table',
                        'message' => "Table '{$table}' is large ({$tableSize} MB). Consider archiving old data or partitioning.",
                        'severity' => 'Medium',
                        'category' => 'Database'
                    ];
                }
            }
        } catch (\Exception $e) {
            // Skip if we can't check
        }
        return $results;
    }

    /**
     * Check for over-indexing
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @return array
     */
    protected function checkOverIndexing($connection)
    {
        $results = [];
        try {
            $tables = $connection->fetchCol("SHOW TABLES");
            foreach ($tables as $table) {
                $indexes = $connection->fetchAll("SHOW INDEXES FROM `{$table}`");
                if (count($indexes) > 10) {
                    $results[] = [
                        'file' => "Database: {$table}",
                        'line' => 0,
                        'issue' => 'over_indexing',
                        'message' => "Table '{$table}' has many indexes (" . count($indexes) . "). Too many indexes can slow down INSERT/UPDATE operations.",
                        'severity' => 'Low',
                        'category' => 'Database'
                    ];
                }
            }
        } catch (\Exception $e) {
            // Skip if we can't check
        }
        return $results;
    }

    /**
     * Check for slow query patterns
     *
     * @param \Magento\Framework\DB\Adapter\AdapterInterface $connection
     * @return array
     */
    protected function checkSlowQueries($connection)
    {
        $results = [];
        try {
            $slowQueryLog = $connection->fetchOne("SHOW VARIABLES LIKE 'slow_query_log'");
            if ($slowQueryLog && strpos($slowQueryLog, 'ON') === false) {
                $results[] = [
                    'file' => 'Database Configuration',
                    'line' => 0,
                    'issue' => 'slow_query_log_disabled',
                    'message' => 'Slow query log is disabled. Enable it to identify performance bottlenecks.',
                    'severity' => 'Medium',
                    'category' => 'Database'
                ];
            }
        } catch (\Exception $e) {
            // Skip if we can't check
        }
        return $results;
    }

    /**
     * Check for large log files
     *
     * @param string $logPath
     * @param string $rootPath
     * @return array
     */
    protected function checkLargeLogFiles($logPath, $rootPath)
    {
        $results = [];
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($logPath, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getSize() > 10 * 1024 * 1024) { // Files larger than 10MB
                    $relativePath = str_replace($rootPath . '/', '', $file->getRealPath());
                    $sizeMB = round($file->getSize() / 1024 / 1024, 2);
                    $results[] = [
                        'file' => $relativePath,
                        'line' => 0,
                        'issue' => 'large_log_file',
                        'message' => "Large log file ({$sizeMB} MB). Consider rotating or cleaning old logs.",
                        'severity' => 'Medium',
                        'category' => 'Logging'
                    ];
                }
            }
        } catch (\Exception $e) {
            // Skip if we can't check
        }
        return $results;
    }

    /**
     * Check for unminified assets
     *
     * @param string $staticPath
     * @param string $rootPath
     * @return array
     */
    protected function checkUnminifiedAssets($staticPath, $rootPath)
    {
        $results = [];
        // This is a simplified check - in practice, you'd check if minification is enabled
        return $results;
    }

    /**
     * Check for large media files
     *
     * @param string $mediaPath
     * @param string $rootPath
     * @return array
     */
    protected function checkLargeMediaFiles($mediaPath, $rootPath)
    {
        $results = [];
        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($mediaPath, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            $largeFiles = 0;
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $extension = strtolower($file->getExtension());
                    if (in_array($extension, ['jpg', 'jpeg', 'png', 'gif']) && $file->getSize() > 2 * 1024 * 1024) {
                        $largeFiles++;
                    }
                }
            }

            if ($largeFiles > 100) {
                $results[] = [
                    'file' => 'pub/media',
                    'line' => 0,
                    'issue' => 'large_media_files',
                    'message' => "Found {$largeFiles} large image files (>2MB). Consider optimizing images for web.",
                    'severity' => 'Medium',
                    'category' => 'Media'
                ];
            }
        } catch (\Exception $e) {
            // Skip if we can't check
        }
        return $results;
    }
}

