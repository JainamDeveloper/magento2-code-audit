<?php
namespace Anvayapravaha\CodeAudit\Plugin\Controller;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Anvayapravaha\CodeAudit\Model\UrlAccessMonitor;

class UrlAccessTracking
{
    protected $urlAccessMonitor;

    public function __construct(
        UrlAccessMonitor $urlAccessMonitor
    ) {
        $this->urlAccessMonitor = $urlAccessMonitor;
    }

    /**
     * Track URL access after dispatch
     */
    public function afterDispatch(
        \Magento\Framework\App\FrontControllerInterface $subject,
        $result,
        RequestInterface $request
    ) {
        // Only track frontend requests (not admin, API, or AJAX)
        $path = $request->getPathInfo();
        
        // Skip admin, API, and AJAX requests
        if (strpos($path, '/admin/') === 0 || 
            strpos($path, '/rest/') === 0 || 
            strpos($path, '/soap/') === 0 ||
            strpos($path, '/graphql') === 0 ||
            $request->isAjax()) {
            return $result;
        }

        // Track in background to avoid blocking response
        register_shutdown_function(function() use ($request, $result) {
            try {
                $url = $request->getRequestUri();
                $method = $request->getMethod();
                
                // Safely get status code - result can be different types
                $statusCode = 200;
                if ($result instanceof ResponseInterface) {
                    $statusCode = $result->getHttpResponseCode() ?: 200;
                } elseif (method_exists($result, 'getHttpResponseCode')) {
                    $statusCode = $result->getHttpResponseCode() ?: 200;
                }
                
                // Get server variables directly
                $userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : null;
                $referer = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : null;
                
                $this->urlAccessMonitor->trackUrlAccess(
                    $url,
                    $method,
                    $statusCode,
                    null, // response time would need to be calculated separately
                    $userAgent,
                    $referer
                );
            } catch (\Exception $e) {
                // Silently fail to avoid breaking the application
            }
        });

        return $result;
    }
}

