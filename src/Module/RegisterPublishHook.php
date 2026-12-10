<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module;

use Staatic\WordPress\Publication\ChangeEventRepository;
use Staatic\WordPress\Publication\PublicationManager;
use Staatic\WordPress\Publication\PublicationQueue;
use Staatic\WordPress\Publication\PublicationQueueRepository;
use Staatic\WordPress\Publication\PublicationQueueRequest;
use Staatic\WordPress\Module\Rest\PublicationTriggerEndpoint;

final class RegisterPublishHook implements ModuleInterface
{
    /**
     * @var PublicationManager
     */
    private $publicationManager;

    /** @var PublicationQueue|null */
    private $publicationQueue;

    /** @var string */
    public const HOOK = 'staatic_publish';

    public function __construct(PublicationManager $publicationManager)
    {
        $this->publicationManager = $publicationManager;
    }

    public function hooks(): void
    {
        add_action(self::HOOK, [$this, 'publish']);
        (new TrackChangeEvents(new ChangeEventRepository($GLOBALS['wpdb'])))->hooks();
        $this->publicationQueue = new PublicationQueue(
            $this->publicationManager,
            new PublicationQueueRepository($GLOBALS['wpdb'])
        );
        $queueRequest = new PublicationQueueRequest($this->publicationQueue);
        add_action(PublicationQueue::REQUEST_HOOK, [$queueRequest, 'dispatch']);
        add_action(PublicationQueue::PUMP_HOOK, [$this->publicationQueue, 'processNext']);
        add_action('staatic_publication_finished', [$this->publicationQueue, 'publicationFinished'], 10, 2);
        add_action('staatic_publication_failed', [$this->publicationQueue, 'publicationFailed'], 10, 2);
        add_action('staatic_publication_canceled', [$this->publicationQueue, 'publicationCanceled'], 10, 2);
        add_action('staatic_cancel_pending_publications', [$this->publicationQueue, 'cancelPendingBeforePublication'], 10, 1);
        add_action('staatic_publication_worker_completed', [$this->publicationQueue, 'backgroundProcessCompleted']);
        add_action('staatic_cleanup', [$this->publicationQueue, 'cleanup']);
        (new PublicationTriggerEndpoint($this->publicationQueue))->hooks();
    }

    public function publish(): void
    {
        $this->publicationQueue->enqueue('full', get_current_user_id() ?: null);
    }
}
