<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Incident;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Framework\App\DeploymentConfig;

class Policy
{
    /** @var array|null */
    private ?array $configuration = null;

    /**
     * @param DeploymentConfig $deploymentConfig
     * @param Webhook $webhook
     */
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig,
        private readonly Webhook $webhook
    ) {
    }

    /**
     * Per-workload thresholds shared by the immediate findings and incident evaluation.
     *
     * @param string $kind
     * @param string $subject
     * @param string $field
     * @param int $default
     * @return int
     */
    public function threshold(string $kind, string $subject, string $field, int $default): int
    {
        $thresholds = $this->configuration()['thresholds'][$kind] ?? [];
        $value = $kind === 'scheduler' ? ($thresholds[$field] ?? null) : ($thresholds[$subject][$field] ?? null);
        return is_int($value) && $value >= 1 && $value <= 31536000 ? $value : $default;
    }

    /**
     * Derive the case-sensitive external queue ID used in incident policy.
     *
     * @param array $queue
     * @return string|null
     */
    public function externalSubject(array $queue): ?string
    {
        $transport = $queue['transport'] ?? null;
        if (!in_array($transport, ['amqp', 'stomp'], true)) {
            return null;
        }
        $fields = ['connection', 'namespace', 'destination'];
        if (($queue['routing_type'] ?? '') !== '') {
            $fields[] = 'routing_type';
        }

        $parts = [];
        foreach ($fields as $field) {
            if (!isset($queue[$field]) || !is_string($queue[$field])) {
                return null;
            }
            $parts[] = rawurlencode($queue[$field]);
        }
        if ($parts[0] === '' || $parts[2] === '') {
            return null;
        }

        $subject = $transport . ':' . implode('/', $parts);
        return strlen($subject) <= 255 ? $subject : $transport . ':sha256.' . hash('sha256', $subject);
    }

    /**
     * Read operator-owned internal display label.
     *
     * @param string $kind
     * @param string $subject
     * @return string|null
     */
    public function owner(string $kind, string $subject): ?string
    {
        $value = $this->configuration()['owners'][$kind][$subject] ?? null;
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
            || preg_match('/\p{C}/u', $value) || trim($value) === ''
        ) {
            return null;
        }
        return mb_substr(trim($value), 0, 120, 'UTF-8');
    }

    /**
     * Check maintenance and local business hours against the observation instant.
     *
     * @param string $kind
     * @param string $subject
     * @param int $observed
     * @return bool
     */
    public function eligible(string $kind, string $subject, int $observed): bool
    {
        $configuration = $this->configuration();
        $maintenance = $configuration['maintenance'] ?? [];
        if (!is_array($maintenance) || $this->inMaintenance($maintenance, $kind, $subject, $observed)) {
            return false;
        }

        return !array_key_exists('business_hours', $configuration)
            || $this->inBusinessHours($configuration['business_hours'], $observed);
    }

    /**
     * Read the number of matching consecutive one-minute observations for a transition.
     *
     * @param bool $recovering
     * @return int
     */
    public function samplesRequired(bool $recovering): int
    {
        $field = $recovering ? 'recovery_samples' : 'breach_samples';
        $value = $this->configuration()[$field] ?? null;
        return is_int($value) && $value >= 1 && $value <= 60 ? $value : 3;
    }

    /**
     * Return the retention period for recovered incidents.
     *
     * @return int
     */
    public function retentionDays(): int
    {
        $value = $this->configuration()['retention_days'] ?? null;
        return is_int($value) && $value >= 1 && $value <= 365 ? $value : 30;
    }

    /**
     * Return explicitly enabled destinations and their private binding fingerprints.
     *
     * @return array
     */
    public function channels(): array
    {
        $config = $this->configuration();
        $channels = [];
        $email = $config['email'] ?? [];
        $recipient = $email['recipient'] ?? null;
        $sender = $email['sender'] ?? 'general';
        if (($email['enabled'] ?? false) === true && is_string($recipient) && strlen($recipient) <= 254
            && filter_var($recipient, FILTER_VALIDATE_EMAIL) !== false
            && is_string($sender) && preg_match('/\A[a-z0-9_]{1,32}\z/', $sender)
        ) {
            $channels['email'] = [
                'recipient' => $recipient,
                'sender' => $sender,
                'fingerprint' => hash('sha256', $recipient . "\0" . $sender),
            ];
        }
        $webhook = $config['webhook'] ?? [];
        $url = $webhook['url'] ?? null;
        $secret = $webhook['secret'] ?? null;
        if (($webhook['enabled'] ?? false) === true
            && is_string($url) && $this->webhook->host($url) !== null
            && is_string($secret) && strlen($secret) >= 32 && strlen($secret) <= 1024
        ) {
            $channels['webhook'] = ['url' => $url, 'secret' => $secret, 'fingerprint' => hash('sha256', $url)];
        }

        return $channels;
    }

    /**
     * Resolve incident settings from deployment configuration only.
     *
     * @return array
     */
    private function configuration(): array
    {
        if ($this->configuration === null) {
            $config = $this->deploymentConfig->get('kramkit_cron_queue/incidents', []);
            $this->configuration = is_array($config) ? $config : [];
        }
        return $this->configuration;
    }

    /**
     * Evaluate UTC maintenance with exclusive automatic expiry.
     *
     * @param array $windows
     * @param string $kind
     * @param string $subject
     * @param int $observed
     * @return bool
     */
    private function inMaintenance(array $windows, string $kind, string $subject, int $observed): bool
    {
        foreach ($windows as $window) {
            if (!is_array($window)) {
                continue;
            }
            $global = !array_key_exists('kind', $window) && !array_key_exists('subject', $window);
            if (!$global && (($window['kind'] ?? null) !== $kind || ($window['subject'] ?? null) !== $subject)) {
                continue;
            }
            $from = $this->utc($window['from'] ?? null);
            $until = $this->utc($window['until'] ?? null);
            if ($from !== null && $until !== null && $from <= $observed && $observed < $until) {
                return true;
            }
        }
        return false;
    }

    /**
     * Convert only a canonical ISO 8601 UTC timestamp to Unix seconds.
     *
     * @param mixed $value
     * @return int|null
     */
    private function utc(mixed $value): ?int
    {
        if (!is_string($value) || strlen($value) !== 20 || str_contains($value, "\0")) {
            return null;
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
        return $time !== false && $time->format('Y-m-d\TH:i:s\Z') === $value ? $time->getTimestamp() : null;
    }

    /**
     * Match half-open local intervals, including overnight and repeated DST hours.
     *
     * @param mixed $schedule
     * @param int $observed
     * @return bool
     */
    private function inBusinessHours(mixed $schedule, int $observed): bool
    {
        $zone = $schedule['timezone'] ?? null;
        $periods = $schedule['periods'] ?? null;
        if (!is_string($zone) || !in_array($zone, DateTimeZone::listIdentifiers(), true) || !is_array($periods)) {
            return false;
        }
        $local = (new DateTimeImmutable('@' . $observed))->setTimezone(new DateTimeZone($zone));
        $weekday = (int)$local->format('N');
        $previousDay = $weekday === 1 ? 7 : $weekday - 1;
        $clock = $local->format('H:i');
        foreach ($periods as $period) {
            $start = $period['start'] ?? null;
            $end = $period['end'] ?? null;
            $days = $period['days'] ?? null;
            if (!$this->clockTime($start) || !$this->clockTime($end) || !is_array($days)) {
                continue;
            }
            if ($start < $end && in_array($weekday, $days, true) && $start <= $clock && $clock < $end) {
                return true;
            }
            if ($start > $end && ((in_array($weekday, $days, true) && $start <= $clock)
                || (in_array($previousDay, $days, true) && $clock < $end))
            ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Accept local times at a minute boundary.
     *
     * @param mixed $value
     * @return bool
     */
    private function clockTime(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A(?:[01]\d|2[0-3]):[0-5]\d\z/', $value) === 1;
    }
}
