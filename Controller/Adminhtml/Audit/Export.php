<?php
namespace Anvayapravaha\CodeAudit\Controller\Adminhtml\Audit;

use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Controller\ResultFactory;

class Export extends \Magento\Backend\App\Action
{
    protected $fileFactory;
    protected $csvProcessor;
    protected $directoryList;
    protected $session;

    public function __construct(
        \Magento\Backend\App\Action\Context $context,
        \Magento\Framework\App\Response\Http\FileFactory $fileFactory,
        \Magento\Framework\File\Csv $csvProcessor,
        DirectoryList $directoryList,
        \Magento\Backend\Model\Session $session
    ) {
        parent::__construct($context);
        $this->fileFactory = $fileFactory;
        $this->csvProcessor = $csvProcessor;
        $this->directoryList = $directoryList;
        $this->session = $session;
    }

    public function execute()
    {
        $results = $this->session->getAuditResults();
        
        if (empty($results)) {
            $this->messageManager->addErrorMessage(__('No scan results found. Run a scan first.'));
            return $this->_redirect('*/*/index');
        }

        $fileName = 'code_audit_report_' . date('Ymd_His') . '.csv';

        $data = [];
        $data[] = ['Module', 'File', 'Line', 'Category', 'Issue', 'Severity', 'Message', 'Code Snippet'];

        foreach ($results as $row) {
            $data[] = [
                $row['module'],
                $row['file'],
                $row['line'],
                $row['category'],
                $row['issue'],
                $row['severity'],
                $row['message'],
                $row['content']
            ];
        }

        $content = $this->arrayToCsv($data);

        return $this->fileFactory->create(
            $fileName,
            [
                'type'  => 'string',
                'value' => $content,
                'rm'    => false
            ],
            DirectoryList::VAR_DIR,
            'text/csv'
        );
    }

    private function arrayToCsv($data)
    {
        $f = fopen('php://memory', 'r+');
        foreach ($data as $item) {
            fputcsv($f, $item);
        }
        rewind($f);
        return stream_get_contents($f);
    }

    protected function _isAllowed()
    {
        return $this->_authorization->isAllowed('Anvayapravaha_CodeAudit::audit');
    }
}

