<?php
namespace Anvayapravaha\CodeAudit\Plugin\Controller;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\ResponseInterface;
use Magento\Framework\Controller\ResultInterface;
use Psr\Log\LoggerInterface;

class PerformanceTracking
{
    protected $urlTracker;
    protected $logger;
    protected $request;
    protected $response;

    public function __construct(
        \Anvayapravaha\CodeAudit\Model\UrlPerformanceTracker $urlTracker,
        LoggerInterface $logger,
        \Magento\Framework\App\RequestInterface $request,
        \Magento\Framework\App\ResponseInterface $response
    ) {
        $this->urlTracker = $urlTracker;
        $this->logger = $logger;
        $this->request = $request;
        $this->response = $response;
    }

    /**
     * Track performance after controller execution
     *
     * @param \Magento\Framework\App\FrontControllerInterface $subject
     * @param ResultInterface|ResponseInterface $result
     * @param RequestInterface $request
     * @return ResultInterface|ResponseInterface
     */
    public function afterDispatch(
        \Magento\Framework\App\FrontControllerInterface $subject,
        $result,
        RequestInterface $request
    ) {
        try {
            // Only track frontend requests (not admin, API, etc.)
            if ($request->getModuleName() === 'admin' || 
                $request->getModuleName() === 'api' ||
                $request->isAjax() ||
                $request->isXmlHttpRequest()) {
                return $result;
            }

            // Get full URL
            $url = $this->getCurrentUrl($request);
            
            if (empty($url)) {
                return $result;
            }

            // Measure response time
            $startTime = isset($_SERVER['REQUEST_TIME_FLOAT']) ? $_SERVER['REQUEST_TIME_FLOAT'] : microtime(true);
            $endTime = microtime(true);
            $responseTime = round(($endTime - $startTime) * 1000, 2); // Convert to milliseconds

            // Get response code
            $statusCode = 200;
            if ($result instanceof \Magento\Framework\App\Response\Http) {
                $statusCode = $result->getHttpResponseCode() ?: 200;
            }

            // Estimate TTFB (typically 30-40% of total response time)
            $ttfb = round($responseTime * 0.35, 2);

            // Get page size (estimate from response if available)
            $pageSize = 0;
            if ($result instanceof \Magento\Framework\App\Response\Http) {
                $content = $result->getBody();
                if ($content) {
                    $pageSize = strlen($content);
                }
            }

            // Track the URL (using shutdown function to avoid blocking response)
            register_shutdown_function(function() use ($url, $responseTime, $ttfb, $statusCode, $pageSize) {
                try {
                    $this->urlTracker->trackUrl($url, $responseTime, $ttfb, $statusCode, $pageSize);
                } catch (\Exception $e) {
                    // Silently fail - tracking should not break the site
                }
            });

        } catch (\Exception $e) {
            // Silently fail - tracking should not break the site
            $this->logger->error('URL Performance Tracking Error: ' . $e->getMessage());
        }

        return $result;
    }

    /**
     * Get current URL
     *
     * @param RequestInterface $request
     * @return string
     */
    protected function getCurrentUrl($request)
    {
        try {
            $uri = $request->getRequestUri();
            $host = $request->getHttpHost();
            $scheme = $request->isSecure() ? 'https' : 'http';
            
            return $scheme . '://' . $host . $uri;
        } catch (\Exception $e) {
            return '';
        }
    }

}

