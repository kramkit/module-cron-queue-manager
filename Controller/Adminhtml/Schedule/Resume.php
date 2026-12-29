<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Schedule;

class Resume extends Change
{
    public const ADMIN_RESOURCE = 'KramKit_CronQueueManager::resume';

    protected const OPERATION = 'resume';
}
