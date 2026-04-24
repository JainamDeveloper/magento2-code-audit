<?php
namespace Anvayapravaha\CodeAudit\Model;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Filesystem\Driver\File;

class ApiScanner
{
    protected $directoryList;
    protected $fileDriver;
    protected $rootPath;

    public function __construct(
        DirectoryList $directoryList,
        File $fileDriver
    ) {
        $this->directoryList = $directoryList;
        $this->fileDriver = $fileDriver;
        $this->rootPath = $this->directoryList->getRoot();
    }

    /**
     * Get all REST APIs from webapi.xml files
     *
     * @return array
     */
    public function getAllRestApis()
    {
        $apis = [];
        $webapiFiles = $this->findWebapiFiles();
        
        foreach ($webapiFiles as $file) {
            $routes = $this->parseWebapiFile($file);
            $apis = array_merge($apis, $routes);
        }
        
        // Sort by URL
        usort($apis, function($a, $b) {
            return strcmp($a['url'], $b['url']);
        });
        
        return $apis;
    }

    /**
     * Get all GraphQL APIs from schema.graphqls files
     *
     * @return array
     */
    public function getAllGraphQlApis()
    {
        $apis = [];
        $schemaFiles = $this->findSchemaFiles();
        
        foreach ($schemaFiles as $file) {
            $queries = $this->parseSchemaFile($file);
            $apis = array_merge($apis, $queries);
        }
        
        // Sort by query name
        usort($apis, function($a, $b) {
            return strcmp($a['name'], $b['name']);
        });
        
        return $apis;
    }

    /**
     * Find all webapi.xml files
     *
     * @return array
     */
    protected function findWebapiFiles()
    {
        $files = [];
        $paths = [
            $this->rootPath . '/app/code',
            $this->rootPath . '/vendor'
        ];
        
        foreach ($paths as $basePath) {
            if ($this->fileDriver->isExists($basePath)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($basePath, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );
                
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getFilename() === 'webapi.xml') {
                        $files[] = $file->getPathname();
                    }
                }
            }
        }
        
        return $files;
    }

    /**
     * Find all schema.graphqls files
     *
     * @return array
     */
    protected function findSchemaFiles()
    {
        $files = [];
        $paths = [
            $this->rootPath . '/app/code',
            $this->rootPath . '/vendor'
        ];
        
        foreach ($paths as $basePath) {
            if ($this->fileDriver->isExists($basePath)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($basePath, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );
                
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getFilename() === 'schema.graphqls') {
                        $files[] = $file->getPathname();
                    }
                }
            }
        }
        
        return $files;
    }

    /**
     * Parse webapi.xml file
     *
     * @param string $filePath
     * @return array
     */
    protected function parseWebapiFile($filePath)
    {
        $routes = [];
        
        if (!$this->fileDriver->isExists($filePath)) {
            return $routes;
        }
        
        try {
            $xml = simplexml_load_file($filePath);
            if ($xml === false) {
                return $routes;
            }
            
            $moduleName = $this->extractModuleName($filePath);
            
            foreach ($xml->route as $route) {
                $method = (string)$route['method'];
                $url = (string)$route['url'];
                $serviceClass = (string)$route->service['class'];
                $serviceMethod = (string)$route->service['method'];
                
                // Check for cacheable attribute
                $cacheable = isset($route['cacheable']) ? (string)$route['cacheable'] : null;
                
                // Get resources
                $resources = [];
                foreach ($route->resources->resource as $resource) {
                    $resources[] = (string)$resource['ref'];
                }
                
                // Check if caching is implemented
                $hasCaching = $this->checkRestApiCaching($serviceClass, $serviceMethod, $filePath);
                $moduleType = $this->getModuleType($moduleName, $filePath);
                $cachingStatus = $hasCaching['has_caching'] ? 'cached' : 'not_cached';
                
                $routes[] = [
                    'method' => $method,
                    'url' => $url,
                    'service_class' => $serviceClass,
                    'service_method' => $serviceMethod,
                    'resources' => $resources,
                    'cacheable' => $cacheable,
                    'has_caching' => $hasCaching,
                    'caching_status' => $cachingStatus,
                    'module' => $moduleName,
                    'module_type' => $moduleType,
                    'file' => $filePath,
                    'file_relative' => str_replace($this->rootPath . '/', '', $filePath),
                    'type' => 'REST'
                ];
            }
        } catch (\Exception $e) {
            // Log error but continue
        }
        
        return $routes;
    }

    /**
     * Parse schema.graphqls file
     *
     * @param string $filePath
     * @return array
     */
    protected function parseSchemaFile($filePath)
    {
        $queries = [];
        
        if (!$this->fileDriver->isExists($filePath)) {
            return $queries;
        }
        
        try {
            $content = $this->fileDriver->fileGetContents($filePath);
            $moduleName = $this->extractModuleName($filePath);
            
            // Parse GraphQL schema to find queries
            // Look for type Query { ... }
            if (preg_match('/type\s+Query\s*\{([^}]+)\}/s', $content, $matches)) {
                $queryContent = $matches[1];
                
                // Extract individual queries
                // Pattern: queryName(...): ReturnType @resolver(...) @doc(...)
                preg_match_all('/(\w+)\s*\([^)]*\)\s*:\s*([!\w\[\]]+)\s*(?:@resolver\([^)]*\))?\s*(?:@doc\([^)]*\))?/s', $queryContent, $queryMatches, PREG_SET_ORDER);
                
                foreach ($queryMatches as $match) {
                    $queryName = trim($match[1]);
                    $returnType = trim($match[2]);
                    
                    // Extract resolver class if present
                    $resolverClass = null;
                    if (preg_match('/@resolver\([^)]*class:\s*["\']([^"\']+)["\'][^)]*\)/s', $match[0], $resolverMatch)) {
                        $resolverClass = $resolverMatch[1];
                    }
                    
                    // Check if caching is implemented
                    $hasCaching = $this->checkGraphQlCaching($resolverClass, $filePath);
                    $moduleType = $this->getModuleType($moduleName, $filePath);
                    $cachingStatus = $hasCaching['has_caching'] ? 'cached' : 'not_cached';
                    
                    $queries[] = [
                        'name' => $queryName,
                        'return_type' => $returnType,
                        'resolver_class' => $resolverClass,
                        'has_caching' => $hasCaching,
                        'caching_status' => $cachingStatus,
                        'module' => $moduleName,
                        'module_type' => $moduleType,
                        'file' => $filePath,
                        'file_relative' => str_replace($this->rootPath . '/', '', $filePath),
                        'type' => 'GraphQL'
                    ];
                }
            }
        } catch (\Exception $e) {
            // Log error but continue
        }
        
        return $queries;
    }

    /**
     * Check if REST API has caching implemented
     *
     * @param string $serviceClass
     * @param string $serviceMethod
     * @param string $filePath
     * @return array
     */
    protected function checkRestApiCaching($serviceClass, $serviceMethod, $filePath)
    {
        $result = [
            'has_caching' => false,
            'cache_type' => null,
            'cache_tags' => false,
            'implementation_file' => null,
            'details' => []
        ];
        
        // Find implementation file
        $implFile = $this->findImplementationFile($serviceClass);
        if (!$implFile) {
            return $result;
        }
        
        $result['implementation_file'] = str_replace($this->rootPath . '/', '', $implFile);
        
        try {
            if ($this->fileDriver->isExists($implFile)) {
                $content = $this->fileDriver->fileGetContents($implFile);
                
                // Check for cache usage patterns
                $cachePatterns = [
                    'cache' => '/->(save|load|remove|clean)\(/i',
                    'cache_tag' => '/cache.*tag|CacheTag|CACHE_TAG/i',
                    'cache_type' => '/Cache\s+Type|CacheType|TYPE_IDENTIFIER/i',
                    'cache_identifier' => '/CacheIdentifier|CACHE_IDENTIFIER/i',
                    'api_cache' => '/ApiCache|apiCache|api_cache/i',
                    'store_cache' => '/storeCache|store_cache/i'
                ];
                
                foreach ($cachePatterns as $type => $pattern) {
                    if (preg_match($pattern, $content)) {
                        $result['has_caching'] = true;
                        $result['cache_type'] = $type;
                        $result['details'][] = "Found cache usage pattern: {$type}";
                    }
                }
                
                // Check for cache tags specifically
                if (preg_match('/cache.*tag|CacheTag|CACHE_TAG/i', $content)) {
                    $result['cache_tags'] = true;
                }
            }
        } catch (\Exception $e) {
            // Continue
        }
        
        return $result;
    }

    /**
     * Check if GraphQL API has caching implemented
     *
     * @param string $resolverClass
     * @param string $filePath
     * @return array
     */
    protected function checkGraphQlCaching($resolverClass, $filePath)
    {
        $result = [
            'has_caching' => false,
            'cache_tags' => false,
            'cache_identity' => false,
            'implementation_file' => null,
            'details' => []
        ];
        
        if (!$resolverClass) {
            return $result;
        }
        
        // Find resolver implementation file
        $implFile = $this->findImplementationFile($resolverClass);
        if (!$implFile) {
            return $result;
        }
        
        $result['implementation_file'] = str_replace($this->rootPath . '/', '', $implFile);
        
        try {
            if ($this->fileDriver->isExists($implFile)) {
                $content = $this->fileDriver->fileGetContents($implFile);
                
                // Check for GraphQL cache patterns
                $cachePatterns = [
                    'cache_tag' => '/cache.*tag|CacheTag|CACHE_TAG|X-Magento-Tags/i',
                    'cache_identity' => '/getCacheIdentity|getIdentities|CacheIdentity/i',
                    'cache_result' => '/cacheResult|CacheResult/i',
                    'cacheable_query' => '/cacheableQuery|CacheableQuery/i'
                ];
                
                foreach ($cachePatterns as $type => $pattern) {
                    if (preg_match($pattern, $content)) {
                        $result['has_caching'] = true;
                        $result['details'][] = "Found cache pattern: {$type}";
                        
                        if ($type === 'cache_tag') {
                            $result['cache_tags'] = true;
                        }
                        if ($type === 'cache_identity') {
                            $result['cache_identity'] = true;
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            // Continue
        }
        
        return $result;
    }

    /**
     * Find implementation file from class name
     *
     * @param string $className
     * @return string|null
     */
    protected function findImplementationFile($className)
    {
        if (empty($className)) {
            return null;
        }
        
        // Convert class name to file path
        $className = str_replace('\\', '/', $className);
        $paths = [
            $this->rootPath . '/app/code/' . $className . '.php',
            $this->rootPath . '/vendor/' . $className . '.php',
            $this->rootPath . '/generated/code/' . $className . '.php'
        ];
        
        foreach ($paths as $path) {
            if ($this->fileDriver->isExists($path)) {
                return $path;
            }
        }
        
        // Try to find in subdirectories
        $classParts = explode('/', $className);
        $classNameOnly = array_pop($classParts);
        $namespacePath = implode('/', $classParts);
        
        $searchPaths = [
            $this->rootPath . '/app/code/' . $namespacePath,
            $this->rootPath . '/vendor/' . $namespacePath
        ];
        
        foreach ($searchPaths as $basePath) {
            if ($this->fileDriver->isExists($basePath)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($basePath, \RecursiveDirectoryIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::SELF_FIRST
                );
                
                foreach ($iterator as $file) {
                    if ($file->isFile() && $file->getFilename() === $classNameOnly . '.php') {
                        return $file->getPathname();
                    }
                }
            }
        }
        
        return null;
    }

    /**
     * Extract module name from file path
     *
     * @param string $filePath
     * @return string
     */
    protected function extractModuleName($filePath)
    {
        // Extract module name from path like: app/code/Vendor/Module/etc/webapi.xml
        if (preg_match('#/([^/]+/[^/]+)/etc/(webapi|schema)\.(xml|graphqls)$#', $filePath, $matches)) {
            return str_replace('/', '_', $matches[1]);
        }
        return 'Unknown';
    }

    /**
     * Get module type (core, vendor, custom)
     *
     * @param string $moduleName
     * @param string $filePath
     * @return string
     */
    protected function getModuleType($moduleName, $filePath)
    {
        if (strpos($moduleName, 'Magento_') === 0) {
            return 'core';
        } elseif (strpos($filePath, '/vendor/') !== false) {
            return 'vendor';
        } else {
            return 'custom';
        }
    }

    /**
     * Get caching implementation guide
     *
     * @return array
     */
    public function getCachingGuide()
    {
        return [
            'rest' => [
                'title' => 'REST API Caching Implementation',
                'methods' => [
                    [
                        'title' => 'Method 1: Custom Cache Type',
                        'description' => 'Create a custom cache type for your API responses',
                        'steps' => [
                            '1. Create a cache type class extending TagScope',
                            '2. Define TYPE_IDENTIFIER and CACHE_TAG constants',
                            '3. Register in di.xml',
                            '4. Use in your API implementation to save/load cache'
                        ],
                        'example' => 'See: app/code/Magneto/ApiCache/Model/Cache/HomePageApi.php'
                    ],
                    [
                        'title' => 'Method 2: Cache Tags in Service',
                        'description' => 'Use cache tags for proper cache invalidation',
                        'steps' => [
                            '1. Inject cache interface in your service',
                            '2. Save data with cache tags: $cache->save($data, $key, $tags)',
                            '3. Load data: $cache->load($key)',
                            '4. Invalidate on data changes using cache tags'
                        ]
                    ],
                    [
                        'title' => 'Method 3: Full Page Cache Integration',
                        'description' => 'For GET endpoints, use FPC cacheable attribute',
                        'steps' => [
                            '1. Add cacheable="true" to route in webapi.xml',
                            '2. Implement cache identity in service',
                            '3. Return proper cache tags in response headers'
                        ]
                    ]
                ]
            ],
            'graphql' => [
                'title' => 'GraphQL API Caching Implementation',
                'methods' => [
                    [
                        'title' => 'Method 1: Cache Identity in Resolver',
                        'description' => 'Implement getCacheIdentity() method in resolver',
                        'steps' => [
                            '1. Implement CacheableQueryInterface in resolver',
                            '2. Add getCacheIdentity() method returning cache tags',
                            '3. Magento will automatically cache the query result',
                            '4. Cache will be invalidated when related entities change'
                        ]
                    ],
                    [
                        'title' => 'Method 2: Custom Cache in Data Provider',
                        'description' => 'Add caching in your data provider class',
                        'steps' => [
                            '1. Inject cache interface in data provider',
                            '2. Check cache before fetching data',
                            '3. Save result to cache with appropriate tags',
                            '4. Use cache tags for invalidation'
                        ]
                    ],
                    [
                        'title' => 'Method 3: Response Headers',
                        'description' => 'Set X-Magento-Tags header for FPC',
                        'steps' => [
                            '1. Add cache tags to response headers',
                            '2. Use X-Magento-Cache-Debug header for debugging',
                            '3. Ensure proper cache tags for entity invalidation'
                        ]
                    ]
                ]
            ]
        ];
    }
}

