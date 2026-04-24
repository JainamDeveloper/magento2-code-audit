<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\ResourceConnection;

class DbScanner
{
    protected $resourceConnection;

    protected $maliciousPatterns = [
        'base64_decode' => [
            'pattern' => '/base64_decode\s*\(/i',
            'message' => 'Base64 decode function detected. Often used to obfuscate malicious code.',
            'severity' => 'High'
        ],
        'eval' => [
            'pattern' => '/eval\s*\(/i',
            'message' => 'eval() function detected. This is extremely dangerous and often used in malware.',
            'severity' => 'Critical'
        ],
        'exec_system' => [
            'pattern' => '/(exec|system|shell_exec|passthru|proc_open|popen)\s*\(/i',
            'message' => 'System execution function detected. Can be used to run arbitrary commands.',
            'severity' => 'Critical'
        ],
        'file_operations' => [
            'pattern' => '/(file_get_contents|file_put_contents|fwrite|fopen)\s*\(.*\$_(GET|POST|REQUEST)/i',
            'message' => 'File operations with user input detected. Potential file inclusion vulnerability.',
            'severity' => 'High'
        ],
        'php_tag_in_content' => [
            'pattern' => '/<\?php|\?>/',
            'message' => 'PHP tags detected in content. May indicate injected PHP code.',
            'severity' => 'High'
        ],
        'script_tag' => [
            'pattern' => '/<script[^>]*>.*(eval|document\.write|innerHTML|outerHTML).*<\/script>/is',
            'message' => 'Suspicious JavaScript with eval or DOM manipulation detected.',
            'severity' => 'Medium'
        ],
        'iframe_src' => [
            'pattern' => '/<iframe[^>]*src\s*=\s*["\']?javascript:/i',
            'message' => 'JavaScript iframe detected. Often used for malicious redirects.',
            'severity' => 'High'
        ],
        'obfuscated_code' => [
            'pattern' => '/(chr\s*\(|hex2bin|str_rot13|gzinflate|gzuncompress).*eval/i',
            'message' => 'Obfuscated code with eval detected. Common malware technique.',
            'severity' => 'Critical'
        ],
        'remote_file_inclusion' => [
            'pattern' => '/(include|require|include_once|require_once)\s*\(.*http[s]?:\/\//i',
            'message' => 'Remote file inclusion detected. Can load malicious code from external sources.',
            'severity' => 'Critical'
        ],
        'database_manipulation' => [
            'pattern' => '/(DROP\s+TABLE|DELETE\s+FROM|TRUNCATE|ALTER\s+TABLE).*\$_(GET|POST|REQUEST)/i',
            'message' => 'Database manipulation with user input detected. Potential SQL injection.',
            'severity' => 'Critical'
        ]
    ];

    protected $tablesToScan = [
        'cms_block' => ['content'],
        'cms_page' => ['content', 'content_heading'],
        'email_template' => ['template_text', 'template_styles'],
        'widget_instance' => ['widget_parameters'],
        'core_config_data' => ['value'],
        'newsletter_subscriber' => ['subscriber_email'],
        'sales_order' => ['customer_email'],
        'customer_entity' => ['email']
    ];

    protected $tableIdColumns = [
        'cms_block' => 'block_id',
        'cms_page' => 'page_id',
        'email_template' => 'template_id',
        'widget_instance' => 'instance_id',
        'core_config_data' => 'config_id',
        'newsletter_subscriber' => 'subscriber_id',
        'sales_order' => 'entity_id',
        'customer_entity' => 'entity_id'
    ];

    /**
     * Batch size for processing rows (to avoid memory issues)
     */
    protected $batchSize = 100;

    public function __construct(
        ResourceConnection $resourceConnection
    ) {
        $this->resourceConnection = $resourceConnection;
    }

    /**
     * Scan database for malicious scripts
     *
     * @return array
     * @throws \Exception
     */
    public function scan()
    {
        $results = [];
        $errors = [];
        
        try {
            $connection = $this->resourceConnection->getConnection();
        } catch (\Exception $e) {
            throw new \Exception('Failed to establish database connection: ' . $e->getMessage());
        }

        foreach ($this->tablesToScan as $tableName => $columns) {
            try {
                $table = $this->resourceConnection->getTableName($tableName);
                
                // Check if table exists
                if (!$connection->isTableExists($table)) {
                    continue;
                }

                foreach ($columns as $column) {
                    try {
                        // Check if column exists
                        $tableInfo = $connection->describeTable($table);
                        if (!isset($tableInfo[$column])) {
                            continue;
                        }

                        // Get ID column for ordering/pagination
                        $idColumn = $this->tableIdColumns[$tableName] ?? null;
                        if (!$idColumn) {
                            // Try to find a primary key or common ID column
                            foreach ($tableInfo as $colName => $colInfo) {
                                if (isset($colInfo['PRIMARY']) && $colInfo['PRIMARY']) {
                                    $idColumn = $colName;
                                    break;
                                }
                            }
                            if (!$idColumn) {
                                // Try common ID column names
                                $commonIds = ['entity_id', 'id', 'block_id', 'page_id', 'template_id', 'instance_id', 'config_id', 'subscriber_id'];
                                foreach ($commonIds as $commonId) {
                                    if (isset($tableInfo[$commonId])) {
                                        $idColumn = $commonId;
                                        break;
                                    }
                                }
                            }
                        }

                        // Process rows in batches to avoid memory issues
                        $offset = 0;
                        $hasMoreRows = true;

                        while ($hasMoreRows) {
                            // Fetch rows in batches
                            $select = $connection->select()
                                ->from($table, ['*'])
                                ->where($connection->quoteIdentifier($column) . ' IS NOT NULL')
                                ->where($connection->quoteIdentifier($column) . ' != ?', '')
                                ->limit($this->batchSize, $offset);
                            
                            // Add ordering if we have an ID column
                            if ($idColumn && isset($tableInfo[$idColumn])) {
                                $select->order($connection->quoteIdentifier($idColumn) . ' ASC');
                            }

                            $rows = $connection->fetchAll($select);

                            if (empty($rows)) {
                                $hasMoreRows = false;
                                break;
                            }

                            // Process this batch
                            foreach ($rows as $row) {
                                $content = $row[$column] ?? '';
                                if (empty($content) || !is_string($content)) {
                                    continue;
                                }

                                // Get row ID
                                $rowId = 'N/A';
                                if ($idColumn && isset($row[$idColumn])) {
                                    $rowId = $row[$idColumn];
                                } else {
                                    // Fallback: try common ID column names
                                    $rowId = $row['block_id'] ?? $row['page_id'] ?? $row['template_id'] ?? $row['instance_id'] ?? $row['config_id'] ?? $row['subscriber_id'] ?? $row['entity_id'] ?? $row['id'] ?? 'N/A';
                                }

                                // Scan content against malicious patterns
                                foreach ($this->maliciousPatterns as $ruleKey => $rule) {
                                    try {
                                        if (preg_match($rule['pattern'], $content, $matches)) {
                                            $results[] = [
                                                'table' => $tableName,
                                                'column' => $column,
                                                'row_id' => $rowId,
                                                'issue' => $ruleKey,
                                                'message' => $rule['message'],
                                                'severity' => $rule['severity'],
                                                'content' => $this->truncateContent($content, 200),
                                                'match' => $matches[0] ?? ''
                                            ];
                                        }
                                    } catch (\Exception $e) {
                                        // Log pattern matching error but continue
                                        $errors[] = "Error scanning pattern '{$ruleKey}' in table '{$tableName}', column '{$column}': " . $e->getMessage();
                                    }
                                }
                            }

                            // Check if we got fewer rows than batch size (last batch)
                            if (count($rows) < $this->batchSize) {
                                $hasMoreRows = false;
                            } else {
                                $offset += $this->batchSize;
                            }

                            // Free memory
                            unset($rows);
                            
                            // Force garbage collection periodically
                            if ($offset % ($this->batchSize * 10) == 0) {
                                gc_collect_cycles();
                            }
                        }
                    } catch (\Exception $e) {
                        // Log column scanning error but continue
                        $errors[] = "Error scanning column '{$column}' in table '{$tableName}': " . $e->getMessage();
                        continue;
                    }
                }
            } catch (\Exception $e) {
                // Log table scanning error but continue
                $errors[] = "Error scanning table '{$tableName}': " . $e->getMessage();
                continue;
            }
        }

        // Return results even if there were some errors (non-critical)
        // Only log errors for debugging, but don't fail the entire scan
        return $results;
    }

    /**
     * Truncate content for display
     *
     * @param string $content
     * @param int $length
     * @return string
     */
    protected function truncateContent($content, $length = 200)
    {
        if (strlen($content) <= $length) {
            return $content;
        }
        return substr($content, 0, $length) . '...';
    }

    /**
     * Get prevention recommendations
     *
     * @return array
     */
    public function getPreventionRecommendations()
    {
        return [
            [
                'title' => 'Input Validation',
                'description' => 'Always validate and sanitize user input before storing in database. Use Magento\'s built-in validation and filtering mechanisms.',
                'priority' => 'High'
            ],
            [
                'title' => 'Output Escaping',
                'description' => 'Always escape output when displaying content from database. Use $block->escapeHtml() or $escaper in templates.',
                'priority' => 'High'
            ],
            [
                'title' => 'File Permissions',
                'description' => 'Set proper file permissions (644 for files, 755 for directories). Restrict write access to sensitive directories.',
                'priority' => 'High'
            ],
            [
                'title' => 'Database User Privileges',
                'description' => 'Use database user with minimal required privileges. Avoid using root user for application connections.',
                'priority' => 'High'
            ],
            [
                'title' => 'Regular Security Scans',
                'description' => 'Run this database scanner regularly (weekly/monthly) to detect any injected malicious code early.',
                'priority' => 'Medium'
            ],
            [
                'title' => 'WAF (Web Application Firewall)',
                'description' => 'Implement a WAF to block common attack patterns before they reach your application.',
                'priority' => 'Medium'
            ],
            [
                'title' => 'Content Security Policy (CSP)',
                'description' => 'Implement CSP headers to prevent XSS attacks and unauthorized script execution.',
                'priority' => 'Medium'
            ],
            [
                'title' => 'Admin Access Control',
                'description' => 'Restrict admin access, use strong passwords, enable 2FA, and limit admin user creation.',
                'priority' => 'High'
            ],
            [
                'title' => 'Keep Magento Updated',
                'description' => 'Regularly update Magento core and extensions to patch security vulnerabilities.',
                'priority' => 'High'
            ],
            [
                'title' => 'Monitor File Changes',
                'description' => 'Use file integrity monitoring to detect unauthorized file modifications.',
                'priority' => 'Medium'
            ]
        ];
    }
}

