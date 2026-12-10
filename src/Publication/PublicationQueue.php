<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use Throwable;

final class PublicationQueue
{
    public const REQUEST_HOOK = 'staatic_dispatch_publication_queue';

    public const PUMP_HOOK = 'staatic_process_publication_queue';

    /** @var PublicationManagerInterface */
    private $publicationManager;

    /** @var PublicationQueueRepository */
    private $repository;

    public function __construct(
        PublicationManagerInterface $publicationManager,
        PublicationQueueRepository $repository
    ) {
        $this->publicationManager = $publicationManager;
        $this->repository = $repository;
    }

    public function enqueue(string $mode, ?int $userId): string
    {
        if (!in_array($mode, ['full', 'changes'], \true)) {
            throw new \InvalidArgumentException("Invalid publication mode '{$mode}'.");
        }
        $queueId = $this->repository->enqueue($mode, $userId);
        try {
            $this->requestProcessing();
        } catch (Throwable $failure) {
            if (defined('WP_DEBUG') && \WP_DEBUG) {
                error_log('Staatic publication queue dispatch failed: ' . $failure->getMessage());
            }
            try {
                $this->scheduleProcessing();
            } catch (Throwable $scheduleFailure) {
                if (defined('WP_DEBUG') && \WP_DEBUG) {
                    error_log('Staatic could not schedule the persisted publication queue: ' . $scheduleFailure->getMessage());
                }
            }
        }

        return $queueId;
    }

    public function find(string $queueId): ?array
    {
        return $this->repository->find($queueId);
    }

    public function processNext(): void
    {
        if (!$this->repository->acquireProcessingLock()) {
            return;
        }
        $queueId = null;
        $publication = null;
        $claimed = false;
        try {
            $this->repository->recoverStarting();
            $this->repository->reconcileRunning();
            if ($this->publicationManager->isPublicationInProgress()) {
                $this->scheduleProcessing();

                return;
            }
            $request = $this->repository->findNextQueued();
            if (!$request || !$this->repository->markStarting($request['queue_uuid'])) {
                return;
            }
            $queueId = $request['queue_uuid'];
            $metadata = ['publicationQueueId' => $queueId];
            if ($request['requested_mode'] === 'changes') {
                $publication = $this->publicationManager->createPartialPublication($metadata);
            } else {
                $publication = $this->publicationManager->createPublication($metadata);
            }
            if (!$this->publicationManager->claimPublication($publication)) {
                $this->publicationManager->cancelPublication($publication);
                $this->repository->markQueued($queueId);
                $this->scheduleProcessing();

                return;
            }
            $claimed = \true;
            if (!$this->repository->markRunning($queueId, $publication)) {
                $this->publicationManager->cancelBackgroundPublisher($publication);

                return;
            }
            $this->publicationManager->initiateBackgroundPublisher($publication);
        } catch (Throwable $failure) {
            if ($publication && !$claimed) {
                $this->publicationManager->cancelPublication($publication);
            } elseif ($publication && $claimed) {
                $this->publicationManager->cancelBackgroundPublisher($publication);
            }
            if ($queueId) {
                $this->repository->markFailed($queueId, $failure->getMessage());
                $this->requestProcessing();
            }
        } finally {
            $this->repository->releaseProcessingLock();
        }
    }

    public function publicationFinished(Publication $publication, bool $isCli): void
    {
        $this->markTerminal($publication, PublicationQueueRepository::STATUS_COMPLETED);
        if ($isCli) {
            $this->requestProcessing();
        } else {
            $this->scheduleProcessing();
        }
    }

    public function publicationFailed(Publication $publication, Throwable $failure): void
    {
        $queueId = $publication->metadataByKey('publicationQueueId');
        if ($queueId) {
            $this->repository->markFailed($queueId, $failure->getMessage());
        }
        $this->scheduleProcessing();
    }

    public function publicationCanceled(Publication $publication, bool $processWasRunning): void
    {
        $queueId = $publication->metadataByKey('publicationQueueId');
        if ($queueId) {
            $this->repository->markCanceled($queueId);
        }
        if ($processWasRunning) {
            $this->scheduleProcessing();
        } else {
            $this->requestProcessing();
        }
    }

    public function cancelPendingBeforePublication(?Publication $publication = null): void
    {
        if ($publication && get_option('staatic_current_publication_id') !== $publication->id()) {
            return;
        }
        $locked = $this->repository->acquireProcessingLock(5);
        try {
            if ($publication && ($queueId = $publication->metadataByKey('publicationQueueId'))) {
                $this->repository->markCanceled($queueId);
            }
            $this->repository->cancelPending();
        } finally {
            if ($locked) {
                $this->repository->releaseProcessingLock();
            }
        }
    }

    public function backgroundProcessCompleted(?Publication $publication): void
    {
        if ($publication) {
            if ($publication->status()->isFailed()) {
                $this->markTerminal($publication, PublicationQueueRepository::STATUS_FAILED);
            } elseif ($publication->status()->isCanceled()) {
                $this->markTerminal($publication, PublicationQueueRepository::STATUS_CANCELED);
            } elseif ($publication->status()->isFinished()) {
                $this->markTerminal($publication, PublicationQueueRepository::STATUS_COMPLETED);
            }
        }
        $this->requestProcessing();
    }

    public function scheduleProcessing(): void
    {
        if (!wp_next_scheduled(self::PUMP_HOOK)) {
            wp_schedule_single_event(time() + 30, self::PUMP_HOOK);
        }
    }

    public function cleanup(): void
    {
        $this->repository->cleanup();
        $this->requestProcessing();
    }

    private function markTerminal(Publication $publication, string $status): void
    {
        $queueId = $publication->metadataByKey('publicationQueueId');
        if (!$queueId) {
            return;
        }
        if ($status === PublicationQueueRepository::STATUS_COMPLETED) {
            $this->repository->markCompleted($queueId);
        } elseif ($status === PublicationQueueRepository::STATUS_FAILED) {
            $this->repository->markFailed($queueId, __('The publication failed.', 'staatic'));
        } else {
            $this->repository->markCanceled($queueId);
        }
    }

    private function requestProcessing(): void
    {
        do_action(self::REQUEST_HOOK);
        $this->scheduleProcessing();
    }
}