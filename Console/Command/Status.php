<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Console\Command;

use KramKit\CronQueueManager\Model\Focus;
use KramKit\CronQueueManager\Model\IncidentBundle;
use KramKit\CronQueueManager\Model\Measurements;
use KramKit\CronQueueManager\Model\Report;
use KramKit\CronQueueManager\Model\Trends;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

class Status extends Command
{
    /**
     * @param Report $report
     * @param Trends $trends
     * @param IncidentBundle $bundle
     * @param Measurements $measurements
     * @param Focus $focus
     */
    public function __construct(
        private readonly Report $report,
        private readonly Trends $trends,
        private readonly IncidentBundle $bundle,
        private readonly Measurements $measurements,
        private readonly Focus $focus
    ) {
        parent::__construct('kramkit:cron-queue:status');
    }

    /**
     * @inheritdoc
     */
    protected function configure(): void
    {
        $this->setDescription('Check cron and queue activity across all stores.')
            ->addOption('focus', null, InputOption::VALUE_REQUIRED, 'Show JSON for scheduler, cron:CODE or queue:ID.')
            ->addOption('prometheus', null, InputOption::VALUE_NONE, 'Emit installation-wide gauges.')
            ->addOption('export-hours', null, InputOption::VALUE_REQUIRED, 'Export scrubbed evidence for 1–24 hours.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Include job, schedule and queue details as JSON.');
    }

    /**
     * @inheritdoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $hours = $input->getOption('export-hours');
        $focus = $input->getOption('focus');
        $formats = (int)$input->getOption('prometheus') + (int)$input->getOption('json');
        if ($formats + (int)($hours !== null) + (int)($focus !== null) > 1
            || ($hours !== null && !preg_match('/^(?:[1-9]|1[0-9]|2[0-4])$/D', $hours))
        ) {
            $output->writeln('Choose one format. The export window must be 1 to 24 hours.');
            return 2;
        }
        $code = is_string($focus) && str_starts_with($focus, 'cron:') ? substr($focus, 5) : null;
        $snapshot = $this->report->snapshot($code);
        if ($focus !== null) {
            $selected = $this->focus->select($snapshot, (string)$focus);
            if ($selected === null) {
                $output->writeln('Choose scheduler, cron:CODE or queue:ID with one exact match.');
                return 2;
            }
            $json = json_encode($selected, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $output->writeln($json, OutputInterface::OUTPUT_RAW);
            return $this->exitStatus($selected['state']);
        }
        $snapshot['last_collection'] = $this->trends->heartbeat();
        if ($input->getOption('prometheus')) {
            $gauges = $this->measurements->prometheus($snapshot, $snapshot['last_collection']);
            $output->writeln($gauges, OutputInterface::OUTPUT_RAW);
            return 0;
        }
        if ($hours !== null) {
            $bundle = $this->bundle->export($snapshot, (int)$hours);
            $json = json_encode($bundle, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $output->writeln($json, OutputInterface::OUTPUT_RAW);
            return 0;
        }
        if ($input->getOption('json')) {
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
            $output->writeln($json, OutputInterface::OUTPUT_RAW);
        } else {
            $output->writeln(sprintf(
                '%s UTC | %s | %d jobs | %d queues',
                $snapshot['observed_at'],
                $snapshot['state'],
                count($snapshot['cron']['jobs']),
                count($snapshot['queues']['queues'])
            ));
            foreach ($snapshot['coverage'] as $message) {
                $output->writeln($message, OutputInterface::OUTPUT_RAW);
            }
            foreach ($snapshot['findings'] as $finding) {
                $output->writeln(sprintf(
                    '[%s] %s | %s | %s',
                    $finding['type'],
                    $finding['subject'],
                    $finding['evidence'],
                    $finding['check']
                ), OutputInterface::OUTPUT_RAW);
            }
        }
        return $this->exitStatus($snapshot['state']);
    }

    /**
     * Translate the selected evidence scope to a process exit code.
     *
     * @param string $state
     * @return int
     */
    private function exitStatus(string $state): int
    {
        return match ($state) {
            'clear' => 0,
            'attention' => 1,
            default => 2
        };
    }
}
