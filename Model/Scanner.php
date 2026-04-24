<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem\DirectoryList;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

class Scanner
{
    protected $dir;
    protected $moduleList;
    protected $componentRegistrar;

    protected $rules = [
        'security' => [
            'object_manager' => [
                'pattern' => '/ObjectManager::getInstance/',
                'message' => 'Direct ObjectManager usage detected. Use Dependency Injection instead.',
                'severity' => 'High'
            ],
            'hardcoded_secret_key' => [
                'pattern' => '/(secret_key|api_key|access_token|private_key)\s*=\s*[\'"][^\'"]{10,}[\'"]/i',
                'message' => 'Possible hardcoded secret/API key detected. Store secrets in secure config or environment, not in source code.',
                'severity' => 'Critical'
            ],
            'raw_sql' => [
                'pattern' => '/(SELECT|INSERT|UPDATE|DELETE)\s+.*FROM/i',
                'message' => 'Possible raw SQL query detected. Use Collections or Repositories.',
                'severity' => 'High'
            ],
            'php_debug' => [
                'pattern' => '/(var_dump|print_r|phpinfo|die|exit)\s*\(/',
                'message' => 'Debug code left in production.',
                'severity' => 'Medium'
            ],
            'raw_curl' => [
                'pattern' => '/curl_init\s*\(/',
                'message' => 'Raw cURL usage. Use Magento\Framework\HTTP\Client.',
                'severity' => 'Medium'
            ],
            'weak_hash' => [
                'pattern' => '/(md5|sha1)\s*\(/',
                'message' => 'Weak hashing algorithm detected.',
                'severity' => 'Low'
            ],
            'superglobals' => [
                'pattern' => '/(\$_GET|\$_POST|\$_REQUEST|\$_FILES)/',
                'message' => 'Direct Superglobal usage. Use Request object.',
                'severity' => 'High'
            ],
            'xss_vulnerability' => [
                'pattern' => '/echo\s+\$.*;/i',
                'message' => 'Potential unescaped output (XSS). Use $escaper or block methods.',
                'severity' => 'High'
            ],
            'chmod_usage' => [
                'pattern' => '/chmod\s*\(/',
                'message' => 'Runtime permission changes detected.',
                'severity' => 'High'
            ],
            'unescaped_phtml_output' => [
                'pattern' => '/<\?=\s*\$(?!block->escape|escaper->escape)/',
                'message' => 'Short echo tag in PHTML without explicit escaping. Use $block->escapeHtml or $escaper.',
                'severity' => 'High'
            ],
            'file_upload_tmp_name' => [
                'pattern' => '/tmp_name/',
                'message' => 'File upload handling detected. Verify proper validation and security checks.',
                'severity' => 'Medium'
            ],
            'file_upload_move_uploaded_file' => [
                'pattern' => '/move_uploaded_file\s*\(/',
                'message' => 'Direct move_uploaded_file usage. Ensure validation and safe destination paths.',
                'severity' => 'High'
            ]
        ],
        'coding_standard' => [
            'helper_usage' => [
                'pattern' => '/\$this->helper\(/',
                'message' => 'Helper usage in templates is discouraged. Use ViewModels.',
                'severity' => 'Low'
            ],
            'writer_log' => [
                'pattern' => '/Zend_Log_Writer_Stream/',
                'message' => 'Direct Zend Log usage. Use Psr\Log\LoggerInterface.',
                'severity' => 'Medium'
            ],
            'collection_load' => [
                'pattern' => '/->load\(\)/',
                'message' => 'Collection ->load() call detected. Avoid loading full collections without filters.',
                'severity' => 'Medium'
            ],
            'unfiltered_get_collection' => [
                'pattern' => '/getCollection\(\)/',
                'message' => 'getCollection() call detected. Ensure results are filtered and not fully loaded.',
                'severity' => 'Medium'
            ],
            'logger_inside_foreach' => [
                'pattern' => '/foreach\s*\(.*\)\s*\{[\s\S]*?logger->/m',
                'message' => 'Potential logging inside a foreach loop. This may cause performance issues.',
                'severity' => 'Low'
            ],
            'preference_xml' => [
                'pattern' => '/<preference[^>]+for=./',
                'message' => 'Preference declaration found. Ensure preferences are really needed and documented.',
                'severity' => 'Low'
            ],
            'plugin_xml' => [
                'pattern' => '/<type[^>]+plugin=./',
                'message' => 'Plugin configuration found. Review plugin usage and sort order.',
                'severity' => 'Low'
            ]
        ]
    ];

    public function __construct(
        DirectoryList $dir,
        \Magento\Framework\Module\ModuleListInterface $moduleList,
        \Magento\Framework\Component\ComponentRegistrarInterface $componentRegistrar
    ) {
        $this->dir = $dir;
        $this->moduleList = $moduleList;
        $this->componentRegistrar = $componentRegistrar;
    }

    /**
     * Scan a specific module or 'all'
     */
    public function scanModule($moduleName)
    {
        $results = [];

        if ($moduleName === 'all') {
            $modules = $this->moduleList->getNames();
            foreach ($modules as $mod) {
                $results = array_merge($results, $this->scanSpecificModule($mod));
            }
        } else {
            $results = $this->scanSpecificModule($moduleName);
        }

        return $results;
    }

    public function scanSpecificModule($moduleName)
    {
        $path = $this->componentRegistrar->getPath(
            \Magento\Framework\Component\ComponentRegistrar::MODULE,
            $moduleName
        );

        if (!$path || !is_dir($path)) {
            return [];
        }

        return $this->scanDirectory($path, $moduleName);
    }

    public function scanDirectory($path, $moduleName)
    {
        $issues = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path));

        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['php', 'phtml', 'xml', 'js'])) {
                $content = file_get_contents($file->getPathname());
                $lines = explode("\n", $content);
                $relativePath = str_replace(BP . '/', '', $file->getPathname());

                foreach ($this->rules as $category => $rules) {
                    foreach ($rules as $ruleKey => $rule) {
                        if (preg_match_all($rule['pattern'], $content, $matches, PREG_OFFSET_CAPTURE)) {
                            // Find specific lines for matches
                            foreach ($lines as $lineNum => $lineContent) {
                                if (preg_match($rule['pattern'], $lineContent)) {
                                    $issues[] = [
                                        'module'   => $moduleName,
                                        'file'     => $relativePath,
                                        'line'     => $lineNum + 1,
                                        'category' => $category,
                                        'issue'    => $ruleKey,
                                        'message'  => $rule['message'],
                                        'severity' => $rule['severity'],
                                        'content'  => trim(substr($lineContent, 0, 100))
                                    ];
                                }
                            }
                        }
                    }
                }

                /**
                 * Heuristic CSRF check for controllers:
                 * - If file is a Controller PHP class
                 * - And it reads request data ($this->getRequest()->getParam / getParams / getPost / isPost)
                 * - And the file does NOT reference CsrfAwareActionInterface
                 *
                 * then flag as a potential missing CSRF protection issue.
                 */
                if ($file->getExtension() === 'php' && strpos($relativePath, '/Controller/') !== false) {
                    $implementsCsrfAware = (bool)preg_match('/CsrfAwareActionInterface/', $content);
                    if (!$implementsCsrfAware) {
                        foreach ($lines as $lineNum => $lineContent) {
                            if (preg_match('/getRequest\(\)->(getParam|getParams|getPost|isPost)\s*\(/', $lineContent)) {
                                $issues[] = [
                                    'module'   => $moduleName,
                                    'file'     => $relativePath,
                                    'line'     => $lineNum + 1,
                                    'category' => 'security',
                                    'issue'    => 'missing_csrf_protection',
                                    'message'  => 'Controller reads request data without CsrfAwareActionInterface. Manually review CSRF protection for this action.',
                                    'severity' => 'High',
                                    'content'  => trim(substr($lineContent, 0, 100))
                                ];
                                // Only need one hit per file to warn.
                                break;
                            }
                        }
                    }
                }

                /**
                 * Additional coding‑standard heuristics to align with the
                 * external Tap report (docblocks, naming, types, commented
                 * code, error handling, magic numbers/strings).
                 */
                $docblockFlagged       = false;
                $namingFlagged         = false;
                $typesFlagged          = false;
                $commentedCodeFlagged  = false;
                $errorHandlingFlagged  = false;
                $magicNumbersFlagged   = false;

                foreach ($lines as $lineNum => $lineContent) {
                    $trimmed = trim($lineContent);

                    // Missing DocBlocks: function without preceding /** within 3 lines
                    if (!$docblockFlagged && preg_match('/function\s+[a-zA-Z0-9_]+\s*\(/', $lineContent)) {
                        $hasDocblock = false;
                        for ($i = max(0, $lineNum - 3); $i < $lineNum; $i++) {
                            if (preg_match('/^\s*\/\*\*/', $lines[$i])) {
                                $hasDocblock = true;
                                break;
                            }
                        }
                        if (!$hasDocblock) {
                            $issues[] = [
                                'module'   => $moduleName,
                                'file'     => $relativePath,
                                'line'     => $lineNum + 1,
                                'category' => 'coding_standard',
                                'issue'    => 'missing_docblocks',
                                'message'  => 'Method is missing a PHPDoc block. Add docblocks with parameter and return types.',
                                'severity' => 'Low',
                                'content'  => trim(substr($lineContent, 0, 100))
                            ];
                            $docblockFlagged = true;
                        }
                    }

                    // Inconsistent naming conventions: snake_case variables
                    if (!$namingFlagged && preg_match('/\$[a-z0-9]+_[a-z0-9_]+/', $lineContent)) {
                        $issues[] = [
                            'module'   => $moduleName,
                            'file'     => $relativePath,
                            'line'     => $lineNum + 1,
                            'category' => 'coding_standard',
                            'issue'    => 'inconsistent_naming_conventions',
                            'message'  => 'Snake_case naming detected. Use consistent camelCase naming for variables and methods.',
                            'severity' => 'Low',
                            'content'  => trim(substr($lineContent, 0, 100))
                        ];
                        $namingFlagged = true;
                    }

                    // Missing type declarations: function signature without return type
                    if (
                        !$typesFlagged
                        && preg_match('/function\s+[a-zA-Z0-9_]+\s*\([^)]*\)\s*{/', $lineContent)
                        && strpos($lineContent, '):') === false
                    ) {
                        $issues[] = [
                            'module'   => $moduleName,
                            'file'     => $relativePath,
                            'line'     => $lineNum + 1,
                            'category' => 'coding_standard',
                            'issue'    => 'missing_type_declarations',
                            'message'  => 'Method is missing a return type declaration and/or parameter type hints.',
                            'severity' => 'Medium',
                            'content'  => trim(substr($lineContent, 0, 100))
                        ];
                        $typesFlagged = true;
                    }

                    // Commented code: commented lines that look like executable code
                    if (
                        !$commentedCodeFlagged
                        && preg_match('/^\s*(\/\/|#|\/\*).*(if\s*\(|for\s*\(|foreach\s*\(|while\s*\(|return\s+|\$[a-zA-Z0-9_]+\s*=)/', $lineContent)
                    ) {
                        $issues[] = [
                            'module'   => $moduleName,
                            'file'     => $relativePath,
                            'line'     => $lineNum + 1,
                            'category' => 'coding_standard',
                            'issue'    => 'commented_code',
                            'message'  => 'Commented‑out code detected. Remove dead code or keep it in version control history.',
                            'severity' => 'Low',
                            'content'  => trim(substr($lineContent, 0, 100))
                        ];
                        $commentedCodeFlagged = true;
                    }

                    // Inconsistent error handling: catch blocks (heuristic)
                    if (!$errorHandlingFlagged && preg_match('/catch\s*\(/', $lineContent)) {
                        $issues[] = [
                            'module'   => $moduleName,
                            'file'     => $relativePath,
                            'line'     => $lineNum + 1,
                            'category' => 'coding_standard',
                            'issue'    => 'inconsistent_error_handling',
                            'message'  => 'Exception catch block detected. Ensure errors are consistently logged and handled.',
                            'severity' => 'Medium',
                            'content'  => trim(substr($lineContent, 0, 100))
                        ];
                        $errorHandlingFlagged = true;
                    }

                    // Magic numbers / strings: numeric literals other than 0/1/-1
                    if (
                        !$magicNumbersFlagged
                        && preg_match('/[^0-9](\d{2,}|0\.\d+)/', $lineContent)
                    ) {
                        $issues[] = [
                            'module'   => $moduleName,
                            'file'     => $relativePath,
                            'line'     => $lineNum + 1,
                            'category' => 'coding_standard',
                            'issue'    => 'magic_numbers_and_strings',
                            'message'  => 'Magic numbers or literals detected. Extract them into constants to improve maintainability.',
                            'severity' => 'Low',
                            'content'  => trim(substr($lineContent, 0, 100))
                        ];
                        $magicNumbersFlagged = true;
                    }
                }
            }
        }
        return $issues;
    }
    
    public function getModuleList()
    {
        return $this->moduleList->getNames();
    }
}

