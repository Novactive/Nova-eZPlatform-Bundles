<?php

/**
 * NovaeZSEOBundle UrlMatcher.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\Url;

use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\LanguageResolver;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\URLAliasService;
use Ibexa\Contracts\Core\Repository\Values\Content\URLAlias;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Exception\InvalidSiteAccessException;
use Ibexa\Core\MVC\Symfony\Routing\SimplifiedRequest;
use Ibexa\Core\MVC\Symfony\SiteAccess;
use Ibexa\Core\MVC\Symfony\SiteAccess\Router;
use Ibexa\Core\MVC\Symfony\SiteAccess\URILexer;

/**
 * Resolves an absolute public URL to a (siteaccess, content, language), without any request context.
 *
 * The host (and port / URI prefix) selects the siteaccess through the Ibexa siteaccess router, the tree root of
 * that siteaccess is read with an explicit config scope, and the internal alias path is rebuilt as
 * rootAliasPath + path (like Ibexa's UrlAliasRouter) before URLAliasService::lookup().
 * Never uses RequestStack nor the current siteaccess (safe in a Messenger worker).
 */
class UrlMatcher
{
    private const DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /**
     * Root alias path (without trailing slash, '' for the repository root) indexed by siteaccess name.
     *
     * @var array<string, string>
     */
    private array $rootAliasPaths = [];

    /**
     * @param array<mixed> $siteAccessMatchConfig value of the `ibexa.site_access.match_config` container parameter
     */
    public function __construct(
        private readonly Router $siteAccessRouter,
        private readonly ConfigResolverInterface $configResolver,
        private readonly Repository $repository,
        private readonly LocationService $locationService,
        private readonly URLAliasService $urlAliasService,
        private readonly LanguageResolver $languageResolver,
        private readonly array $siteAccessMatchConfig = []
    ) {
    }

    public function __invoke(string $url): UrlMatchResult
    {
        $parts = $this->parseAbsoluteUrl($url);
        if (null === $parts) {
            return UrlMatchResult::invalid(UrlMatchResult::REASON_ABSOLUTE_URL_REQUIRED);
        }

        $siteAccess = $this->matchSiteAccess($parts);
        if (null === $siteAccess) {
            return UrlMatchResult::invalid(UrlMatchResult::REASON_UNKNOWN_HOST, ['%host%' => $parts['host']]);
        }

        $siteAccessName = $siteAccess->name;
        $languages = $this->getSiteAccessLanguages($siteAccessName);
        $semanticPath = rawurldecode($parts['path']);
        if ($siteAccess->matcher instanceof URILexer) {
            $semanticPath = (string) $siteAccess->matcher->analyseURI($semanticPath);
        }

        $alias = $this->lookupAlias($siteAccessName, $semanticPath, $languages);
        if (null === $alias || URLAlias::LOCATION !== $alias->type) {
            return $this->notFound($siteAccessName);
        }

        $languageCode = $this->pickLanguage($alias, $languages);
        $contentId = null === $languageCode ? null : $this->loadContentId((int) $alias->destination);
        if (null === $contentId) {
            return $this->notFound($siteAccessName);
        }

        return UrlMatchResult::matched($siteAccessName, $contentId, $languageCode);
    }

    /**
     * @return array{scheme: string, host: string, port: int|null, path: string}|null null when not absolute
     */
    private function parseAbsoluteUrl(string $url): ?array
    {
        $parts = parse_url(trim($url));
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || '' === $parts['host']) {
            return null;
        }
        $scheme = strtolower($parts['scheme']);
        if (!isset(self::DEFAULT_PORTS[$scheme])) {
            return null;
        }

        return [
            'scheme' => $scheme,
            'host' => strtolower($parts['host']),
            'port' => $parts['port'] ?? null,
            // query and fragment are dropped, trailing slashes are not significant
            'path' => rtrim($parts['path'] ?? '', '/'),
        ];
    }

    /**
     * Matches the siteaccess on a clone of the router, so the shared router state is never touched.
     * The router falls back to the default siteaccess (no matcher) when nothing matches. When the siteaccess
     * matching depends on the host (Map\\Host, HostElement, custom matchers...), that fallback is an unknown host.
     * When it does not (e.g. the stock `URIElement: 1` setup, where the default siteaccess serves the URLs without
     * prefix), the host cannot select a site and the default siteaccess is used, like Ibexa does.
     *
     * @param array{scheme: string, host: string, port: int|null, path: string} $parts
     */
    private function matchSiteAccess(array $parts): ?SiteAccess
    {
        $port = $parts['port'] ?? self::DEFAULT_PORTS[$parts['scheme']];
        $request = SimplifiedRequest::fromUrl(
            $parts['scheme'].'://'.$parts['host'].':'.$port.('' === $parts['path'] ? '/' : $parts['path'])
        );

        $router = clone $this->siteAccessRouter;
        $router->setSiteAccess(null);
        try {
            $siteAccess = $router->match($request);
        } catch (InvalidSiteAccessException) {
            return null;
        }

        if (null === $siteAccess->matcher || SiteAccess::DEFAULT_MATCHING_TYPE === $siteAccess->matchingType) {
            return $this->dependsOnHost($this->siteAccessMatchConfig) ? null : $siteAccess;
        }

        return $siteAccess;
    }

    /**
     * @param array<mixed> $matchConfig siteaccess match configuration (or the matchers of a compound rule)
     */
    private function dependsOnHost(array $matchConfig): bool
    {
        foreach ($matchConfig as $matcher => $config) {
            $matcher = str_replace(
                'Ibexa\\Core\\MVC\\Symfony\\SiteAccess\\Matcher\\',
                '',
                ltrim((string) $matcher, '\\')
            );
            if (str_starts_with($matcher, 'Compound\\')) {
                foreach ((array) $config as $rule) {
                    if (\is_array($rule) && $this->dependsOnHost((array) ($rule['matchers'] ?? []))) {
                        return true;
                    }
                }
                continue;
            }
            // Matchers that never look at the host (short names, as used in `siteaccess.match`).
            if (!\in_array($matcher, ['URIElement', 'URIText', 'Map\\URI', 'Map\\Port'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return string[]
     */
    private function getSiteAccessLanguages(string $siteAccessName): array
    {
        return array_values((array) $this->configResolver->getParameter('languages', null, $siteAccessName));
    }

    /**
     * @param string[] $languages
     */
    private function lookupAlias(string $siteAccessName, string $semanticPath, array $languages): ?URLAlias
    {
        $semanticPath = '/'.ltrim($semanticPath, '/');
        $rootAliasPath = $this->isUriPrefixExcluded($siteAccessName, $semanticPath)
            ? '' : $this->getRootAliasPath($siteAccessName, $languages);
        $path = rtrim($rootAliasPath.$semanticPath, '/');

        // The lookup filters on the languages of the *current* context (default siteaccess in a worker):
        // show all translations during the lookup, the siteaccess languages are applied by pickLanguage().
        $showAllTranslations = $this->languageResolver->getShowAllTranslations();
        $this->languageResolver->setShowAllTranslations(true);
        try {
            return $this->urlAliasService->lookup('' === $path ? '/' : $path);
        } catch (NotFoundException|InvalidArgumentException) {
            return null;
        } finally {
            $this->languageResolver->setShowAllTranslations($showAllTranslations);
        }
    }

    private function isUriPrefixExcluded(string $siteAccessName, string $semanticPath): bool
    {
        $prefixes = (array) $this->configResolver->getParameter(
            'content.tree_root.excluded_uri_prefixes',
            null,
            $siteAccessName
        );
        foreach ($prefixes as $prefix) {
            if (0 === mb_stripos($semanticPath, '/'.ltrim((string) $prefix, '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Alias path of the siteaccess tree root (cached per siteaccess), loaded regardless of user permissions
     * like Ibexa's UrlAliasGenerator does.
     *
     * @param string[] $languages
     */
    private function getRootAliasPath(string $siteAccessName, array $languages): string
    {
        if (!isset($this->rootAliasPaths[$siteAccessName])) {
            $rootLocationId = (int) $this->configResolver->getParameter(
                'content.tree_root.location_id',
                null,
                $siteAccessName
            );
            $this->rootAliasPaths[$siteAccessName] = $this->repository->sudo(
                function () use ($rootLocationId, $languages): string {
                    try {
                        $rootLocation = $this->locationService->loadLocation($rootLocationId, $languages);
                        $alias = $this->urlAliasService->reverseLookup($rootLocation, null, false, $languages);
                    } catch (NotFoundException) {
                        return '';
                    }

                    return rtrim($alias->path, '/');
                }
            );
        }

        return $this->rootAliasPaths[$siteAccessName];
    }

    /**
     * First siteaccess language (in priority order) the alias is valid for.
     * Falls back to the alias' own first language when the alias is always available.
     *
     * @param string[] $languages
     */
    private function pickLanguage(URLAlias $alias, array $languages): ?string
    {
        $aliasLanguages = (array) $alias->languageCodes;
        foreach ($languages as $languageCode) {
            if (\in_array($languageCode, $aliasLanguages, true)) {
                return $languageCode;
            }
        }

        if ($alias->alwaysAvailable && [] !== $aliasLanguages) {
            return reset($aliasLanguages);
        }

        return null;
    }

    private function loadContentId(int $locationId): ?int
    {
        try {
            return (int) $this->repository->sudo(
                fn (): int => $this->locationService->loadLocation($locationId)->getContentId()
            );
        } catch (NotFoundException|UnauthorizedException) {
            return null;
        }
    }

    private function notFound(string $siteAccessName): UrlMatchResult
    {
        return UrlMatchResult::unmatched(UrlMatchResult::REASON_CONTENT_NOT_FOUND, [], $siteAccessName);
    }
}
