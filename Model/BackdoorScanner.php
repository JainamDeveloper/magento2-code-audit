<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;

class BackdoorScanner
{
    protected $directoryList;
    protected $fileDriver;
    protected $rootPath;

    protected $suspiciousPatterns = [
        'eval_base64' => [
            'pattern' => '/eval\s*\(\s*base64_decode|eval\s*\(\s*.*base64/i',
            'severity' => 'Critical',
            'description' => 'eval() with base64_decode - common backdoor pattern'
        ],
        'eval_gzinflate' => [
            'pattern' => '/eval\s*\(\s*gzinflate|eval\s*\(\s*gzuncompress/i',
            'severity' => 'Critical',
            'description' => 'eval() with compression - obfuscated backdoor'
        ],
        'assert_eval' => [
            'pattern' => '/assert\s*\(\s*.*eval|assert\s*\(\s*.*base64/i',
            'severity' => 'Critical',
            'description' => 'assert() with eval - alternative backdoor method'
        ],
        'preg_replace_eval' => [
            'pattern' => '/preg_replace\s*\([^)]*\/e[^)]*\)/i',
            'severity' => 'Critical',
            'description' => 'preg_replace with /e modifier - code execution vulnerability'
        ],
        'create_function' => [
            'pattern' => '/create_function\s*\(/i',
            'severity' => 'High',
            'description' => 'create_function() - deprecated and often used in backdoors'
        ],
        'shell_exec' => [
            'pattern' => '/shell_exec\s*\(\s*\$_(GET|POST|REQUEST|COOKIE)/i',
            'severity' => 'Critical',
            'description' => 'shell_exec() with user input - command injection backdoor'
        ],
        'system_user_input' => [
            'pattern' => '/(system|exec|passthru|proc_open)\s*\(\s*\$_(GET|POST|REQUEST|COOKIE)/i',
            'severity' => 'Critical',
            'description' => 'System execution with user input - command injection'
        ],
        'file_put_contents_shell' => [
            'pattern' => '/file_put_contents\s*\([^,]+,\s*\$_(GET|POST|REQUEST)/i',
            'severity' => 'High',
            'description' => 'file_put_contents with user input - file write backdoor'
        ],
        'include_user_input' => [
            'pattern' => '/(include|require|include_once|require_once)\s*\(\s*\$_(GET|POST|REQUEST|COOKIE)/i',
            'severity' => 'High',
            'description' => 'File inclusion with user input - LFI/RFI vulnerability'
        ],
        'obfuscated_string' => [
            'pattern' => '/chr\s*\(\s*\d+\s*\)\s*\.\s*chr\s*\(\s*\d+\s*\)/i',
            'severity' => 'Medium',
            'description' => 'Obfuscated string construction - may hide malicious code'
        ],
        'hex_decode_eval' => [
            'pattern' => '/hex2bin|pack\s*\(\s*["\']H/i',
            'severity' => 'Medium',
            'description' => 'Hex encoding - may be used to obfuscate code'
        ],
        'suspicious_filename' => [
            'pattern' => '/\.(php|phtml|phps)\.(txt|jpg|gif|png|bak|old|tmp)$/i',
            'severity' => 'High',
            'description' => 'Suspicious file extension - PHP file with non-PHP extension'
        ],
        'c99_shell' => [
            'pattern' => '/c99shell|r57shell|wso|b374k/i',
            'severity' => 'Critical',
            'description' => 'Known backdoor shell signature detected'
        ],
        'base64_long' => [
            'pattern' => '/base64_decode\s*\([^)]{100,}/i',
            'severity' => 'High',
            'description' => 'Long base64 string - may contain obfuscated code'
        ],
        'backdoor_keywords' => [
            'pattern' => '/@ini_set|@set_time_limit|@error_reporting\s*\(\s*0\s*\)/i',
            'severity' => 'Medium',
            'description' => 'Error suppression with suspicious functions'
        ]
    ];

    protected $suspiciousFileNames = [
        '/c99\.php/i',
        '/r57\.php/i',
        '/wso\.php/i',
        '/shell\.php/i',
        '/backdoor\.php/i',
        '/cmd\.php/i',
        '/eval\.php/i',
        '/hack\.php/i',
        '/bypass\.php/i',
        '/\.php\.txt$/i',
        '/\.php\.jpg$/i',
        '/\.php\.gif$/i',
        '/\.php\.png$/i',
        '/config\.php\.bak/i',
        '/wp-config\.php\.bak/i',
        '/\.php\.old$/i',
        '/\.php\.tmp$/i'
    ];

    public function __construct(
        DirectoryList $directoryList,
        File $fileDriver
    ) {
        $this->directoryList = $directoryList;
        $this->fileDriver = $fileDriver;
        $this->rootPath = $directoryList->getRoot();
    }

    /**
     * Scan for backdoors in codebase
     */
    public function scanBackdoors($scanPaths = null)
    {
        if ($scanPaths === null) {
            $scanPaths = [
                $this->rootPath . '/app/code',
                $this->rootPath . '/app/design',
                $this->rootPath . '/pub',
                $this->rootPath . '/var'
            ];
        }

        $backdoors = [];
        $scannedFiles = 0;
        $maxFileSize = 5 * 1024 * 1024; // 5MB max

        foreach ($scanPaths as $path) {
            if (!$this->fileDriver->isDirectory($path)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }

                $filePath = $file->getPathname();
                $fileName = $file->getFilename();
                $fileSize = $file->getSize();

                // Skip large files
                if ($fileSize > $maxFileSize) {
                    continue;
                }

                // Skip binary files
                if (!$this->isTextFile($filePath)) {
                    continue;
                }

                $scannedFiles++;

                // Check suspicious filename
                $filenameIssues = $this->checkSuspiciousFilename($fileName, $filePath);
                if (!empty($filenameIssues)) {
                    $backdoors = array_merge($backdoors, $filenameIssues);
                }

                // Check file content
                try {
                    $content = $this->fileDriver->fileGetContents($filePath);
                    $contentIssues = $this->checkSuspiciousContent($content, $filePath, $fileName);
                    if (!empty($contentIssues)) {
                        $backdoors = array_merge($backdoors, $contentIssues);
                    }
                } catch (\Exception $e) {
                    // Skip files that can't be read
                    continue;
                }
            }
        }

        return [
            'backdoors' => $backdoors,
            'scanned_files' => $scannedFiles,
            'summary' => $this->generateSummary($backdoors)
        ];
    }

    /**
     * Check for suspicious filenames
     */
    protected function checkSuspiciousFilename($fileName, $filePath)
    {
        $issues = [];
        
        foreach ($this->suspiciousFileNames as $pattern) {
            if (preg_match($pattern, $fileName)) {
                $issues[] = [
                    'type' => 'Suspicious Filename',
                    'severity' => 'High',
                    'file' => $filePath,
                    'filename' => $fileName,
                    'pattern' => $pattern,
                    'description' => 'Filename matches known backdoor naming pattern',
                    'recommendation' => 'Review this file immediately and remove if unauthorized'
                ];
            }
        }

        return $issues;
    }

    /**
     * Check file content for suspicious patterns
     */
    protected function checkSuspiciousContent($content, $filePath, $fileName)
    {
        $issues = [];
        
        foreach ($this->suspiciousPatterns as $key => $patternData) {
            if (preg_match($patternData['pattern'], $content, $matches)) {
                $lineNumber = $this->getLineNumber($content, $matches[0]);
                
                $issues[] = [
                    'type' => $patternData['description'],
                    'severity' => $patternData['severity'],
                    'file' => $filePath,
                    'filename' => $fileName,
                    'pattern' => $key,
                    'line' => $lineNumber,
                    'match' => substr($matches[0], 0, 100), // First 100 chars
                    'description' => $patternData['description'],
                    'recommendation' => 'Review this code immediately. If unauthorized, remove the file.'
                ];
            }
        }

        return $issues;
    }

    /**
     * Get line number of a match in content
     */
    protected function getLineNumber($content, $search)
    {
        $pos = strpos($content, $search);
        if ($pos === false) {
            return null;
        }
        return substr_count(substr($content, 0, $pos), "\n") + 1;
    }

    /**
     * Check if file is a text file
     */
    protected function isTextFile($filePath)
    {
        $extension = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $textExtensions = ['php', 'phtml', 'phps', 'js', 'html', 'htm', 'xml', 'txt', 'json', 'css', 'less', 'scss'];
        
        if (in_array($extension, $textExtensions)) {
            return true;
        }

        // Check MIME type for files without extension
        try {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mimeType = finfo_file($finfo, $filePath);
            finfo_close($finfo);
            
            return strpos($mimeType, 'text/') === 0 || 
                   strpos($mimeType, 'application/x-php') === 0 ||
                   strpos($mimeType, 'application/xml') === 0 ||
                   strpos($mimeType, 'application/json') === 0;
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Generate summary statistics
     */
    protected function generateSummary($backdoors)
    {
        $summary = [
            'total' => count($backdoors),
            'critical' => 0,
            'high' => 0,
            'medium' => 0,
            'low' => 0
        ];

        foreach ($backdoors as $backdoor) {
            $severity = strtolower($backdoor['severity'] ?? 'medium');
            if (isset($summary[$severity])) {
                $summary[$severity]++;
            }
        }

        return $summary;
    }
}

