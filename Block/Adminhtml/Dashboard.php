<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Block\Adminhtml;

use KramKit\CronQueueManager\Controller\Adminhtml\Dashboard\Recover;
use KramKit\CronQueueManager\Model\Broker\Topology;
use KramKit\CronQueueManager\Model\Incident\Manager;
use KramKit\CronQueueManager\Model\Measurements;
use KramKit\CronQueueManager\Model\Recovery;
use KramKit\CronQueueManager\Model\Trends;
use KramKit\CronQueueManager\Model\Workflows;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use KramKit\CronQueueManager\Model\Report;
use Magento\Backend\Block\Template;

class Dashboard extends Template
{
    /**
     * @param Template\Context $context
     * @param Report $report
     * @param Recovery $recovery
     * @param Topology $topology
     * @param Manager $incidents
     * @param Trends $trends
     * @param Workflows $workflows
     * @param ResourceConnection $resource
     * @param ModuleManager $moduleManager
     * @param Measurements $measurements
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly Report $report,
        private readonly Recovery $recovery,
        private readonly Topology $topology,
        private readonly Manager $incidents,
        private readonly Trends $trends,
        private readonly Workflows $workflows,
        private readonly ResourceConnection $resource,
        private readonly ModuleManager $moduleManager,
        private readonly Measurements $measurements,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Return the ordered navigation labels.
     *
     * @return array
     */
    public function sections(): array
    {
        return [
            'findings' => __('Needs attention'),
            'incidents' => __('Incidents'),
            'workflows' => __('Workflows'),
            'jobs' => __('Cron jobs'),
            'queues' => __('Queues & consumers'),
            'topology' => __('Routing'),
            'trends' => __('Trends'),
            'history' => __('Run history'),
            'requests' => __('Recovery requests'),
        ];
    }

    /**
     * Return the incident status filter labels.
     *
     * @return array
     */
    public function incidentStatuses(): array
    {
        return [
            'all' => __('All statuses'),
            'open' => __('Open'),
            'unacknowledged' => __('Open and unacknowledged'),
            'acknowledged' => __('Open and acknowledged'),
            'recovered' => __('Recovered'),
        ];
    }

    /**
     * Put arbitrary job and queue identifiers in the query string.
     *
     * @param string $section
     * @param array $query
     * @return string
     */
    public function linkTo(string $section, array $query = []): string
    {
        return $this->getUrl('kkcronqueue/dashboard/index', ['section' => $section, '_query' => $query]);
    }

    /**
     * Check display eligibility. The request revalidates the database state under lock.
     *
     * @param array $run
     * @return bool
     */
    public function canRecover(array $run): bool
    {
        return empty($run['requested']) && $run['status'] === 'missed' && !$run['started'] && !$run['finished']
            && $run['scheduled'] >= gmdate('Y-m-d H:i:s', time() - 86400)
            && $this->_authorization->isAllowed(Recover::ADMIN_RESOURCE)
            && $this->recovery->eligibleGroup($run['code']) !== null;
    }

    /**
     * Fingerprint the reviewed definition.
     *
     * @param string $code
     * @return string
     */
    public function fingerprint(string $code): string
    {
        return (string)$this->recovery->fingerprint($code);
    }

    /**
     * Build one paginated section and the shared summary.
     *
     * @return array
     */
    public function screen(): array
    {
        $section = $this->parameter('section');
        if (!isset($this->sections()[$section])) {
            $section = 'findings';
        }
        $job = $section === 'history' ? $this->parameter('job') : '';
        $search = $this->parameter('q');
        $report = $this->report->snapshot($job === '' ? null : $job);
        $period = $this->parameter('period') === '60' ? 60 : 1;
        if ($section === 'topology') {
            $topology = $this->topology->rows();
            if ($topology['unavailable'] || $topology['limited']) {
                $report['coverage']['routing'] = (string)__('Some routing definitions are unavailable or truncated.');
            }
        }
        $requestedPage = (int)$this->parameter('p');
        $incidentStatus = 'all';
        if ($section === 'incidents') {
            $status = $this->parameter('incident_status');
            if (isset($this->incidentStatuses()[$status])) {
                $incidentStatus = $status;
            }
            ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages] =
                $this->incidents->history($incidentStatus, $search, $requestedPage);
        } else {
            $rows = match ($section) {
                'workflows' => $this->workflows->rows($report),
                'topology' => $topology['rows'],
                'trends' => $this->trends->recent($period, $period === 1 ? 120 : 168),
                'jobs' => $report['cron']['jobs'],
                'history' => $report['cron']['history'],
                'queues' => $report['queues']['queues'],
                'requests' => $this->recovery->recent(),
                default => $report['findings']
            };
            if ($search !== '') {
                $rows = $this->filterRows($rows, $search);
            }
            $total = count($rows);
            $pages = max(1, (int)ceil($total / 50));
            $page = min($pages, max(1, $requestedPage));
            $rows = array_slice($rows, ($page - 1) * 50, 50);
        }
        if ($section === 'history') {
            $rows = $this->recovery->withRequestStatus($rows);
            foreach ($rows as $key => $run) {
                $rows[$key]['delay'] = $this->measurements->elapsed($run['scheduled'], $run['started']);
                $rows[$key]['duration'] = $this->measurements->elapsed($run['started'], $run['finished']);
            }
        }
        return [
            'report' => $report,
            'period' => $period,
            'timeline' => $section === 'history' ? $this->measurements->timeline($rows, time()) : [],
            'last_collection' => $this->trends->heartbeat(),
            'health' => $this->storeHealth(),
            'acknowledge' => $this->_authorization->isAllowed('KramKit_CronQueueManager::acknowledge'),
            'replay' => $this->_authorization->isAllowed('KramKit_CronQueueManager::replay'),
            'section' => $section,
            'job' => $job,
            'search' => $search,
            'incident_status' => $incidentStatus,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'rows' => $rows
        ];
    }

    /**
     * Match a search term against the available rows.
     *
     * @param array $rows
     * @param string $search
     * @return array
     */
    private function filterRows(array $rows, string $search): array
    {
        return array_filter($rows, static function (array $row) use ($search): bool {
            foreach ($row as $value) {
                $text = is_array($value)
                    ? (string)json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
                    : (string)$value;
                if (mb_stripos($text, $search) !== false) {
                    return true;
                }
            }
            return false;
        });
    }

    /**
     * Link the latest optional Store Health summary only for an authorized operator.
     *
     * @return array|null
     */
    private function storeHealth(): ?array
    {
        if (!$this->moduleManager->isEnabled('KramKit_StoreHealth')
            || !$this->_authorization->isAllowed('KramKit_StoreHealth::view')
        ) {
            return null;
        }
        try {
            $db = $this->resource->getConnection();
            return $db->fetchRow(
                $db->select()->from($this->resource->getTableName('kramkit_health_scan'), [
                    'created_at', 'critical', 'warning', 'unknown'
                ])->order('scan_id DESC')->limit(1)
            ) ?: [];
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Accept bounded scalar filters only.
     *
     * @param string $key
     * @return string
     */
    private function parameter(string $key): string
    {
        $value = $this->getRequest()->getParam($key);
        return is_string($value) ? mb_substr(trim($value), 0, 255) : '';
    }
}
