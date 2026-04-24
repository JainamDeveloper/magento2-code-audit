<?php
namespace Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs;

use Magento\Backend\Block\Widget\Grid\Extended;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Helper\Data;
use Anvayapravaha\CodeAudit\Model\CronJobsScanner;
use Magento\Framework\Data\Collection\EntityFactoryInterface;

class Grid extends Extended
{
    protected $cronJobsScanner;
    protected $entityFactory;

    public function __construct(
        Context $context,
        Data $backendHelper,
        CronJobsScanner $cronJobsScanner,
        EntityFactoryInterface $entityFactory,
        array $data = []
    ) {
        $this->cronJobsScanner = $cronJobsScanner;
        $this->entityFactory = $entityFactory;
        parent::__construct($context, $backendHelper, $data);
    }

    protected function _construct()
    {
        parent::_construct();
        $this->setId('cronJobsGrid');
        $this->setDefaultSort('schedule');
        $this->setDefaultDir('ASC');
        $this->setSaveParametersInSession(true);
        $this->setUseAjax(false);
        $this->setFilterVisibility(true);
        $this->setPagerVisibility(true);
        $this->setVarNamePage('cronJobsGrid_page');
        $this->setVarNameLimit('cronJobsGrid_limit');
        $this->setVarNameSort('cronJobsGrid_sort');
        $this->setVarNameDir('cronJobsGrid_dir');
        $this->setVarNameFilter('cronJobsGrid_filter');
    }

    protected function _prepareCollection()
    {
        $cronJobs = $this->cronJobsScanner->getAllCronJobs();
        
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
        
        foreach ($cronJobs as $job) {
            $item = new \Magento\Framework\DataObject($job);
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
        $this->addColumn(
            'name',
            [
                'header' => __('Job Name'),
                'index' => 'name',
                'type' => 'text',
                'width' => '200px'
            ]
        );

        $this->addColumn(
            'schedule',
            [
                'header' => __('Schedule'),
                'index' => 'schedule',
                'type' => 'text',
                'width' => '120px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer\Schedule'
            ]
        );

        $this->addColumn(
            'schedule_human',
            [
                'header' => __('Frequency'),
                'index' => 'schedule_human',
                'type' => 'text',
                'width' => '150px'
            ]
        );

        $this->addColumn(
            'cron_type',
            [
                'header' => __('Type'),
                'index' => 'cron_type',
                'type' => 'options',
                'options' => [
                    'core' => __('Core Magento'),
                    'vendor' => __('Third-Party/Vendor'),
                    'custom' => __('Custom Module')
                ],
                'width' => '120px',
                'filter_condition_callback' => [$this, '_filterCronType'],
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer\CronType'
            ]
        );

        $this->addColumn(
            'group',
            [
                'header' => __('Group'),
                'index' => 'group',
                'type' => 'text',
                'width' => '100px'
            ]
        );

        $this->addColumn(
            'usage_description',
            [
                'header' => __('Usage/Purpose'),
                'index' => 'usage_description',
                'type' => 'text',
                'width' => '200px'
            ]
        );

        $this->addColumn(
            'module',
            [
                'header' => __('Module'),
                'index' => 'module',
                'type' => 'text',
                'width' => '150px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer\Module'
            ]
        );

        $this->addColumn(
            'file_relative',
            [
                'header' => __('File'),
                'index' => 'file_relative',
                'type' => 'text',
                'width' => '200px',
                'renderer' => 'Anvayapravaha\CodeAudit\Block\Adminhtml\Audit\CronJobs\Grid\Renderer\File'
            ]
        );

        return parent::_prepareColumns();
    }

    /**
     * Filter callback for cron_type
     *
     * @param \Magento\Framework\Data\Collection $collection
     * @param \Magento\Backend\Block\Widget\Grid\Column $column
     * @return void
     */
    public function _filterCronType($collection, $column)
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
            if ($item->getData('cron_type') == $value) {
                $filteredItems[] = $item;
            }
        }
        $collection->clear();
        foreach ($filteredItems as $item) {
            $collection->addItem($item);
        }
    }

}

