<?php

namespace App\Shared\Cache;

use App\Article\Entity\Article;
use App\Synthesis\Entity\Synthesis;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\HttpCache\Store;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Invalidation ciblée du cache HTTP plein-page (§7.2b du document de design) : appelée aux points
 * réels de publication (ingestion, crawl de repli, génération/validation de synthèse — voir leurs
 * docblocks respectifs) pour purger exactement les URLs concernées, plutôt que de s'en remettre au
 * seul TTL de secours (`PublicPageCacheSubscriber`). Le store visé est celui du kernel `HttpCache`
 * (`public/index.php`, activé en production uniquement) : purger en dev/test est inoffensif (le
 * store est simplement vide, `purge()` ne fait rien) mais jamais actif puisque rien n'y écrit.
 */
final class PublicationCacheInvalidator
{
    private const LOCALES = ['fr', 'en'];

    private readonly Store $store;

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire(service: 'cache.page_data')] private readonly TagAwareCacheInterface $pageDataCache,
        #[Autowire('%kernel.cache_dir%')] string $cacheDir,
    ) {
        $this->store = new Store($cacheDir.'/http_cache');
    }

    /**
     * Un article publié peut apparaître sur l'accueil et sur la page de chacun de ses pays, mais
     * aussi dans les suggestions de recherche mises en cache (`SearchController::suggest()`,
     * §7.2c) — d'où l'invalidation du tag `articles` en plus de la purge plein-page.
     */
    public function invalidateArticle(Article $article): void
    {
        $this->purgeRoute('app_home');
        foreach ($article->getCountries() as $country) {
            $this->purgeRoute('app_country_show', ['code' => $country->getCode()]);
        }
        $this->pageDataCache->invalidateTags(['articles']);
    }

    /**
     * Une synthèse publiée apparaît sur l'accueil (carrousel "la semaine dernière"), l'annuaire des
     * synthèses, sa propre page, et — si elle est rattachée à un pays plutôt qu'à une région de
     * repli (voir `Synthesis::isRegional()`) — la page de ce pays.
     */
    public function invalidateSynthesis(Synthesis $synthesis): void
    {
        $this->purgeRoute('app_home');
        $this->purgeRoute('app_synthesis_index');
        $this->purgeRoute('app_synthesis_show', [
            'scope' => $synthesis->getUrlScope(),
            'semaine' => $synthesis->getWeekStart()->format('Y-m-d'),
        ]);
        if (null !== $synthesis->getCountry()) {
            $this->purgeRoute('app_country_show', ['code' => $synthesis->getCountry()->getCode()]);
        }
    }

    /** @param array<string, string> $params */
    private function purgeRoute(string $route, array $params = []): void
    {
        foreach (self::LOCALES as $locale) {
            $url = $this->urlGenerator->generate($route, $params + ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL);
            $this->store->purge($url);
        }
    }
}
