<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;
use Magento\Framework\App\Filesystem\DirectoryList as AppDirectoryList;
use RecursiveIteratorIterator;
use RecursiveDirectoryIterator;

class FileIntegrityScanner
{
    protected $directoryList;
    protected $fileDriver;
    protected $baselineFile;

    /**
     * Directories to monitor for file integrity
     */
    protected $monitoredDirectories = [
        'app/code',
        'app/design',
        'app/etc',
        'lib',
        'pub/static',
        'pub/media',
        'var'
    ];

    /**
     * File extensions to monitor
     */
    protected $monitoredExtensions = [
        'php', 'phtml', 'js', 'xml', 'css', 'less', 'scss',
        'sql', 'sh', 'py', 'rb', 'pl', 'conf', 'ini'
    ];

    /**
     * Directories to exclude from scanning
     */
    protected $excludedPaths = [
        'var/cache',
        'var/page_cache',
        'var/session',
        'var/tmp',
        'var/log',
        'var/generation',
        'var/di',
        'var/view_preprocessed',
        'pub/static/_cache',
        'pub/media/catalog',
        'pub/media/wysiwyg',
        'vendor'
    ];

    public function __construct(
        DirectoryList $directoryList,
        File $fileDriver
    ) {
        $this->directoryList = $directoryList;
        $this->fileDriver = $fileDriver;
        $this->baselineFile = $this->directoryList->getPath(AppDirectoryList::VAR_DIR) . '/codeaudit/file_integrity_baseline.json';
    }

    /**
     * Scan files and create/update baseline
     *
     * @return array
     */
    public function scanFiles()
    {
        $results = [];
        $rootPath = $this->directoryList->getRoot();
        $fileHashes = [];

        foreach ($this->monitoredDirectories as $dir) {
            $fullPath = $rootPath . '/' . $dir;
            if (!$this->fileDriver->isExists($fullPath)) {
                continue;
            }

            $this->scanDirectory($fullPath, $rootPath, $fileHashes);
        }

        // Save baseline
        $this->saveBaseline($fileHashes);

        return [
            'total_files' => count($fileHashes),
            'baseline_created' => true,
            'timestamp' => date('Y-m-d H:i:s')
        ];
    }

    /**
     * Compare current files against baseline
     *
     * @return array
     */
    public function compareWithBaseline()
    {
        $results = [
            'modified' => [],
            'added' => [],
            'deleted' => [],
            'unchanged' => 0,
            'total_scanned' => 0
        ];

        $baseline = $this->loadBaseline();
        if (empty($baseline)) {
            return [
                'error' => 'No baseline found. Please create a baseline first by running a scan.',
                'modified' => [],
                'added' => [],
                'deleted' => [],
                'unchanged' => 0,
                'total_scanned' => 0
            ];
        }

        $rootPath = $this->directoryList->getRoot();
        $currentFiles = [];

        // Scan current files
        foreach ($this->monitoredDirectories as $dir) {
            $fullPath = $rootPath . '/' . $dir;
            if (!$this->fileDriver->isExists($fullPath)) {
                continue;
            }

            $this->scanDirectory($fullPath, $rootPath, $currentFiles);
        }

        $results['total_scanned'] = count($currentFiles);

        // Compare with baseline
        foreach ($currentFiles as $relativePath => $fileInfo) {
            if (isset($baseline[$relativePath])) {
                if ($baseline[$relativePath]['hash'] !== $fileInfo['hash']) {
                    // File modified
                    $results['modified'][] = [
                        'file' => $relativePath,
                        'old_hash' => $baseline[$relativePath]['hash'],
                        'new_hash' => $fileInfo['hash'],
                        'old_size' => $baseline[$relativePath]['size'],
                        'new_size' => $fileInfo['size'],
                        'old_mtime' => $baseline[$relativePath]['mtime'],
                        'new_mtime' => $fileInfo['mtime'],
                        'severity' => $this->getSeverity($relativePath)
                    ];
                } else {
                    $results['unchanged']++;
                }
            } else {
                // New file added
                $results['added'][] = [
                    'file' => $relativePath,
                    'hash' => $fileInfo['hash'],
                    'size' => $fileInfo['size'],
                    'mtime' => $fileInfo['mtime'],
                    'severity' => $this->getSeverity($relativePath)
                ];
            }
        }

        // Check for deleted files
        foreach ($baseline as $relativePath => $fileInfo) {
            if (!isset($currentFiles[$relativePath])) {
                $results['deleted'][] = [
                    'file' => $relativePath,
                    'hash' => $fileInfo['hash'],
                    'size' => $fileInfo['size'],
                    'mtime' => $fileInfo['mtime'],
                    'severity' => $this->getSeverity($relativePath)
                ];
            }
        }

        return $results;
    }

    /**
     * Recursively scan directory
     *
     * @param string $dirPath
     * @param string $rootPath
     * @param array &$fileHashes
     * @return void
     */
    protected function scanDirectory($dirPath, $rootPath, &$fileHashes)
    {
        try {
            if (!$this->fileDriver->isExists($dirPath) || !$this->fileDriver->isDirectory($dirPath)) {
                return;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $dirPath,
                    RecursiveDirectoryIterator::SKIP_DOTS | RecursiveDirectoryIterator::FOLLOW_SYMLINKS
                ),
                RecursiveIteratorIterator::SELF_FIRST
            );

            foreach ($iterator as $file) {
                if ($file->isDir()) {
                    continue;
                }

                $filePath = str_replace('\\', '/', $file->getRealPath());
                $relativePath = str_replace($rootPath . '/', '', $filePath);
                
                // Skip excluded paths
                if ($this->isExcluded($relativePath)) {
                    continue;
                }

                // Check if file extension is monitored
                $extension = strtolower($file->getExtension());
                if (in_array($extension, $this->monitoredExtensions) || empty($this->monitoredExtensions)) {
                    $fileHashes[$relativePath] = $this->getFileInfo($filePath, $relativePath);
                }
            }
        } catch (\Exception $e) {
            // Skip directories we can't read (permissions, etc.)
            return;
        }
    }

    /**
     * Get file information and hash
     *
     * @param string $filePath
     * @param string $relativePath
     * @return array
     */
    protected function getFileInfo($filePath, $relativePath)
    {
        try {
            $content = $this->fileDriver->fileGetContents($filePath);
            $hash = hash('sha256', $content);
            $stat = $this->fileDriver->stat($filePath);
            
            return [
                'hash' => $hash,
                'size' => $stat['size'] ?? 0,
                'mtime' => isset($stat['mtime']) ? date('Y-m-d H:i:s', $stat['mtime']) : '',
                'path' => $relativePath
            ];
        } catch (\Exception $e) {
            return [
                'hash' => '',
                'size' => 0,
                'mtime' => '',
                'path' => $relativePath,
                'error' => $e->getMessage()
            ];
        }
    }

    /**
     * Check if path should be excluded
     *
     * @param string $path
     * @return bool
     */
    protected function isExcluded($path)
    {
        foreach ($this->excludedPaths as $excluded) {
            if (strpos($path, $excluded) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Get severity based on file path
     *
     * @param string $filePath
     * @return string
     */
    protected function getSeverity($filePath)
    {
        // Critical files
        if (strpos($filePath, 'app/etc/env.php') !== false ||
            strpos($filePath, 'app/etc/config.php') !== false ||
            strpos($filePath, 'app/etc/di.xml') !== false ||
            strpos($filePath, 'app/etc/webapi.xml') !== false) {
            return 'Critical';
        }

        // High priority - core application files
        if (strpos($filePath, 'app/code/') === 0 ||
            strpos($filePath, 'app/design/') === 0 ||
            strpos($filePath, 'lib/') === 0) {
            return 'High';
        }

        // Medium priority - static files
        if (strpos($filePath, 'pub/static/') === 0 ||
            strpos($filePath, 'pub/media/') === 0) {
            return 'Medium';
        }

        return 'Low';
    }

    /**
     * Save baseline to file
     *
     * @param array $fileHashes
     * @return void
     */
    protected function saveBaseline($fileHashes)
    {
        $baselineDir = dirname($this->baselineFile);
        if (!$this->fileDriver->isExists($baselineDir)) {
            $this->fileDriver->createDirectory($baselineDir, 0755);
        }

        $data = [
            'timestamp' => date('Y-m-d H:i:s'),
            'total_files' => count($fileHashes),
            'files' => $fileHashes
        ];

        $this->fileDriver->filePutContents($this->baselineFile, json_encode($data, JSON_PRETTY_PRINT));
    }

    /**
     * Load baseline from file
     *
     * @return array
     */
    protected function loadBaseline()
    {
        if (!$this->fileDriver->isExists($this->baselineFile)) {
            return [];
        }

        try {
            $content = $this->fileDriver->fileGetContents($this->baselineFile);
            $data = json_decode($content, true);
            return $data['files'] ?? [];
        } catch (\Exception $e) {
            return [];
        }
    }

    /**
     * Get baseline info
     *
     * @return array
     */
    public function getBaselineInfo()
    {
        if (!$this->fileDriver->isExists($this->baselineFile)) {
            return [
                'exists' => false,
                'message' => 'No baseline found. Run a scan to create one.'
            ];
        }

        try {
            $content = $this->fileDriver->fileGetContents($this->baselineFile);
            $data = json_decode($content, true);
            return [
                'exists' => true,
                'timestamp' => $data['timestamp'] ?? 'Unknown',
                'total_files' => $data['total_files'] ?? 0
            ];
        } catch (\Exception $e) {
            return [
                'exists' => false,
                'message' => 'Error reading baseline: ' . $e->getMessage()
            ];
        }
    }
}

