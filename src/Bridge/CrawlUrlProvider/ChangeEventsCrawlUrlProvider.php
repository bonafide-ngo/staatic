<?php

declare(strict_types=1);

namespace Staatic\WordPress\Bridge\CrawlUrlProvider;

use DateTimeInterface;
use Generator;
use Staatic\Vendor\GuzzleHttp\Psr7\Uri;
use Staatic\Vendor\GuzzleHttp\Psr7\UriResolver;
use Staatic\Vendor\Psr\Http\Message\UriInterface;
use Staatic\Crawler\CrawlUrl;
use Staatic\Crawler\CrawlUrlProvider\CrawlUrlProviderInterface;
use Staatic\WordPress\Publication\ChangeEventRepository;

final class ChangeEventsCrawlUrlProvider implements CrawlUrlProviderInterface
{
    /** @var ChangeEventRepository */
    private $changeEventRepository;

    /** @var DateTimeInterface */
    private $dateSince;

    /** @var DateTimeInterface */
    private $dateUntil;

    /** @var UriInterface */
    private $baseUrl;

    public function __construct(
        ChangeEventRepository $changeEventRepository,
        DateTimeInterface $dateSince,
        DateTimeInterface $dateUntil,
        UriInterface $baseUrl
    ) {
        $this->changeEventRepository = $changeEventRepository;
        $this->dateSince = $dateSince;
        $this->dateUntil = $dateUntil;
        $this->baseUrl = $baseUrl;
    }

    /** @return Generator<CrawlUrl> */
    public function provide(): Generator
    {
        $processedUrls = [];
        foreach ($this->changeEventRepository->urlsForRange($this->dateSince, $this->dateUntil) as $url) {
            $normalizedUrl = (string) UriResolver::resolve($this->baseUrl, new Uri($url));
            if (isset($processedUrls[$normalizedUrl])) {
                continue;
            }
            $processedUrls[$normalizedUrl] = true;
            yield CrawlUrl::create(new Uri($normalizedUrl));
        }
    }
}