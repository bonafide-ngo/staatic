<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module\Rest;

use Staatic\WordPress\Publication\PublicationQueue;
use Staatic\WordPress\Publication\PublicationQueueRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use Throwable;

final class PublicationTriggerEndpoint
{
    public const NAMESPACE = 'staatic/v1';

    public const ENDPOINT = '/publish';

    public const QUEUE_STATUS_ENDPOINT = '/publish-queue/(?P<queueId>[0-9a-f-]{36})';

    /** @var PublicationQueue */
    private $publicationQueue;

    public function __construct(PublicationQueue $publicationQueue)
    {
        $this->publicationQueue = $publicationQueue;
    }

    public function hooks(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE, self::ENDPOINT, [[
            'methods' => 'POST',
            'callback' => [$this, 'trigger'],
            'permission_callback' => [$this, 'permissionCallback'],
            'args' => [
                'mode' => [
                    'required' => true,
                    'type' => 'string',
                    'enum' => ['full', 'changes']
                ]
            ]
        ]]);
        register_rest_route(self::NAMESPACE, self::QUEUE_STATUS_ENDPOINT, [[
            'methods' => 'GET',
            'callback' => [$this, 'queueStatus'],
            'permission_callback' => [$this, 'permissionCallback'],
            'args' => [
                'queueId' => [
                    'required' => true,
                    'type' => 'string'
                ]
            ]
        ]]);
    }

    public function trigger(WP_REST_Request $request)
    {
        $mode = $request->get_param('mode');
        if (!in_array($mode, ['full', 'changes'], \true)) {
            return new WP_Error('staatic_invalid_publish_mode', __('Mode must be "full" or "changes".', 'staatic'), [
                'status' => 400
            ]);
        }
        try {
            $queueId = $this->publicationQueue->enqueue($mode, get_current_user_id() ?: null);
        } catch (Throwable $failure) {
            return new WP_Error('staatic_publication_queue_failed', __('Unable to queue the publication.', 'staatic'), [
                'status' => 500
            ]);
        }

        return new WP_REST_Response([
            'queueId' => $queueId,
            'requestedMode' => $mode,
            'status' => PublicationQueueRepository::STATUS_QUEUED,
            'queueStatusUrl' => rest_url(self::NAMESPACE . '/publish-queue/' . $queueId)
        ], 202);
    }

    public function queueStatus(WP_REST_Request $request)
    {
        $queueEntry = $this->publicationQueue->find((string) $request->get_param('queueId'));
        if (!$queueEntry) {
            return new WP_Error('staatic_publication_queue_not_found', __('Queued publication not found.', 'staatic'), [
                'status' => 404
            ]);
        }

        return rest_ensure_response([
            'queueId' => $queueEntry['queue_uuid'],
            'requestedMode' => $queueEntry['requested_mode'],
            'status' => $queueEntry['status'],
            'publicationId' => $queueEntry['publication_uuid'],
            'publicationType' => $queueEntry['publication_type'],
            'createdAt' => $queueEntry['date_created'],
            'startedAt' => $queueEntry['date_started'],
            'finishedAt' => $queueEntry['date_finished'],
            'error' => $queueEntry['error']
        ]);
    }

    public function permissionCallback(WP_REST_Request $request): bool
    {
        return current_user_can('staatic_publish');
    }

}