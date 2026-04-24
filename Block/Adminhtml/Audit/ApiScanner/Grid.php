<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner;

use Magento\Backend\Block\Widget\Grid\Extended;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Helper\Data;
use Anvayapravaha\CodeAudit\Model\ApiScanner as ApiScannerModel;
use Magento\Framework\Data\Collection\EntityFactoryInterface;

class Grid extends Extended
{
    protected $apiScanner;
    protected $apiType;
    protected $entityFactory;

    public function __construct(
        Context $context,
        Data $backendHelper,
        ApiScannerModel $apiScanner,
        EntityFactoryInterface $entityFactory,
        array $data = []
    ) {
        $this->apiScanner = $apiScanner;
        $this->entityFactory = $entityFactory;
        parent::__construct($context, $backendHelper, $data);
        $this->apiType = isset($data['api_type']) ? $data['api_type'] : 'rest';
    }

    protected function _construct()
    {
        parent::_construct();
        $gridId = $this->apiType === 'rest' ? 'restApiGrid' : 'graphQlApiGrid';
        $this->setId($gridId);
        $defaultSort = $this->apiType === 'rest' ? 'url' : 'name';
        $this->setDefaultSort($defaultSort);
        $this->setDefaultDir('ASC');
        $this->setSaveParametersInSession(true);
        $this->setUseAjax(false);
        $this->setFilterVisibility(true);
        $this->setPagerVisibility(true);
        $this->setVarNamePage($gridId . '_page');
        $this->setVarNameLimit($gridId . '_limit');
        $this->setVarNameSort($gridId . '_sort');
        $this->setVarNameDir($gridId . '_dir');
        $this->setVarNameFilter($gridId . '_filter');
    }

    protected function _prepareCollection()
    {
        if ($this->apiType === 'rest') {
            $apis = $this->apiScanner->getAllRestApis();
        } else {
            $apis = $this->apiScanner->getAllGraphQlApis();
        }
        
        // Convert array to collection-like object with pagination support
        $collection = new class($this->entityFactory) extends \Magento\Framework\Data\Collection {
            protected function _renderFilters()
            {
                return $this;
            }
            
            protected function _renderOrders()
            {
                return $this;
            }
            
            protected function _renderLimit()
            {
                return $this;
            }
            
            public function getSize()
            {
                $this->load();
                // Return total count of all items, not just paginated ones
                if ($this->_totalRecords === null) {
                    $this->_totalRecords = count($this->_items);
                }
                return (int)$this->_totalRecords;
            }
            
            /**
             * Get all items without pagination (for filtering)
             */
            public function getAllItems()
            {
                $this->load();
                return $this->_items;
            }
            
            public function getItems()
            {
                $this->load();
                $items = $this->_items;
                
                // Apply pagination
                if ($this->_pageSize && $this->_pageSize > 0) {
                    $offset = ($this->_curPage - 1) * $this->_pageSize;
                    $items = array_slice($items, $offset, $this->_pageSize, true);
                }
                
                return $items;
            }
            
            public function getIterator(): \Traversable
            {
                $this->load();
                $items = $this->_items;
                
                // Apply pagination
                if ($this->_pageSize && $this->_pageSize > 0) {
                    $offset = ($this->_curPage - 1) * $this->_pageSize;
                    $items = array_slice($items, $offset, $this->_pageSize, true);
                }
                
                return new \ArrayIterator($items);
            }
        };
        
        foreach ($apis as $api) {
            $item = new \Magento\Framework\DataObject($api);
            $collection->addItem($item);
        }
        
        $this->setCollection($collection);
        return parent::_prepareCollection();
    }

    /**
     * Prepare page for grid
     *
     * @return $this
     */
    protected function _preparePage()
    {
        $limit = (int) $this->getParam($this->getVarNameLimit());
        $page = (int) $this->getParam($this->getVarNamePage());
        
        // Get default limit from grid configuration or use 20
        $defaultLimit = $this->getDefaultLimit() ?: 20;
        
        if ($limit > 0) {
            $this->getCollection()->setPageSize($limit);
        } else {
            $this->getCollection()->setPageSize($defaultLimit);
        }
        
        if ($page > 0) {
            $this->getCollection()->setCurPage($page);
        } else {
            $this->getCollection()->setCurPage(1);
        }
        
        return $this;
    }

    protected function _prepareColumns()
    {
        if ($this->apiType === 'rest') {
            $this->_prepareRestColumns();
        } else {
            $this->_prepareGraphQlColumns();
        }
        
        return parent::_prepareColumns();
    }

    protected function _prepareRestColumns()
    {
        $this->addColumn(
            'method',
            [
                'header' => __('Method'),
                'index' => 'method',
                'type' => 'text',
                'width' => '80px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\Method'
            ]
        );

        $this->addColumn(
            'url',
            [
                'header' => __('URL'),
                'index' => 'url',
                'type' => 'text',
                'width' => '250px'
            ]
        );

        $this->addColumn(
            'service_class',
            [
                'header' => __('Service Class'),
                'index' => 'service_class',
                'type' => 'text',
                'width' => '200px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\ServiceClass'
            ]
        );

        $this->addColumn(
            'module_type',
            [
                'header' => __('Type'),
                'index' => 'module_type',
                'type' => 'options',
                'options' => [
                    'core' => __('Core Magento'),
                    'vendor' => __('Third-Party/Vendor'),
                    'custom' => __('Custom Module')
                ],
                'width' => '120px',
                'filter_condition_callback' => [$this, '_filterModuleType'],
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\ModuleType'
            ]
        );

        $this->addColumn(
            'module',
            [
                'header' => __('Module'),
                'index' => 'module',
                'type' => 'text',
                'width' => '150px'
            ]
        );

        $this->addColumn(
            'caching_status',
            [
                'header' => __('Caching Status'),
                'index' => 'caching_status',
                'type' => 'options',
                'options' => [
                    'cached' => __('Cached'),
                    'not_cached' => __('Not Cached')
                ],
                'width' => '120px',
                'filter_condition_callback' => [$this, '_filterCachingStatus'],
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\CachingStatus'
            ]
        );

        $this->addColumn(
            'file_relative',
            [
                'header' => __('File'),
                'index' => 'file_relative',
                'type' => 'text',
                'width' => '200px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\File'
            ]
        );
    }

    protected function _prepareGraphQlColumns()
    {
        $this->addColumn(
            'name',
            [
                'header' => __('Query Name'),
                'index' => 'name',
                'type' => 'text',
                'width' => '150px'
            ]
        );

        $this->addColumn(
            'return_type',
            [
                'header' => __('Return Type'),
                'index' => 'return_type',
                'type' => 'text',
                'width' => '120px'
            ]
        );

        $this->addColumn(
            'resolver_class',
            [
                'header' => __('Resolver Class'),
                'index' => 'resolver_class',
                'type' => 'text',
                'width' => '200px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\ResolverClass'
            ]
        );

        $this->addColumn(
            'module_type',
            [
                'header' => __('Type'),
                'index' => 'module_type',
                'type' => 'options',
                'options' => [
                    'core' => __('Core Magento'),
                    'vendor' => __('Third-Party/Vendor'),
                    'custom' => __('Custom Module')
                ],
                'width' => '120px',
                'filter_condition_callback' => [$this, '_filterModuleType'],
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\ModuleType'
            ]
        );

        $this->addColumn(
            'module',
            [
                'header' => __('Module'),
                'index' => 'module',
                'type' => 'text',
                'width' => '150px'
            ]
        );

        $this->addColumn(
            'caching_status',
            [
                'header' => __('Caching Status'),
                'index' => 'caching_status',
                'type' => 'options',
                'options' => [
                    'cached' => __('Cached'),
                    'not_cached' => __('Not Cached')
                ],
                'width' => '120px',
                'filter_condition_callback' => [$this, '_filterCachingStatus'],
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\CachingStatus'
            ]
        );

        $this->addColumn(
            'file_relative',
            [
                'header' => __('File'),
                'index' => 'file_relative',
                'type' => 'text',
                'width' => '200px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\ApiScanner\Grid\Renderer\File'
            ]
        );
    }

    /**
     * Filter callback for module_type
     *
     * @param \Magento\Framework\Data\Collection $collection
     * @param \Magento\Backend\Block\Widget\Grid\Column $column
     * @return void
     */
    public function _filterModuleType($collection, $column)
    {
        $value = $column->getFilter()->getValue();
        if ($value === null || $value === '') {
            return;
        }
        
        $filteredItems = [];
        // Get all items before pagination is applied
        if (method_exists($collection, 'getAllItems')) {
            $allItems = $collection->getAllItems();
        } else {
            // Fallback: temporarily disable pagination to get all items
            $originalPageSize = $collection->getPageSize();
            $originalCurPage = $collection->getCurPage();
            $collection->setPageSize(0);
            $allItems = $collection->getItems();
            $collection->setPageSize($originalPageSize);
            $collection->setCurPage($originalCurPage);
        }
        
        foreach ($allItems as $item) {
            if ($item->getData('module_type') == $value) {
                $filteredItems[] = $item;
            }
        }
        $collection->clear();
        foreach ($filteredItems as $item) {
            $collection->addItem($item);
        }
    }

    /**
     * Filter callback for caching_status
     *
     * @param \Magento\Framework\Data\Collection $collection
     * @param \Magento\Backend\Block\Widget\Grid\Column $column
     * @return void
     */
    public function _filterCachingStatus($collection, $column)
    {
        $value = $column->getFilter()->getValue();
        if ($value === null || $value === '') {
            return;
        }
        
        $filteredItems = [];
        // Get all items before pagination is applied
        if (method_exists($collection, 'getAllItems')) {
            $allItems = $collection->getAllItems();
        } else {
            // Fallback: temporarily disable pagination to get all items
            $originalPageSize = $collection->getPageSize();
            $originalCurPage = $collection->getCurPage();
            $collection->setPageSize(0);
            $allItems = $collection->getItems();
            $collection->setPageSize($originalPageSize);
            $collection->setCurPage($originalCurPage);
        }
        
        foreach ($allItems as $item) {
            if ($item->getData('caching_status') == $value) {
                $filteredItems[] = $item;
            }
        }
        $collection->clear();
        foreach ($filteredItems as $item) {
            $collection->addItem($item);
        }
    }
}

