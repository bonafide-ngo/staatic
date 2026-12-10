<?php

declare(strict_types=1);

namespace Staatic\WordPress\Publication;

use DateTimeImmutable;
use RuntimeException;
use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\Framework\Build;
use Staatic\Framework\BuildRepository\BuildRepositoryInterface;
use Staatic\Framework\Deployment;
use Staatic\WordPress\Factory\DeploymentFactory;
use Staatic\WordPress\Service\AdditionalPaths;
use Staatic\WordPress\Service\AdditionalUrls;
use Staatic\WordPress\Service\Polyfill;
use Staatic\WordPress\Service\SiteUrlProvider;
use Staatic\WordPress\Setting\Build\DestinationUrlSetting;
use Staatic\WordPress\Setting\Build\PreviewUrlSetting;
use WP_Error;
use wpdb;

final class PublicationManager implements PublicationManagerInterface
{
    /**
     * @var wpdb
     */
    private $wpdb;

    /**
     * @var BuildRepositoryInterface
     */
    private $buildRepository;

    /**
     * @var PublicationRepository
     */
    private $publicationRepository;

    /**
     * @var BackgroundPublisher
     */
    private $backgroundPublisher;

    /**
     * @var DeploymentFactory
     */
    private $deploymentFactory;

    /**
     * @var DestinationUrlSetting
     */
    private $destinationUrl;

    /**
     * @var PreviewUrlSetting
     */
    private $previewUrl;

    /**
     * @var SiteUrlProvider
     */
    private $siteUrlProvider;

    public function __construct(
        wpdb $wpdb,
        BuildRepositoryInterface $buildRepository,
        PublicationRepository $publicationRepository,
        BackgroundPublisher $backgroundPublisher,
        DeploymentFactory $deploymentFactory,
        DestinationUrlSetting $destinationUrl,
        PreviewUrlSetting $previewUrl,
        SiteUrlProvider $siteUrlProvider
    )
    {
        $this->wpdb = $wpdb;
        $this->buildRepository = $buildRepository;
        $this->publicationRepository = $publicationRepository;
        $this->backgroundPublisher = $backgroundPublisher;
        $this->deploymentFactory = $deploymentFactory;
        $this->destinationUrl = $destinationUrl;
        $this->previewUrl = $previewUrl;
        $this->siteUrlProvider = $siteUrlProvider;
    }

    public function currentPublicationId(): ?string
    {
        // Cannot use get_option() since this may be cached and we do not want that.
        $currentPublicationId = $this->wpdb->get_var(
            $this->wpdb->prepare("SELECT option_value FROM {$this->wpdb->prefix}options WHERE option_name = %s", 'staatic_current_publication_id')
        );

        return $currentPublicationId ?: null;
    }

    public function isPublicationInProgress(): bool
    {
        return (bool) $this->currentPublicationId();
    }

    /**
     * @param mixed[] $metadata
     * @param Build|null $build
     * @param Deployment|null $deployment
     * @param bool $isPreview
     */
    public function createPublication(
        $metadata = [],
        $build = null,
        $deployment = null,
        $isPreview = \false
    ): Publication
    {
        $this->validateTarget($isPreview);
        $build = $build ?? $this->createBuild($isPreview);
        $deployment = $deployment ?? $this->deploymentFactory->create($build->id());
        $publication = new Publication(
            $this->publicationRepository->nextId(),
            new DateTimeImmutable(),
            $build,
            $deployment,
            $isPreview,
            get_current_user_id() ?: null,
            $metadata
        );
        $this->publicationRepository->add($publication);

        return $publication;
    }

    public function createPartialPublication($metadata = [], $isPreview = \false): Publication
    {
        $activePublicationId = get_option($isPreview ? 'staatic_active_preview_publication_id' : 'staatic_active_publication_id');
        $parentPublication = $activePublicationId ? $this->publicationRepository->find($activePublicationId) : null;
        if (!$parentPublication || !$this->isCompatibleParent($parentPublication, $isPreview)) {
            return $this->createPublication($metadata, null, null, $isPreview);
        }

        $baseline = ChangeEventBaseline::date($parentPublication);
        $trackingStarted = get_option('staatic_change_tracking_started');
        if (!$trackingStarted || $baseline->getTimestamp() <= (new DateTimeImmutable($trackingStarted))->getTimestamp()) {
            return $this->createPublication($metadata, null, null, $isPreview);
        }

        $changeEventRepository = new ChangeEventRepository($this->wpdb);
        if (!$changeEventRepository->countForRange($baseline, new DateTimeImmutable())) {
            return $this->createPublication($metadata, null, null, $isPreview);
        }

        $metadata['changeEventsFrom'] = $baseline->format('c');
        $metadata['changeEventsSince'] = $baseline->format('c');
        $build = $this->createBuild($isPreview, $parentPublication->build()->id());

        return $this->createPublication(
            $metadata,
            $build,
            $this->deploymentFactory->create($build->id()),
            $isPreview
        );
    }

    /**
     * @param Publication $publication
     */
    public function claimPublication($publication): bool
    {
        $optionName = 'staatic_current_publication_id';
        $insertQuery = $this->wpdb->prepare(
            "INSERT IGNORE INTO {$this->wpdb->prefix}options (option_name, option_value, autoload) VALUES (%s, %s, %s)",
            $optionName,
            '',
            'yes'
        );
        if ($this->wpdb->query($insertQuery) === \false) {
            return \false;
        }

        $claimQuery = $this->wpdb->prepare(
            "UPDATE {$this->wpdb->prefix}options SET option_value = %s WHERE option_name = %s AND (option_value = %s OR option_value IS NULL)",
            $publication->id(),
            $optionName,
            ''
        );
        if ($this->wpdb->query($claimQuery) !== 1) {
            return \false;
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
        wp_cache_delete($optionName, 'options');
        update_option('staatic_latest_publication_id', $publication->id());

        return \true;
    }

    /**
     * @param Publication $publication
     */
    public function cancelPublication($publication): void
    {
        $publication->markCanceled();
        $this->publicationRepository->update($publication);
    }

    /**
     * @param Publication $publication
     */
    public function initiateBackgroundPublisher($publication): void
    {
        $this->backgroundPublisher->initiatePublication($publication);
    }

    /**
     * @param Publication $publication
     */
    public function cancelBackgroundPublisher($publication): void
    {
        $this->backgroundPublisher->cancelPublication($publication);
    }

    /**
     * @param bool $isPreview
     * @param string|null $parentBuildId
     */
    public function createBuild($isPreview = \false, $parentBuildId = null): Build
    {
        $this->validateTarget($isPreview);
        $destinationUrl = $isPreview ? $this->previewUrl->value() : $this->destinationUrl->value();
        $build = new Build($this->buildRepository->nextId(), ($this->siteUrlProvider)(), new Uri(
            $destinationUrl
        ), $parentBuildId);
        $this->buildRepository->add($build);

        return $build;
    }

    /**
     * @param Publication $publication
     * @param bool $isPreview
     */
    public function isCompatibleParent($publication, $isPreview = \false): bool
    {
        return $publication->isPreview() === $isPreview && $publication->build()->isFinishedCrawling() && (string) $publication->build()->entryUrl() === (string) ($this->siteUrlProvider)() && (string) $publication->build()->destinationUrl() === (string) new Uri(
            $isPreview ? $this->previewUrl->value() : $this->destinationUrl->value()
        );
    }

    private function validateTarget(bool $isPreview): void
    {
        if ($isPreview && !apply_filters('staatic_deployment_strategy_supports_preview', \false)) {
            throw new RuntimeException(
                __('The configured deployment method does not support preview publications.', 'staatic')
            );
        }
    }

    /**
     * @param string $urls
     * @param string $paths
     */
    public function validateSubsetRequest($urls, $paths): WP_Error
    {
        $errors = new WP_Error();
        if (!$urls && !$paths) {
            $errors->add('form', __('Please add one or more URLs or paths.', 'staatic'));

            return $errors;
        }
        if ($urls) {
            $urlErrors = AdditionalUrls::validate($urls, ($this->siteUrlProvider)());
            Polyfill::mergeErrors($errors, $urlErrors);
        }
        if ($paths) {
            $pathErrors = AdditionalPaths::validate($paths);
            Polyfill::mergeErrors($errors, $pathErrors);
        }

        return $errors;
    }
}
