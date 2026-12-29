<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Schedule;

class Pause extends Change
{
    public const ADMIN_RESOURCE = 'KramKit_CronQueueManager::pause';

    protected const OPERATION = 'pause';
}
