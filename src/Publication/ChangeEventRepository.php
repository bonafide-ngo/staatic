<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use DateTimeImmutable;
use DateTimeInterface;
use Generator;
use RuntimeException;
use Staatic\WordPress\Util\DateUtil;
use wpdb;

final class ChangeEventRepository
{
    /** @var wpdb */
    private $wpdb;

    /** @var string */
    private $tableName;

    private const BATCH_SIZE = 500;

    public function __construct(wpdb $wpdb, string $tableName = 'staatic_change_events')
    {
        $this->wpdb = $wpdb;
        $this->tableName = $wpdb->prefix . $tableName;
    }

    public function add(ChangeEvent $event): void
    {
        $result = $this->wpdb->insert($this->tableName, [
            'event_date' => DateUtil::formatSqlDateTime($event->eventDate()),
            'event_type' => $event->eventType(),
            'entity_type' => $event->entityType(),
            'entity_sub_type' => $event->entitySubType(),
            'entity_id' => $event->entityId(),
            'title' => $event->title(),
            'url' => $event->url()
        ]);
        if ($result === \false) {
            throw new RuntimeException("Unable to add change event: {$this->wpdb->last_error}");
        }
    }

    public function countForRange(DateTimeInterface $dateSince, DateTimeInterface $dateUntil): int
    {
        $query = $this->wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->tableName} WHERE event_date >= %s AND event_date < %s",
            DateUtil::formatSqlDateTime($dateSince),
            DateUtil::formatSqlDateTime($dateUntil)
        );

        return (int) $this->wpdb->get_var($query);
    }

    /** @return Generator<string> */
    public function urlsForRange(DateTimeInterface $dateSince, DateTimeInterface $dateUntil): Generator
    {
        $cursor = 0;
        do {
            $rows = $this->wpdb->get_results($this->wpdb->prepare(
                "SELECT id, url FROM {$this->tableName} WHERE event_date >= %s AND event_date < %s AND id > %d ORDER BY id ASC LIMIT %d",
                DateUtil::formatSqlDateTime($dateSince),
                DateUtil::formatSqlDateTime($dateUntil),
                $cursor,
                self::BATCH_SIZE
            ), \ARRAY_A);
            if (!is_array($rows) || $rows === []) {
                return;
            }
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                yield (string) $row['url'];
            }
        } while (count($rows) === self::BATCH_SIZE);
    }

    public function deleteBeforeDate(DateTimeInterface $beforeDate): void
    {
        $result = $this->wpdb->query($this->wpdb->prepare(
            "DELETE FROM {$this->tableName} WHERE event_date < %s",
            DateUtil::formatSqlDateTime($beforeDate)
        ));
        if ($result === \false) {
            throw new RuntimeException("Unable to clean change events: {$this->wpdb->last_error}");
        }
    }

    public function cleanup(): void
    {
        $publicationIds = array_filter([
            get_option('staatic_active_publication_id'),
            get_option('staatic_active_preview_publication_id')
        ]);
        if ($publicationIds === []) {
            return;
        }

        $oldestBaseline = null;
        foreach ($publicationIds as $publicationId) {
            $query = $this->wpdb->prepare(
                "SELECT p.metadata, b.date_created FROM {$this->wpdb->prefix}staatic_publications p INNER JOIN {$this->wpdb->prefix}staatic_builds b ON b.uuid = p.build_uuid WHERE p.uuid = UNHEX(REPLACE(%s, '-', ''))",
                $publicationId
            );
            $row = $this->wpdb->get_row($query, \ARRAY_A);
            if (!is_array($row)) {
                return;
            }
            $metadata = json_decode($row['metadata'], \true);
            $changeEventsSince = is_array($metadata) ? ($metadata['changeEventsSince'] ?? null) : null;
            $baseline = $changeEventsSince ? new DateTimeImmutable($changeEventsSince) : new DateTimeImmutable(
                $row['date_created']
            );
            if (!$oldestBaseline || $baseline->getTimestamp() < $oldestBaseline->getTimestamp()) {
                $oldestBaseline = $baseline;
            }
        }
        if ($oldestBaseline) {
            $this->deleteBeforeDate($oldestBaseline);
        }
    }
}