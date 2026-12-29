<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Block\Adminhtml;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\CronQueueManager\Controller\Adminhtml\Schedule\Pause;
use KramKit\CronQueueManager\Controller\Adminhtml\Schedule\Restore;
use KramKit\CronQueueManager\Controller\Adminhtml\Schedule\Resume;
use KramKit\CronQueueManager\Controller\Adminhtml\Schedule\Save;
use KramKit\CronQueueManager\Model\Schedule\Review;
use KramKit\CronQueueManager\Model\Schedule\ScheduleManager;
use Magento\Backend\Block\Template;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Throwable;

class Schedule extends Template
{
    private const RESOURCES = [
        'schedule' => Save::ADMIN_RESOURCE,
        'pause' => Pause::ADMIN_RESOURCE,
        'resume' => Resume::ADMIN_RESOURCE,
        'restore' => Restore::ADMIN_RESOURCE,
    ];

    /**
     * @param Template\Context $context
     * @param ScheduleManager $schedule
     * @param Review $review
     * @param array $data
     */
    public function __construct(
        Template\Context $context,
        private readonly ScheduleManager $schedule,
        private readonly Review $review,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Build the job and its optional review in the same request.
     *
     * @return array
     */
    public function screen(): array
    {
        $code = $this->param('job', 255);
        $operator = $this->param('timezone', 64, 'UTC');
        $input = $this->param('expression', 255);
        $action = $this->param('operation', 16);
        $screen = ['code' => $code, 'operator' => $operator, 'input' => $input, 'action' => $action];
        $now = time();
        try {
            $screen += $this->schedule->inspect($code, $now);
            $screen['actions'] = array_filter($screen['actions'], fn (string $option): bool =>
                $this->_authorization->isAllowed(self::RESOURCES[$option]));
            if (!in_array($operator, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
                $screen['operator'] = 'UTC';
                throw new LocalizedException(__('Choose an IANA timezone such as Europe/Amsterdam or UTC.'));
            }
            if ($action !== '') {
                if (!in_array($action, $screen['actions'], true)) {
                    throw new LocalizedException(__('This scheduling action is unavailable.'));
                }
                $preview = $this->schedule->preview($code, $action, $input, $now);
                $screen['preview'] = $preview;
                if ($preview['blocker'] === null) {
                    $screen['token'] = $this->review->remember($preview);
                }
            }
        } catch (LocalizedException $exception) {
            $screen['error'] = $exception->getMessage();
        } catch (Throwable) {
            $screen['error'] = __('Schedule data is unavailable. Refresh this page to try again.');
        }

        return $screen;
    }

    /**
     * Label a scheduling operation consistently in forms and history.
     *
     * @param string $action
     * @return Phrase
     */
    public function actionLabel(string $action): Phrase
    {
        return match ($action) {
            'schedule' => __('Override schedule'),
            'pause' => __('Pause job'),
            'resume' => __('Resume job'),
            'restore' => __('Restore source schedule'),
            default => __('Unknown action'),
        };
    }

    /**
     * Resolve the separately authorized endpoint for a reviewed action.
     *
     * @param string $action
     * @return string
     */
    public function actionUrl(string $action): string
    {
        return $this->getUrl('kkcronqueue/schedule/' . ($action === 'schedule' ? 'save' : $action));
    }

    /**
     * Display both local time and UTC offset so repeated DST minutes are distinguishable.
     *
     * @param int $time
     * @param string $timezone
     * @return string
     */
    public function formattedTime(int $time, string $timezone): string
    {
        return (new DateTimeImmutable('@' . $time))->setTimezone(new DateTimeZone($timezone))->format('Y-m-d H:i P');
    }

    /**
     * Read bounded scalar parameters.
     *
     * @param string $name
     * @param int $max
     * @param string $default
     * @return string
     */
    private function param(string $name, int $max, string $default = ''): string
    {
        $value = $this->getRequest()->getParam($name);
        return is_string($value) && strlen($value) <= $max ? trim($value) : $default;
    }
}
