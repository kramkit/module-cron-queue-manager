<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Schedule;

class Save extends Change
{
    public const ADMIN_RESOURCE = 'KramKit_CronQueueManager::schedule';

    protected const OPERATION = 'schedule';
}
