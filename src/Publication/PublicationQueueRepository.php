<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use DateTimeImmutable;
use RuntimeException;
use Staatic\Vendor\Ramsey\Uuid\Uuid;
use Staatic\WordPress\Util\DateUtil;
use wpdb;

final class PublicationQueueRepository
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_STARTING = 'starting';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELED = 'canceled';

    /** @var wpdb */
    private $wpdb;

    /** @var string */
    private $tableName;

    /** @var string */
    private $lockName;

    public function __construct(wpdb $wpdb, string $tableName = 'staatic_publication_queue')
    {
        $this->wpdb = $wpdb;
        $this->tableName = $wpdb->prefix . $tableName;
        $this->lockName = 'staatic_queue_' . substr(md5($wpdb->prefix), 0, 32);
    }

    public function enqueue(string $mode, ?int $userId): string
    {
        $queueId = (string) Uuid::uuid4();
        $result = $this->wpdb->insert($this->tableName, [
            'queue_uuid' => $queueId,
            'requested_mode' => $mode,
            'status' => self::STATUS_QUEUED,
            'user_id' => $userId,
            'date_created' => DateUtil::formatSqlDateTime(new DateTimeImmutable())
        ]);
        if ($result === \false) {
            throw new RuntimeException("Unable to queue publication: {$this->wpdb->last_error}");
        }

        return $queueId;
    }

    public function find(string $queueId): ?array
    {
        $row = $this->wpdb->get_row($this->wpdb->prepare(
            "SELECT * FROM {$this->tableName} WHERE queue_uuid = %s",
            $queueId
        ), \ARRAY_A);

        return is_array($row) ? $row : null;
    }

    public function findNextQueued(): ?array
    {
        $row = $this->wpdb->get_row(
            "SELECT * FROM {$this->tableName} WHERE status = 'queued' ORDER BY id ASC LIMIT 1",
            \ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    public function markStarting(string $queueId): bool
    {
        $result = $this->wpdb->update($this->tableName, [
            'status' => self::STATUS_STARTING
        ], [
            'queue_uuid' => $queueId,
            'status' => self::STATUS_QUEUED
        ]);
        if ($result === \false) {
            throw new RuntimeException("Unable to reserve queued publication {$queueId}: {$this->wpdb->last_error}");
        }

        return $result === 1;
    }

    public function markRunning(string $queueId, Publication $publication): bool
    {
        $result = $this->wpdb->update($this->tableName, [
            'status' => self::STATUS_RUNNING,
            'publication_uuid' => $publication->id(),
            'publication_type' => $publication->type()->type(),
            'date_started' => DateUtil::formatSqlDateTime(new DateTimeImmutable()),
            'error' => null
        ], [
            'queue_uuid' => $queueId,
            'status' => self::STATUS_STARTING
        ]);
        if ($result === \false) {
            throw new RuntimeException("Unable to start queued publication {$queueId}: {$this->wpdb->last_error}");
        }

        return $result === 1;
    }

    public function markQueued(string $queueId): void
    {
        $this->update($queueId, [
            'status' => self::STATUS_QUEUED,
            'publication_uuid' => null,
            'publication_type' => null,
            'date_started' => null
        ]);
    }

    public function markCompleted(string $queueId): void
    {
        $this->markFinished($queueId, self::STATUS_COMPLETED, null);
    }

    public function markFailed(string $queueId, string $error): void
    {
        $this->markFinished($queueId, self::STATUS_FAILED, substr($error, 0, 2000));
    }

    public function markCanceled(string $queueId): void
    {
        $this->markFinished($queueId, self::STATUS_CANCELED, null);
    }

    public function recoverStarting(): void
    {
        $result = $this->wpdb->update($this->tableName, [
            'status' => self::STATUS_QUEUED,
            'publication_uuid' => null,
            'publication_type' => null,
            'date_started' => null
        ], [
            'status' => self::STATUS_STARTING
        ]);
        if ($result === \false) {
            throw new RuntimeException("Unable to recover the publication queue: {$this->wpdb->last_error}");
        }
    }

    public function reconcileRunning(): void
    {
        $rows = $this->wpdb->get_results(
            "SELECT q.queue_uuid, q.publication_uuid, p.status AS publication_status FROM {$this->tableName} q LEFT JOIN {$this->wpdb->prefix}staatic_publications p ON p.uuid = UNHEX(REPLACE(q.publication_uuid, '-', '')) WHERE q.status = 'running'",
            \ARRAY_A
        );
        if (!is_array($rows)) {
            return;
        }
        foreach ($rows as $row) {
            if (!$row['publication_uuid'] || !$row['publication_status']) {
                $this->markFailed($row['queue_uuid'], __('The queued publication record could not be found.', 'staatic'));
            } elseif ($row['publication_status'] === PublicationStatus::STATUS_FINISHED) {
                $this->markCompleted($row['queue_uuid']);
            } elseif ($row['publication_status'] === PublicationStatus::STATUS_FAILED) {
                $this->markFailed($row['queue_uuid'], __('The publication failed.', 'staatic'));
            } elseif ($row['publication_status'] === PublicationStatus::STATUS_CANCELED) {
                $this->markCanceled($row['queue_uuid']);
            }
        }
    }

    public function acquireProcessingLock(int $timeoutSeconds = 0): bool
    {
        return (string) $this->wpdb->get_var($this->wpdb->prepare(
            'SELECT GET_LOCK(%s, %d)',
            $this->lockName,
            $timeoutSeconds
        )) === '1';
    }

    public function releaseProcessingLock(): void
    {
        $this->wpdb->get_var($this->wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->lockName));
    }

    public function cancelPending(): void
    {
        $result = $this->wpdb->query($this->wpdb->prepare(
            "UPDATE {$this->tableName} SET status = %s, date_finished = %s, error = %s WHERE status IN (%s, %s)",
            self::STATUS_CANCELED,
            DateUtil::formatSqlDateTime(new DateTimeImmutable()),
            __('Canceled because the active publication was canceled.', 'staatic'),
            self::STATUS_QUEUED,
            self::STATUS_STARTING
        ));
        if ($result === \false) {
            throw new RuntimeException("Unable to cancel queued publications: {$this->wpdb->last_error}");
        }
    }

    public function cleanup(): void
    {
        $result = $this->wpdb->query($this->wpdb->prepare(
            "DELETE FROM {$this->tableName} WHERE status IN (%s, %s, %s) AND date_finished < %s",
            self::STATUS_COMPLETED,
            self::STATUS_FAILED,
            self::STATUS_CANCELED,
            (new DateTimeImmutable('-30 days'))->format('Y-m-d H:i:s')
        ));
        if ($result === \false) {
            throw new RuntimeException("Unable to clean the publication queue: {$this->wpdb->last_error}");
        }
    }

    private function markFinished(string $queueId, string $status, ?string $error): void
    {
        $this->update($queueId, [
            'status' => $status,
            'date_finished' => DateUtil::formatSqlDateTime(new DateTimeImmutable()),
            'error' => $error
        ]);
    }

    private function update(string $queueId, array $data): void
    {
        if ($this->wpdb->update($this->tableName, $data, ['queue_uuid' => $queueId]) === \false) {
            throw new RuntimeException("Unable to update queued publication {$queueId}: {$this->wpdb->last_error}");
        }
    }
}