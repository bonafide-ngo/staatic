<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use Staatic\Vendor\WP_Async_Request;

final class PublicationQueueRequest extends WP_Async_Request
{
    /** @var PublicationQueue */
    private $publicationQueue;

    /** @var string */
    protected $prefix = 'staatic';

    /** @var string */
    protected $action = 'publication_queue_worker';

    public function __construct(PublicationQueue $publicationQueue)
    {
        $this->publicationQueue = $publicationQueue;
        if (is_multisite()) {
            $this->prefix = sprintf('%d_%s', get_current_blog_id(), $this->prefix);
        }
        parent::__construct();
    }

    protected function handle()
    {
        $this->publicationQueue->processNext();
    }

    protected function get_post_args()
    {
        return array_merge(parent::get_post_args(), [
            'timeout' => 1
        ]);
    }
}