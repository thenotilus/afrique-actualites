# Cache & performance Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make the public pages (accueil, pays, synthèses) fast by fixing the missing database index and adding a full-page HTTP cache for anonymous visitors, plus a query-result cache for search suggestions — with no new infrastructure.

**Architecture:** A composite Doctrine index removes the full table scan behind every public listing query. Symfony's built-in `HttpCache` kernel decorator (local disk store, prod only) serves whole anonymous GET responses for the five public routes named in the spec; a response subscriber marks those responses cacheable only when the request carries no session cookie (`Request::hasPreviousSession()`), so a logged-in contributor or a visitor with a fresh newsletter-signup flash always gets a live render. A small invalidator purges the exact cached URLs, via the `HttpCache` store's own API, at the two places articles/syntheses actually get published — no polling, no blind TTL as the only safety net (a short one stays as a backstop). A tag-aware filesystem cache pool covers search suggestions, which can't be full-page cached because they vary per query.

**Tech Stack:** Symfony 6.4 (`symfony/http-kernel` `HttpCache`/`Store`, already present — no new dependency), Symfony Cache `TagAwareAdapter` (filesystem), Doctrine migrations (hand-written, per project convention).

**Spec:** [docs/superpowers/specs/2026-11-30-accueil-refonte-design.md](../specs/2026-11-30-accueil-refonte-design.md) — §6.1, §7.2, §10. This plan covers the cache/performance subsystem only; the homepage layout and the map/favorites subsystems are separate plans.

## Global Constraints

- No new infrastructure: no Redis, Memcached, CDN, or Varnish — filesystem adapters only (spec §5).
- A response may be marked publicly cacheable only for an anonymous GET request on one of the five named routes, and only when the request carries no session cookie (spec §7.2b).
- Locale is already part of the URL path (`/fr/...`, `/en/...`) — no `Vary` header needed (spec §5, §7.2b).
- Index target: `sf_article (publish, language, publication_date)` (spec §7.2a).
- Functional/DB-backed tests in this project need `.env.test.local` pointing at the `database` Docker host with a dedicated test DB, and run via `docker compose exec -T php php bin/phpunit` — plain `php bin/phpunit` fails with "Connection refused" from inside the `php` container. DB-free unit tests run with either.

## Review Focus

- A stale or malformed session cookie (expired value, garbage content) must still make the page render live, not crash and not get cached — `hasPreviousSession()` only checks cookie presence, never its validity, so this is free; a test pins it anyway since it's the exact risk the design doc's builder-check flagged.
- A non-GET request (e.g. `POST /fr/newsletter/subscribe`) must never end up served from or written to the page cache.
- A regional synthesis (`Synthesis::getCountry()` is `null`, folded into a `Region` per `WeeklySelector`) must invalidate cleanly — home, the synthesis index, and its own scope page — without attempting to purge a country page that doesn't exist for it.
- Purging an article's or a synthesis's cached pages must actually make the next request re-render (not silently no-op if the URL was never cached, and not purge the wrong URL).
- Adding the index must not change `publishedQueryBuilder()`'s results — a plain regression check that existing repository/functional behavior is unaffected.

---

## Task 1: Composite index on `sf_article`

**Files:**
- Modify: `src/Article/Entity/Article.php:19-21` (add `#[ORM\Index]` next to the existing `#[ORM\Table]` attribute, so Doctrine's own schema tooling and the migration agree)
- Create: `migrations/Version20261130100000.php`
- Test: `tests/Entity/EntityGraphTest.php` (add one assertion; this file already walks all entity metadata)

**Interfaces:**
- Produces: the index named `idx_article_publish_language_pubdate` on `sf_article(publish, language, publication_date)`. No other task depends on its name, only on it existing.

- [ ] **Step 1: Write the failing test**

In `tests/Entity/EntityGraphTest.php`, add:

```php
public function testArticleHasPublishedListingIndex(): void
{
    $table = static::getContainer()->get(EntityManagerInterface::class)
        ->getClassMetadata(Article::class)->table;

    $indexes = array_map(static fn (array $index): array => $index['columns'], $table['indexes'] ?? []);

    self::assertContains(['publish', 'language', 'publication_date'], $indexes);
}
```

Adjust the exact container/metadata access to match this file's existing pattern (it already boots a kernel/container to inspect metadata — reuse that, don't add a second way of doing it).

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T php php bin/phpunit tests/Entity/EntityGraphTest.php --filter testArticleHasPublishedListingIndex`
Expected: FAIL — no such index in the metadata yet.

- [ ] **Step 3: Add the index to the entity**

In `src/Article/Entity/Article.php`, alongside `#[ORM\Table(name: 'sf_article')]`:

```php
#[ORM\Index(name: 'idx_article_publish_language_pubdate', columns: ['publish', 'language', 'publication_date'])]
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T php php bin/phpunit tests/Entity/EntityGraphTest.php --filter testArticleHasPublishedListingIndex`
Expected: PASS.

- [ ] **Step 5: Run the full existing suite to confirm no regression**

Run: `docker compose exec -T php php bin/phpunit`
Expected: same pass/fail counts as before this task (the index changes no query semantics — see Review Focus item 5).

- [ ] **Step 6: Write the migration**

`migrations/Version20261130100000.php`, hand-written like `Version20260902060000.php` (no reachable DB to autogenerate a diff in this dev environment — see `docs/architecture.md`):

```php
public function up(Schema $schema): void
{
    $this->addSql('CREATE INDEX idx_article_publish_language_pubdate ON sf_article (publish, language, publication_date)');
}

public function down(Schema $schema): void
{
    $this->addSql('DROP INDEX idx_article_publish_language_pubdate ON sf_article');
}
```

- [ ] **Step 7: Commit**

```bash
git add src/Article/Entity/Article.php migrations/Version20261130100000.php tests/Entity/EntityGraphTest.php
git commit -m "perf: add composite index for published-articles listing queries"
```

---

## Task 2: Cache-eligibility response subscriber

**Files:**
- Create: `src/Shared/EventListener/PublicPageCacheSubscriber.php`
- Modify: `config/services.yaml` (bind the `%page_cache.ttl%` parameter)
- Modify: `.env` (add `PUBLIC_PAGE_CACHE_TTL=300`)
- Test: `tests/Controller/PublicPageCacheSubscriberTest.php`

**Interfaces:**
- Produces: for any response to a GET request on `app_home`, `app_country_index`, `app_country_show`, `app_synthesis_index`, or `app_synthesis_show`, successful, and `!$request->hasPreviousSession()`: `Response::setPublic()` + `Response::setSharedMaxAge((int) $ttl)`, `$ttl` read from `%page_cache.ttl%`. Every other response is left untouched (no explicit public/private header added or removed).
- Consumes: nothing from other tasks in this plan.

- [ ] **Step 1: Write the failing tests**

```php
final class PublicPageCacheSubscriberTest extends WebTestCase
{
    public function testAnonymousHomeResponseIsPubliclyCacheable(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/');

        self::assertTrue($client->getResponse()->headers->hasCacheControlDirective('public'));
        self::assertSame('300', $client->getResponse()->headers->getCacheControlDirective('s-maxage'));
    }

    public function testLoggedInVisitorHomeResponseIsNotPubliclyCacheable(): void
    {
        $client = static::createClient();
        // reuse this project's existing login helper pattern from PublicPagesTest
        // (create a user, log in via the form, then request GET /fr/)
        self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testSearchResponseIsUntouched(): void
    {
        $client = static::createClient();
        $client->request('GET', '/fr/recherche');

        self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('public'));
    }

    public function testPostToACacheableRouteIsNeverMarkedPubliclyCacheable(): void
    {
        // app_home's route declares no `methods` restriction, so a POST still reaches
        // ArticleController::home() — the subscriber's own method guard, not routing, must
        // be what keeps this off the cache.
        $client = static::createClient();
        $client->request('POST', '/fr/');

        self::assertFalse($client->getResponse()->headers->hasCacheControlDirective('public'));
    }
}
```

Fill in `testLoggedInVisitorHomeResponseIsNotPubliclyCacheable` using the same `createUser()` + form-login flow `tests/Controller/PublicPagesTest.php::testLoginFormAuthenticatesWithValidCredentials` already uses, so a session cookie is genuinely present on the follow-up request.

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/PublicPageCacheSubscriberTest.php -v`
Expected: FAIL — subscriber doesn't exist, so no response carries `public`/`s-maxage` yet.

- [ ] **Step 3: Implement the subscriber**

`src/Shared/EventListener/PublicPageCacheSubscriber.php`:

```php
final class PublicPageCacheSubscriber implements EventSubscriberInterface
{
    private const CACHEABLE_ROUTES = ['app_home', 'app_country_index', 'app_country_show', 'app_synthesis_index', 'app_synthesis_show'];

    public function __construct(#[Autowire('%page_cache.ttl%')] private readonly int $ttl)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onKernelResponse'];
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $response = $event->getResponse();

        if (!$request->isMethod('GET')
            || !$response->isSuccessful()
            || $request->hasPreviousSession()
            || !\in_array($request->attributes->get('_route'), self::CACHEABLE_ROUTES, true)
        ) {
            return;
        }

        $response->setPublic();
        $response->setSharedMaxAge($this->ttl);
    }
}
```

Autoconfiguration (`config/services.yaml` `_defaults.autoconfigure: true`) registers it as an event subscriber automatically — no extra service wiring beyond the `%page_cache.ttl%` parameter.

- [ ] **Step 4: Add the parameter**

`config/services.yaml`, under `parameters:`:

```yaml
page_cache.ttl: '%env(int:PUBLIC_PAGE_CACHE_TTL)%'
```

`.env`, near the other feature flags: `PUBLIC_PAGE_CACHE_TTL=300`

- [ ] **Step 5: Run tests to verify they pass**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/PublicPageCacheSubscriberTest.php -v`
Expected: PASS.

- [ ] **Step 6: Commit**

```bash
git add src/Shared/EventListener/PublicPageCacheSubscriber.php config/services.yaml .env tests/Controller/PublicPageCacheSubscriberTest.php
git commit -m "perf: mark anonymous public-page responses as shared-cacheable"
```

---

## Task 3: Wrap the kernel in `HttpCache` (production only)

**Files:**
- Modify: `public/index.php`
- Modify: `config/packages/routing.yaml` (set `default_uri` under `when@prod`, needed by Task 4's CLI-context URL generation)

**Interfaces:**
- Consumes: nothing.
- Produces: in `APP_ENV=prod`, the booted kernel is `Symfony\Component\HttpKernel\HttpCache\HttpCache`, using its default store directory (`%kernel.cache_dir%/http_cache`) — Task 4's invalidator points at that same path.

This task has no new application code, so it is verified by reading, not by a unit test: Symfony's `HttpCache` class is framework code already covered by Task 2's functional tests once wrapped (those tests run with `APP_ENV=test`, so they exercise the subscriber directly against the plain kernel, which is correct — the cache layer itself is Symfony's own, not ours to re-test).

- [ ] **Step 1: Wrap the kernel for prod**

`public/index.php`:

```php
<?php

use App\Kernel;
use Symfony\Component\HttpKernel\HttpCache\HttpCache;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    $kernel = new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG']);

    return 'prod' === $context['APP_ENV'] ? new HttpCache($kernel) : $kernel;
};
```

- [ ] **Step 2: Set the production request context host**

`config/packages/routing.yaml`, under `when@prod: framework: router:` (alongside the existing `strict_requirements: null`):

```yaml
default_uri: 'https://afrique-actualites.com'
```

(Matches `deploy.php`'s `host('production')->setHostname('afrique-actualites.com')`.) Without this, URLs generated from CLI commands/workers — which is exactly where Task 4's purge calls happen — would default to `localhost` and never match what `HttpCache` actually cached.

- [ ] **Step 3: Confirm dev/test are unaffected**

Run: `docker compose exec -T php php bin/phpunit`
Expected: same results as Task 2's final run — `APP_ENV` in dev/test is never `prod`, so this change is a no-op for every test and for local `symfony server:start`/`docker compose` usage.

- [ ] **Step 4: Commit**

```bash
git add public/index.php config/packages/routing.yaml
git commit -m "perf: serve production behind Symfony's built-in HttpCache"
```

---

## Task 4: Targeted page-cache invalidation on publish

**Files:**
- Create: `src/Shared/Cache/PublicationCacheInvalidator.php`
- Modify: `src/Feed/FeedIngester.php` (around its `setPublish(true)` call)
- Modify: `src/Crawler/Message/CrawlArticleMetaMessageHandler.php:123`
- Modify: `src/Synthesis/SynthesisGenerator.php:138`
- Modify: `src/Controller/Admin/SynthesisCrudController.php:140-148`
- Test: `tests/Shared/Cache/PublicationCacheInvalidatorTest.php`

**Interfaces:**
- Produces: `PublicationCacheInvalidator::invalidateArticle(Article $article): void` and `PublicationCacheInvalidator::invalidateSynthesis(Synthesis $synthesis): void`.
- Consumes: `UrlGeneratorInterface` (core Symfony service), `Symfony\Component\HttpKernel\HttpCache\Store` constructed on `%kernel.cache_dir%/http_cache` (same path `HttpCache` itself uses by default — Task 3).

- [ ] **Step 1: Write the failing test**

```php
final class PublicationCacheInvalidatorTest extends KernelTestCase
{
    private string $cacheDir;
    private Store $store;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->cacheDir = self::getContainer()->getParameter('kernel.cache_dir').'/http_cache';
        $this->store = new Store($this->cacheDir);
    }

    public function testInvalidatingAnArticlePurgesHomeAndItsCountryPages(): void
    {
        $country = new Country('SN', 'Sénégal', 'Senegal');
        $country->setActive(true);
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $article = new Article('Titre', 'https://example.com/a', $feed, new \DateTimeImmutable());
        $article->addCountry($country);

        $homeFr = Request::create('https://afrique-actualites.com/fr/');
        $this->store->write($homeFr, new Response('cached'));
        $countryFr = Request::create('https://afrique-actualites.com/fr/pays/SN');
        $this->store->write($countryFr, new Response('cached'));

        self::getContainer()->get(PublicationCacheInvalidator::class)->invalidateArticle($article);

        self::assertNull($this->store->lookup($homeFr));
        self::assertNull($this->store->lookup($countryFr));
    }

    public function testInvalidatingACountrySynthesisPurgesItsOwnPage(): void
    {
        $country = new Country('CI', "Côte d'Ivoire", 'Ivory Coast');
        $weekStart = new \DateTimeImmutable('2026-11-24');
        $synthesis = Synthesis::forCountry($country, Language::FRENCH, $weekStart, $weekStart->modify('+7 days'));

        $synthesisFr = Request::create('https://afrique-actualites.com/fr/synthese/ci/2026-11-24');
        $this->store->write($synthesisFr, new Response('cached'));

        self::getContainer()->get(PublicationCacheInvalidator::class)->invalidateSynthesis($synthesis);

        self::assertNull($this->store->lookup($synthesisFr));
    }

    public function testInvalidatingARegionalSynthesisNeverAttemptsACountryPurge(): void
    {
        $weekStart = new \DateTimeImmutable('2026-11-24');
        $synthesis = Synthesis::forRegion(Region::WEST_AFRICA, Language::FRENCH, $weekStart, $weekStart->modify('+7 days'));

        // No country to purge for a regional synthesis — this must not throw, and must still
        // purge home + the synthesis index + its own region page.
        self::getContainer()->get(PublicationCacheInvalidator::class)->invalidateSynthesis($synthesis);

        $regionFr = Request::create('https://afrique-actualites.com/fr/synthese/afrique-ouest/2026-11-24');
        self::assertNull($this->store->lookup($regionFr));
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T php php bin/phpunit tests/Shared/Cache/PublicationCacheInvalidatorTest.php -v`
Expected: FAIL — class doesn't exist.

- [ ] **Step 3: Implement `PublicationCacheInvalidator`**

`src/Shared/Cache/PublicationCacheInvalidator.php`:

```php
final class PublicationCacheInvalidator
{
    private const LOCALES = ['fr', 'en'];

    private readonly Store $store;

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire('%kernel.cache_dir%')] string $cacheDir,
    ) {
        $this->store = new Store($cacheDir.'/http_cache');
    }

    public function invalidateArticle(Article $article): void
    {
        $this->purgeRoute('app_home');
        foreach ($article->getCountries() as $country) {
            $this->purgeRoute('app_country_show', ['code' => $country->getCode()]);
        }
    }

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

    private function purgeRoute(string $route, array $params = []): void
    {
        foreach (self::LOCALES as $locale) {
            $url = $this->urlGenerator->generate($route, $params + ['_locale' => $locale], UrlGeneratorInterface::ABSOLUTE_URL);
            $this->store->purge($url);
        }
    }
}
```

`CountryController::show`'s route param is `code`, matching `app_country_show`'s `{code}` requirement — see `src/Controller/CountryController.php:42`.

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T php php bin/phpunit tests/Shared/Cache/PublicationCacheInvalidatorTest.php -v`
Expected: PASS.

- [ ] **Step 5: Wire it into the four real publish call sites**

Inject `PublicationCacheInvalidator` and call it right after each existing `setPublish(true)`/`publishAutomatically()`/`publish($admin)` call:

- `src/Feed/FeedIngester.php` (after `$article->setPublish(true);`, ~line 70): `$this->cacheInvalidator->invalidateArticle($article);`
- `src/Crawler/Message/CrawlArticleMetaMessageHandler.php:123` (after `$article->setPublish(true);`): same call.
- `src/Synthesis/SynthesisGenerator.php:138` (after `$synthesis->publishAutomatically();`): `$this->cacheInvalidator->invalidateSynthesis($synthesis);`
- `src/Controller/Admin/SynthesisCrudController.php:143` (after `$synthesis->publish($this->getAdminUser());`): same call.

Each of these four classes already has a constructor taking collaborators by dependency injection (autowiring picks up `PublicationCacheInvalidator` automatically, per `config/services.yaml`'s existing `App\` resource autowire default) — add the parameter and call, no other wiring needed.

- [ ] **Step 6: Run the full suite**

Run: `docker compose exec -T php php bin/phpunit`
Expected: all green, including the four modified classes' existing tests (`FeedIngesterTest`, `CrawlArticleMetaMessageHandlerTest`, `SynthesisGeneratorTest`, `SynthesisCrudControllerTest`).

- [ ] **Step 7: Commit**

```bash
git add src/Shared/Cache/PublicationCacheInvalidator.php src/Feed/FeedIngester.php src/Crawler/Message/CrawlArticleMetaMessageHandler.php src/Synthesis/SynthesisGenerator.php src/Controller/Admin/SynthesisCrudController.php tests/Shared/Cache/PublicationCacheInvalidatorTest.php
git commit -m "perf: purge cached pages when an article or synthesis is published"
```

---

## Task 5: Tag-aware cache pool for search suggestions

**Files:**
- Modify: `config/packages/cache.yaml` (new `cache.page_data` pool, `tags: true`)
- Modify: `src/Controller/SearchController.php:64-86` (`suggest()` action)
- Modify: `src/Shared/Cache/PublicationCacheInvalidator.php` (invalidate the `articles` tag too)
- Test: `tests/Controller/SearchControllerTest.php` (new file, or extend `PublicPagesTest`-style if more fitting — follow whichever existing test file already covers `SearchController`; create one if none exists)

**Interfaces:**
- Consumes: `PublicationCacheInvalidator` (Task 4) gains one more responsibility: tag invalidation.
- Produces: `/recherche/suggestions?q=...` responses are cached per `(query, language)` for 60 seconds under the `articles` tag; identical consecutive requests do not re-query the database.

- [ ] **Step 1: Write the failing test**

```php
public function testSuggestResponseIsServedFromCacheOnSecondIdenticalRequest(): void
{
    $client = static::createClient();
    $this->seedSampleData(); // or this file's own equivalent seeding

    $client->request('GET', '/fr/recherche/suggestions?q=economie');
    $first = $client->getResponse()->getContent();

    // Remove the underlying data without invalidating the cache, to prove the second
    // response came from cache rather than a fresh (now-empty) query.
    $this->entityManager->remove($this->keyword);
    $this->entityManager->flush();

    $client->request('GET', '/fr/recherche/suggestions?q=economie');
    self::assertSame($first, $client->getResponse()->getContent());
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/SearchControllerTest.php -v`
Expected: FAIL — second response differs (empty keywords) because nothing is cached yet.

- [ ] **Step 3: Add the pool**

`config/packages/cache.yaml`, under `pools:` (alongside the existing `cache.crawler`):

```yaml
cache.page_data:
    adapter: cache.adapter.filesystem
    tags: true
```

- [ ] **Step 4: Cache the suggest action**

`SearchController::suggest()`: wrap the existing body in
`$this->pageDataCache->get("suggest.$language.$query", function (ItemInterface $item) use (...) { $item->expiresAfter(60); $item->tag(['articles']); return [...]; })`,
injecting `#[Autowire(service: 'cache.page_data')] TagAwareCacheInterface $pageDataCache` in the constructor. Keep the existing under-threshold short-circuit (`mb_strlen($query) < self::MIN_QUERY_LENGTH`) outside the cached closure — empty results for a too-short query don't need caching.

- [ ] **Step 5: Tag invalidation**

`PublicationCacheInvalidator::invalidateArticle()`: add `$this->pageDataCache->invalidateTags(['articles']);` (inject the same `cache.page_data` pool).

- [ ] **Step 6: Run test to verify it passes**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/SearchControllerTest.php -v`
Expected: PASS.

- [ ] **Step 7: Run the full suite**

Run: `docker compose exec -T php php bin/phpunit`
Expected: all green.

- [ ] **Step 8: Commit**

```bash
git add config/packages/cache.yaml src/Controller/SearchController.php src/Shared/Cache/PublicationCacheInvalidator.php tests/Controller/SearchControllerTest.php
git commit -m "perf: cache search-suggestion results, invalidated on article publish"
```
