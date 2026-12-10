<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use DateTimeInterface;

final class ChangeEvent
{
    public const TYPE_PUBLISHED = 'published';

    public const TYPE_UNPUBLISHED = 'unpublished';

    public const ENTITY_TYPE_POST = 'post';

    public const ENTITY_TYPE_TERM = 'term';

    /**
     * @var DateTimeInterface
     */
    private $eventDate;

    /**
     * @var string
     */
    private $eventType;

    /**
     * @var string
     */
    private $entityType;

    /**
     * @var string|null
     */
    private $entitySubType;

    /**
     * @var int
     */
    private $entityId;

    /**
     * @var string
     */
    private $title;

    /**
     * @var string
     */
    private $url;

    public function __construct(
        DateTimeInterface $eventDate,
        string $eventType,
        string $entityType,
        ?string $entitySubType,
        int $entityId,
        string $title,
        string $url
    ) {
        $this->eventDate = $eventDate;
        $this->eventType = $eventType;
        $this->entityType = $entityType;
        $this->entitySubType = $entitySubType;
        $this->entityId = $entityId;
        $this->title = $title;
        $this->url = $url;
    }

    public function eventDate(): DateTimeInterface
    {
        return $this->eventDate;
    }

    public function eventType(): string
    {
        return $this->eventType;
    }

    public function entityType(): string
    {
        return $this->entityType;
    }

    public function entitySubType(): ?string
    {
        return $this->entitySubType;
    }

    public function entityId(): int
    {
        return $this->entityId;
    }

    public function title(): string
    {
        return $this->title;
    }

    public function url(): string
    {
        return $this->url;
    }
}