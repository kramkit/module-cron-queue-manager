<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Controller\Adminhtml\Schedule;

class Restore extends Change
{
    public const ADMIN_RESOURCE = 'KramKit_CronQueueManager::restore';

    protected const OPERATION = 'restore';
}
