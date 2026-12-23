<?php

/**
 * NovaeZSEOBundle UrlMatcherTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\Url;

use Ibexa\Contracts\Core\Repository\LanguageResolver;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\URLAliasService;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\URLAlias;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\MVC\Symfony\SiteAccess\MatcherBuilder;
use Ibexa\Core\MVC\Symfony\SiteAccess\Provider\StaticSiteAccessProvider;
use Ibexa\Core\MVC\Symfony\SiteAccess\Router;
use Ibexa\Core\Repository\Values\Content\Location;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatcher;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatchResult;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Runs without any RequestStack / Request: the matcher only gets explicit inputs (as in a worker).
 * A real siteaccess Router is used so host, port and URI-prefix (compound) matchers are exercised.
 *
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class UrlMatcherTest extends TestCase
{
    /** siteaccess => [root location id, root alias path, languages, excluded uri prefixes] */
    private const SITEACCESSES = [
        'site' => [42, '/site-root', ['eng-GB'], ['/media']],
        'multi_fr' => [43, '/multi', ['fre-FR', 'eng-GB'], []],
        'preview' => [2, '/', ['eng-GB'], []],
    ];

    /** internal alias path => [type, destination location id, language codes, always available] */
    private const ALIASES = [
        '/site-root/news/article-1' => [URLAlias::LOCATION, 100, ['eng-GB'], false],
        '/multi/actualites' => [URLAlias::LOCATION, 200, ['fre-FR', 'eng-GB'], false],
        '/multi/only-german' => [URLAlias::LOCATION, 201, ['ger-DE'], false],
        '/multi/always' => [URLAlias::LOCATION, 202, ['ger-DE'], true],
        '/news/article-1' => [URLAlias::LOCATION, 300, ['eng-GB'], false],
        '/site-root/some-module' => [URLAlias::RESOURCE, 'module/view', ['eng-GB'], false],
        '/media/images/logo' => [URLAlias::LOCATION, 400, ['eng-GB'], true],
    ];

    private int $reverseLookups = 0;

    private bool $showAllTranslations = false;

    /** @var array<int, bool> */
    private array $showAllDuringLookup = [];

    public function testHostMatch(): void
    {
        $result = ($this->createMatcher())('https://site.example.com/news/article-1');

        $this->assertTrue($result->isMatched());
        $this->assertSame(BulkEditRow::STATUS_MATCHED, $result->status);
        $this->assertSame('site', $result->siteaccess);
        $this->assertSame(1100, $result->contentId);
        $this->assertSame('eng-GB', $result->languageCode);
        $this->assertNull($result->reason);
    }

    public function testUriPrefixSiteAccess(): void
    {
        $result = ($this->createMatcher())('https://multi.example.com/fr/actualites');

        $this->assertTrue($result->isMatched());
        $this->assertSame('multi_fr', $result->siteaccess);
        $this->assertSame(1200, $result->contentId);
        $this->assertSame('fre-FR', $result->languageCode);
    }

    public function testPortSiteAccessWithRepositoryRoot(): void
    {
        $result = ($this->createMatcher())('http://anything.test:8080/news/article-1');

        $this->assertTrue($result->isMatched());
        $this->assertSame('preview', $result->siteaccess);
        $this->assertSame(1300, $result->contentId);
    }

    public function testUnknownHost(): void
    {
        $result = ($this->createMatcher())('https://unknown.example.org/news/article-1');

        $this->assertSame(BulkEditRow::STATUS_INVALID, $result->status);
        $this->assertSame(UrlMatchResult::REASON_UNKNOWN_HOST, $result->reason);
        $this->assertSame(['%host%' => 'unknown.example.org'], $result->reasonParameters);
        $this->assertNull($result->siteaccess);
        $this->assertNull($result->contentId);
    }

    public function testUnknownHostInCompoundHostMatcher(): void
    {
        $matchConfig = [
            '\Ibexa\Core\MVC\Symfony\SiteAccess\Matcher\Compound\LogicalAnd' => [
                ['matchers' => ['Map\URI' => ['fr' => true], 'HostElement' => 1], 'match' => 'multi_fr'],
            ],
            'URIElement' => 1,
        ];
        $result = ($this->createMatcher($matchConfig))('https://unknown.example.org/news/article-1');

        $this->assertSame(UrlMatchResult::REASON_UNKNOWN_HOST, $result->reason);
    }

    /**
     * Stock Ibexa setup (`URIElement: 1`, default siteaccess serving the URLs without prefix): the host does not
     * select the site, so URLs that match no URI prefix resolve under the default siteaccess.
     */
    public function testDefaultSiteAccessWhenMatchingIgnoresTheHost(): void
    {
        $matcher = $this->createMatcher(['URIElement' => 1, 'Map\Port' => ['8080' => 'preview']]);

        $result = $matcher('https://www.example.com/news/article-1');
        $this->assertTrue($result->isMatched());
        $this->assertSame('site', $result->siteaccess);
        $this->assertSame(1100, $result->contentId);

        $prefixed = $matcher('https://www.example.com/multi_fr/actualites');
        $this->assertTrue($prefixed->isMatched());
        $this->assertSame('multi_fr', $prefixed->siteaccess);
        $this->assertSame(1200, $prefixed->contentId);
    }

    #[DataProvider('relativeUrlProvider')]
    public function testRelativeUrlIsInvalid(string $url): void
    {
        $result = ($this->createMatcher())($url);

        $this->assertSame(BulkEditRow::STATUS_INVALID, $result->status);
        $this->assertSame(UrlMatchResult::REASON_ABSOLUTE_URL_REQUIRED, $result->reason);
        $this->assertFalse($result->isMatched());
    }

    public static function relativeUrlProvider(): array
    {
        return [
            'path' => ['/news/article-1'],
            'no scheme' => ['site.example.com/news/article-1'],
            'protocol relative' => ['//site.example.com/news/article-1'],
            'other scheme' => ['ftp://site.example.com/news/article-1'],
            'empty' => [''],
            'garbage' => ['http:///'],
        ];
    }

    public function testNoAlias(): void
    {
        $result = ($this->createMatcher())('https://site.example.com/does/not/exist');

        $this->assertSame(BulkEditRow::STATUS_UNMATCHED, $result->status);
        $this->assertSame(UrlMatchResult::REASON_CONTENT_NOT_FOUND, $result->reason);
        $this->assertSame('site', $result->siteaccess);
        $this->assertNull($result->contentId);
    }

    public function testAliasNotLocation(): void
    {
        $result = ($this->createMatcher())('https://site.example.com/some-module');

        $this->assertSame(BulkEditRow::STATUS_UNMATCHED, $result->status);
        $this->assertSame(UrlMatchResult::REASON_CONTENT_NOT_FOUND, $result->reason);
    }

    #[DataProvider('normalisationProvider')]
    public function testNormalisation(string $url): void
    {
        $result = ($this->createMatcher())($url);

        $this->assertTrue($result->isMatched());
        $this->assertSame(1100, $result->contentId);
        $this->assertSame('site', $result->siteaccess);
    }

    public static function normalisationProvider(): array
    {
        return [
            'trailing slash' => ['https://site.example.com/news/article-1/'],
            'query' => ['https://site.example.com/news/article-1?utm_source=x&a=b'],
            'fragment' => ['https://site.example.com/news/article-1#top'],
            'all + case + spaces' => ['  HTTPS://Site.Example.COM/news/article-1/?q=1#frag  '],
            'http scheme' => ['http://site.example.com/news/article-1'],
            'explicit default port' => ['https://site.example.com:443/news/article-1'],
        ];
    }

    public function testSchemeIsIgnored(): void
    {
        $matcher = $this->createMatcher();
        $https = $matcher('https://site.example.com/news/article-1');
        $http = $matcher('http://site.example.com/news/article-1');

        $this->assertSame($https->siteaccess, $http->siteaccess);
        $this->assertSame($https->contentId, $http->contentId);
        $this->assertSame($https->languageCode, $http->languageCode);
    }

    public function testLanguageNotInSiteAccess(): void
    {
        $matcher = $this->createMatcher();

        $result = $matcher('https://multi.example.com/fr/only-german');
        $this->assertSame(BulkEditRow::STATUS_UNMATCHED, $result->status);

        $alwaysAvailable = $matcher('https://multi.example.com/fr/always');
        $this->assertTrue($alwaysAvailable->isMatched());
        $this->assertSame('ger-DE', $alwaysAvailable->languageCode);
    }

    public function testExcludedUriPrefixSkipsRootPath(): void
    {
        $result = ($this->createMatcher())('https://site.example.com/media/images/logo');

        $this->assertTrue($result->isMatched());
    }

    public function testRootAliasPathIsCachedPerSiteAccessAndLanguageContextRestored(): void
    {
        $matcher = $this->createMatcher();
        $matcher('https://site.example.com/news/article-1');
        $matcher('https://site.example.com/does/not/exist');
        $matcher('http://site.example.com/news/article-1/');
        $this->assertSame(1, $this->reverseLookups);

        $matcher('https://multi.example.com/fr/actualites');
        $this->assertSame(2, $this->reverseLookups);

        $this->assertNotContains(false, $this->showAllDuringLookup);
        $this->assertFalse($this->showAllTranslations);
    }

    /**
     * @param array<mixed>|null $matchConfig siteaccess match configuration (null: host based multi-site setup)
     */
    private function createMatcher(?array $matchConfig = null): UrlMatcher
    {
        $matchConfig ??= [
            'Map\Host' => ['site.example.com' => 'site'],
            'Compound\LogicalAnd' => [
                [
                    'matchers' => [
                        'Map\Host' => ['multi.example.com' => true],
                        'Map\URI' => ['fr' => true],
                    ],
                    'match' => 'multi_fr',
                ],
            ],
            'Map\Port' => ['8080' => 'preview'],
        ];
        $router = new Router(
            new MatcherBuilder(),
            new NullLogger(),
            'site',
            $matchConfig,
            new StaticSiteAccessProvider(array_keys(self::SITEACCESSES))
        );

        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('getParameter')->willReturnCallback(
            static function (string $name, ?string $namespace, ?string $scope) {
                [$rootLocationId, , $languages, $excluded] = self::SITEACCESSES[$scope];

                return match ($name) {
                    'content.tree_root.location_id' => $rootLocationId,
                    'content.tree_root.excluded_uri_prefixes' => $excluded,
                    'languages' => $languages,
                };
            }
        );

        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(
            static fn (callable $callback) => $callback($repository)
        );

        $locationService = $this->createStub(LocationService::class);
        $locationService->method('loadLocation')->willReturnCallback(
            static fn (int $id) => new Location(['id' => $id, 'contentInfo' => new ContentInfo(['id' => 1000 + $id])])
        );

        $urlAliasService = $this->createStub(URLAliasService::class);
        $urlAliasService->method('reverseLookup')->willReturnCallback(
            function (Location $location): URLAlias {
                ++$this->reverseLookups;
                foreach (self::SITEACCESSES as [$rootLocationId, $rootPath]) {
                    if ($rootLocationId === $location->id) {
                        return new URLAlias(['path' => $rootPath]);
                    }
                }
                throw new NotFoundException('URLAlias', $location->id);
            }
        );
        $urlAliasService->method('lookup')->willReturnCallback(
            function (string $url): URLAlias {
                $this->showAllDuringLookup[] = $this->showAllTranslations;
                if (!isset(self::ALIASES[$url])) {
                    throw new NotFoundException('URLAlias', $url);
                }
                [$type, $destination, $languageCodes, $alwaysAvailable] = self::ALIASES[$url];

                return new URLAlias(
                    [
                        'type' => $type,
                        'destination' => $destination,
                        'path' => $url,
                        'languageCodes' => $languageCodes,
                        'alwaysAvailable' => $alwaysAvailable,
                    ]
                );
            }
        );

        $languageResolver = $this->createStub(LanguageResolver::class);
        $languageResolver->method('getShowAllTranslations')->willReturnCallback(
            fn (): bool => $this->showAllTranslations
        );
        $languageResolver->method('setShowAllTranslations')->willReturnCallback(
            function (bool $value): void {
                $this->showAllTranslations = $value;
            }
        );

        return new UrlMatcher(
            $router,
            $configResolver,
            $repository,
            $locationService,
            $urlAliasService,
            $languageResolver,
            $matchConfig
        );
    }
}
