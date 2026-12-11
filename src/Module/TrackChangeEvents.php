<?php

declare(strict_types=1);

namespace Staatic\WordPress\Module;

use DateTimeImmutable;
use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\Vendor\GuzzleHttp\Psr7\UriResolver;
use Staatic\WordPress\Publication\ChangeEvent;
use Staatic\WordPress\Publication\ChangeEventRepository;
use WP_Post;
use WP_Taxonomy;
use WP_Term;

final class TrackChangeEvents implements ModuleInterface
{
    /** @var ChangeEventRepository */
    private $changeEventRepository;

    /** @var array<string, bool> */
    private $handledUrls = [];

    /** @var array<string, string> */
    private $termUrlsBefore = [];

    public function __construct(ChangeEventRepository $changeEventRepository)
    {
        $this->changeEventRepository = $changeEventRepository;
    }

    public function hooks(): void
    {
        if (!get_option('staatic_change_tracking_started')) {
            update_option('staatic_change_tracking_started', (new DateTimeImmutable())->format('c'));
        }
        add_action('post_updated', [$this, 'handlePostUpdated'], 10, 3);
        add_action('future_to_publish', [$this, 'handleScheduledPostPublished'], 10, 1);
        add_action('save_post', [$this, 'handleSavePost'], 10, 3);
        add_action('before_delete_post', [$this, 'handleDeletePost'], 10, 2);
        add_action('set_object_terms', [$this, 'handleSetObjectTerms'], 10, 6);
        add_action('edit_terms', [$this, 'handleTermEdit'], 10, 3);
        add_action('edited_term', [$this, 'handleTermEdited'], 10, 4);
        add_action('create_term', [$this, 'handleCreateTerm'], 10, 4);
        add_action('pre_delete_term', [$this, 'handleDeleteTerm'], 10, 2);
    }

    public function handlePostUpdated(int $postId, WP_Post $postAfter, WP_Post $postBefore): void
    {
        $statusBefore = $postBefore->post_status;
        $statusAfter = $postAfter->post_status;
        if ($statusBefore !== 'publish' && $statusAfter !== 'publish') {
            return;
        }
        if (!$this->isQualifiedPost($postAfter)) {
            if ($statusBefore === 'publish' && $this->isQualifiedPost($postBefore)) {
                $this->createPostEvent(ChangeEvent::TYPE_UNPUBLISHED, $postBefore, $this->getPostUrl($postBefore));
            }

            return;
        }

        $urlBefore = $this->getPostUrl($postBefore);
        $urlAfter = $this->getPostUrl($postAfter);
        if ($statusBefore === 'publish' && ($statusAfter !== 'publish' || $urlBefore !== $urlAfter)) {
            $this->createPostEvent(ChangeEvent::TYPE_UNPUBLISHED, $postBefore, $urlBefore);
        }
        if ($statusAfter === 'publish') {
            $this->createPostEvent(ChangeEvent::TYPE_PUBLISHED, $postAfter, $urlAfter);
        }
    }

    public function handleScheduledPostPublished(WP_Post $post): void
    {
        if ($this->isQualifiedPost($post)) {
            $this->createPostEvent(ChangeEvent::TYPE_PUBLISHED, $post);
        }
    }

    public function handleSavePost(int $postId, WP_Post $post, bool $update): void
    {
        if (!$update && $post->post_status === 'publish' && $this->isQualifiedPost($post)) {
            $this->createPostEvent(ChangeEvent::TYPE_PUBLISHED, $post);
        }
    }

    public function handleDeletePost(int $postId, ?WP_Post $post = null): void
    {
        $post = $post ?: get_post($postId);
        if ($post instanceof WP_Post && $post->post_status === 'publish' && $this->isQualifiedPost($post)) {
            $this->createPostEvent(ChangeEvent::TYPE_UNPUBLISHED, $post);
        }
    }

    public function handleSetObjectTerms(
        int $objectId,
        $terms,
        array $termTaxonomyIds,
        string $taxonomySlug,
        bool $append,
        array $oldTermTaxonomyIds
    ): void {
        if (!$this->isPublicTaxonomy($taxonomySlug)) {
            return;
        }
        $post = get_post($objectId);
        if (!$post instanceof WP_Post || $post->post_status !== 'publish' || !$this->isQualifiedPost($post)) {
            return;
        }
        $termTaxonomyIds = array_unique(array_map('intval', array_merge($termTaxonomyIds, $oldTermTaxonomyIds)));
        foreach ($termTaxonomyIds as $termTaxonomyId) {
            $term = get_term_by('term_taxonomy_id', $termTaxonomyId, $taxonomySlug);
            if ($term instanceof WP_Term) {
                $this->createTermEventsForTermAndAncestors(ChangeEvent::TYPE_PUBLISHED, $taxonomySlug, $term);
            }
        }
        $this->createPostLanguageHomeEvent($post);
    }

    public function handleTermEdit(int $termId, string $taxonomySlug, array $args): void
    {
        $url = get_term_link($termId, $taxonomySlug);
        if (is_string($url)) {
            $this->termUrlsBefore["{$taxonomySlug}/{$termId}"] = $this->normalizeUrl($url);
        }
    }

    public function handleTermEdited(int $termId, int $taxonomyId, string $taxonomySlug, array $args): void
    {
        if (!$this->isPublicTaxonomy($taxonomySlug)) {
            return;
        }
        $key = "{$taxonomySlug}/{$termId}";
        $urlBefore = $this->termUrlsBefore[$key] ?? null;
        $urlAfter = get_term_link($termId, $taxonomySlug);
        if (is_string($urlAfter)) {
            $urlAfter = $this->normalizeUrl($urlAfter);
        }
        if ($urlBefore && $urlBefore !== $urlAfter) {
            $this->createTermEvent(ChangeEvent::TYPE_UNPUBLISHED, $taxonomySlug, $termId, $urlBefore);
        }
        if (is_string($urlAfter)) {
            $this->createTermEvent(ChangeEvent::TYPE_PUBLISHED, $taxonomySlug, $termId, $urlAfter);
        }
        unset($this->termUrlsBefore[$key]);
    }

    public function handleCreateTerm(int $termId, int $taxonomyId, string $taxonomySlug, array $args): void
    {
        if (!$this->isPublicTaxonomy($taxonomySlug)) {
            return;
        }
        $url = get_term_link($termId, $taxonomySlug);
        if (is_string($url)) {
            $this->createTermEvent(ChangeEvent::TYPE_PUBLISHED, $taxonomySlug, $termId, $this->normalizeUrl($url));
        }
    }

    public function handleDeleteTerm(int $termId, string $taxonomySlug): void
    {
        if (!$this->isPublicTaxonomy($taxonomySlug)) {
            return;
        }
        $url = get_term_link($termId, $taxonomySlug);
        if (is_string($url)) {
            $this->createTermEvent(ChangeEvent::TYPE_UNPUBLISHED, $taxonomySlug, $termId, $this->normalizeUrl($url));
        }
    }

    private function createPostEvent(string $eventType, WP_Post $post, ?string $url = null): void
    {
        $url = $this->normalizeUrl($url ?: $this->getPostUrl($post));
        if (isset($this->handledUrls[$url])) {
            return;
        }
        $this->handledUrls[$url] = true;
        $this->changeEventRepository->add(new ChangeEvent(
            new DateTimeImmutable(),
            $eventType,
            ChangeEvent::ENTITY_TYPE_POST,
            $post->post_type,
            (int) $post->ID,
            $post->post_title,
            $url
        ));
        $this->createPostTermEvents($post);
        $this->createPostLanguageHomeEvent($post);
    }

    private function createPostLanguageHomeEvent(WP_Post $post): void
    {
        $languageHomeUrl = $this->postLanguageHomeUrl($post);
        if (!$languageHomeUrl) {
            return;
        }
        $url = $this->normalizeUrl($languageHomeUrl);
        if (isset($this->handledUrls[$url])) {
            return;
        }
        $this->handledUrls[$url] = true;
        $this->changeEventRepository->add(new ChangeEvent(
            new DateTimeImmutable(),
            ChangeEvent::TYPE_PUBLISHED,
            ChangeEvent::ENTITY_TYPE_POST,
            $post->post_type,
            (int) $post->ID,
            $post->post_title,
            $url
        ));
    }

    private function postLanguageHomeUrl(WP_Post $post): ?string
    {
        if (function_exists('pll_get_post_language') && function_exists('pll_home_url')) {
            $languageCode = pll_get_post_language($post->ID, 'slug');
            if (is_string($languageCode) && $languageCode !== '') {
                $homeUrl = pll_home_url($languageCode);

                return is_string($homeUrl) ? $homeUrl : null;
            }
        }
        if (!has_filter('wpml_element_language_code') || !has_filter('wpml_permalink')) {
            return null;
        }
        $languageCode = apply_filters('wpml_element_language_code', null, [
            'element_id' => (int) $post->ID,
            'element_type' => 'post_' . $post->post_type
        ]);
        if (!is_string($languageCode) || $languageCode === '') {
            return null;
        }
        $homeUrl = apply_filters('wpml_permalink', trailingslashit((string) get_option('home')), $languageCode, true);

        return is_string($homeUrl) ? $homeUrl : null;
    }

    private function createPostTermEvents(WP_Post $post): void
    {
        foreach (get_object_taxonomies($post->post_type) as $taxonomySlug) {
            if (!$this->isPublicTaxonomy($taxonomySlug)) {
                continue;
            }
            $terms = wp_get_object_terms($post->ID, $taxonomySlug);
            if (is_wp_error($terms)) {
                continue;
            }
            foreach ($terms as $term) {
                if ($term instanceof WP_Term) {
                    $this->createTermEventsForTermAndAncestors(
                        ChangeEvent::TYPE_PUBLISHED,
                        $taxonomySlug,
                        $term
                    );
                }
            }
        }
    }

    private function createTermEventsForTermAndAncestors(string $eventType, string $taxonomySlug, WP_Term $term): void
    {
        $termIds = array_unique(array_merge(
            [(int) $term->term_id],
            array_map('intval', get_ancestors($term->term_id, $taxonomySlug, 'taxonomy'))
        ));
        foreach ($termIds as $termId) {
            $termUrl = get_term_link($termId, $taxonomySlug);
            if (is_string($termUrl)) {
                $this->createTermEvent($eventType, $taxonomySlug, $termId, $termUrl);
            }
        }
    }

    private function createTermEvent(string $eventType, string $taxonomySlug, int $termId, string $url): void
    {
        $term = get_term($termId, $taxonomySlug);
        if (!$term instanceof WP_Term) {
            return;
        }
        $url = $this->normalizeUrl($url);
        $this->changeEventRepository->add(new ChangeEvent(
            new DateTimeImmutable(),
            $eventType,
            ChangeEvent::ENTITY_TYPE_TERM,
            $taxonomySlug,
            (int) $term->term_id,
            $term->name,
            $url
        ));
    }

    private function getPostUrl(WP_Post $post): string
    {
        $url = get_permalink($post);
        if ($post->post_status === 'trash' && substr($post->post_name, -9) === '__trashed') {
            $url = str_replace('__trashed', '', $url);
        }

        return $this->normalizeUrl($url);
    }

    private function isQualifiedPost(WP_Post $post): bool
    {
        if (wp_is_post_revision($post) || wp_is_post_autosave($post)) {
            return false;
        }
        $postType = get_post_type_object($post->post_type);

        return $postType && $postType->public && $postType->show_in_nav_menus;
    }

    private function isPublicTaxonomy(string $slug): bool
    {
        $taxonomy = get_taxonomy($slug);

        return $taxonomy instanceof WP_Taxonomy && $taxonomy->public;
    }

    private function normalizeUrl(string $url): string
    {
        return (string) UriResolver::resolve(new Uri(home_url('/')), new Uri($url));
    }
}