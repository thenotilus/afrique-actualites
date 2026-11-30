# Accueil : actualité du jour en continu Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Restructure the home page so the top of the page shows today's articles only (no pagination), with the existing "synthèses de la semaine" carousel repositioned right after it — older articles no longer appear on the home page at all.

**Architecture:** One new repository method bounds the home page's article query to the current calendar day, reusing the existing `betweenDates()` half-open-interval helper. `ArticleController::home()` drops its pagination wiring for that section. `home.html.twig` is reordered (today's articles, then the synthèses carousel, then the newsletter) and the generic paginated-list partial is replaced by a direct grid using the existing `article_card` macro, since a day's news has no "pages" to navigate.

**Tech Stack:** Symfony/Doctrine, Twig — no new dependency.

**Spec:** [docs/superpowers/specs/2026-11-30-accueil-refonte-design.md](../specs/2026-11-30-accueil-refonte-design.md) — §2 (hiérarchie), §7.1. The map/favorites enhancement of the synthèses block is a separate plan; this plan only repositions that existing block, it does not change it.

## Global Constraints

- "Actu du jour" = the current calendar day (midnight to midnight), not a rolling 24h window (spec §7.1, decision #1 of the brainstorming conversation).
- No pagination on the home page's article section (spec §2).
- The featured/sponsored article slot (`findLatestSponsored`) is unrelated to this change and must keep working exactly as today.
- This plan does not implement the fallback behavior for a day with very few articles — the spec leaves that to the developer (spec §8); this plan's concrete choice is: show whatever today has, however few, with an empty-state message if there are none. Widening to "today + yesterday" is explicitly out of scope here.

## Review Focus

- An article published at exactly `00:00:00` today must count as today's, not slip to "yesterday" through an off-by-one on the half-open interval.
- Zero articles published today (e.g. the feed pipeline is down) must render an empty state, not an error, and must not silently fall back to showing older articles.
- `GET /fr/?page=2` (a now-meaningless leftover query param) must still return 200 and show the same today's articles, not 500 or paginate.
- The featured/sponsored article must still appear even when it is not from today — the "today" filter must only touch the regular grid, never `findLatestSponsored()`.
- The reordered sections must actually appear in the new order in the rendered HTML (today's grid before the synthèses carousel), not just in the template source with no visible effect.

---

## Task 1: `ArticleRepository::publishedToday()`

**Files:**
- Modify: `src/Article/Repository/ArticleRepository.php`
- Test: `tests/Article/Repository/ArticleRepositoryTest.php` (new file)

**Interfaces:**
- Produces: `ArticleRepository::publishedToday(Language $language, int $limit = 16): array` (a `list<Article>`), published articles in that language with `publicationDate` within `[today 00:00:00, tomorrow 00:00:00)`, newest first.

- [ ] **Step 1: Write the failing tests**

```php
final class ArticleRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        parent::tearDown();
    }

    public function testPublishedTodayIncludesMidnightAndExcludesYesterdayAndTomorrow(): void
    {
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $this->entityManager->persist($feed);

        $today = new \DateTimeImmutable('today');
        $midnightToday = $this->makeArticle($feed, 'À minuit aujourd\'hui', $today);
        $yesterday = $this->makeArticle($feed, 'Hier', $today->modify('-1 second'));
        $tomorrow = $this->makeArticle($feed, 'Demain', $today->modify('+1 day'));
        foreach ([$midnightToday, $yesterday, $tomorrow] as $article) {
            $article->setPublish(true);
            $this->entityManager->persist($article);
        }
        $this->entityManager->flush();

        $repository = $this->entityManager->getRepository(Article::class);
        $titles = array_map(static fn (Article $a) => $a->getTitle(), $repository->publishedToday(Language::FRENCH));

        self::assertSame(["À minuit aujourd'hui"], $titles);
    }

    public function testPublishedTodayReturnsEmptyArrayWhenNothingPublishedToday(): void
    {
        $repository = $this->entityManager->getRepository(Article::class);

        self::assertSame([], $repository->publishedToday(Language::FRENCH));
    }

    private function makeArticle(Feed $feed, string $title, \DateTimeImmutable $publicationDate): Article
    {
        static $n = 0;
        ++$n;

        return new Article($title, "https://example.com/a-$n", $feed, $publicationDate);
    }
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec -T php php bin/phpunit tests/Article/Repository/ArticleRepositoryTest.php -v`
Expected: FAIL — `publishedToday()` doesn't exist.

- [ ] **Step 3: Implement `publishedToday()`**

In `src/Article/Repository/ArticleRepository.php`, next to `publishedQueryBuilder()`:

```php
/**
 * Articles publiés dans la langue demandée dont la date de publication tombe dans le jour
 * calendaire courant — alimente le bloc "Actu du jour" de l'accueil (`ArticleController::home()`),
 * qui ne pagine pas : un jour de publication n'a pas de "pages".
 *
 * @return list<Article>
 */
public function publishedToday(Language $language, int $limit = 16): array
{
    $today = new \DateTimeImmutable('today');

    return $this->betweenDates($this->publishedQueryBuilder($language), $today, $today->modify('+1 day'))
        ->setMaxResults($limit)
        ->getQuery()
        ->getResult();
}
```

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec -T php php bin/phpunit tests/Article/Repository/ArticleRepositoryTest.php -v`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add src/Article/Repository/ArticleRepository.php tests/Article/Repository/ArticleRepositoryTest.php
git commit -m "feat: add ArticleRepository::publishedToday for the home page"
```

---

## Task 2: Restructure `ArticleController::home()` and `home.html.twig`

**Files:**
- Modify: `src/Controller/ArticleController.php:24-44`
- Modify: `templates/public/home.html.twig`
- Modify: `translations/messages.fr.yaml`, `translations/messages.en.yaml` (`home:` block)
- Test: `tests/Controller/PublicPagesTest.php` (extend) or a new `tests/Controller/HomeControllerTest.php` — pick whichever keeps `PublicPagesTest` focused on its existing smoke-test role; a dedicated new file is cleaner since this task needs several specific assertions, not just a 200 check.

**Interfaces:**
- Consumes: `ArticleRepository::publishedToday()` (Task 1).
- Produces: `home.html.twig` renders, in order, the featured article, the "Aujourd'hui" grid (from `todayArticles`), the synthèses carousel (from `latestSyntheses`, unchanged data/logic), then the newsletter block.

- [ ] **Step 1: Write the failing tests**

```php
final class HomeControllerTest extends WebTestCase
{
    private ?EntityManagerInterface $entityManager = null;

    protected function tearDown(): void
    {
        if (null !== $this->entityManager) {
            $schemaTool = new SchemaTool($this->entityManager);
            $schemaTool->dropSchema($this->entityManager->getMetadataFactory()->getAllMetadata());
        }
        parent::tearDown();
    }

    public function testHomeShowsOnlyTodaysArticlesInOrderBeforeSyntheses(): void
    {
        $client = $this->bootClientWithSchema();
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $this->entityManager->persist($feed);
        $today = new Article("Titre d'aujourd'hui", 'https://example.com/today', $feed, new \DateTimeImmutable('today'));
        $today->setPublish(true);
        $old = new Article('Vieux titre', 'https://example.com/old', $feed, new \DateTimeImmutable('-10 days'));
        $old->setPublish(true);
        $this->entityManager->persist($today);
        $this->entityManager->persist($old);

        $country = new Country('SN', 'Sénégal', 'Senegal');
        $this->entityManager->persist($country);
        $weekStart = new \DateTimeImmutable('2026-11-24');
        $synthesis = Synthesis::forCountry($country, Language::FRENCH, $weekStart, $weekStart->modify('+7 days'));
        $synthesis->setContent('Synthèse Sénégal', 'Résumé', '<p>Corps</p>');
        $synthesis->publishAutomatically();
        $this->entityManager->persist($synthesis);

        $this->entityManager->flush();

        $client->request('GET', '/fr/');

        self::assertResponseIsSuccessful();
        $content = $client->getResponse()->getContent();
        self::assertStringContainsString("Titre d'aujourd'hui", $content);
        self::assertStringNotContainsString('Vieux titre', $content);
        self::assertStringNotContainsString('class="pagination"', $content);

        $todayPosition = strpos($content, "L'actualité du jour en continu"); // translations/messages.fr.yaml home.today_title
        $synthesesPosition = strpos($content, 'La semaine dernière'); // translations/messages.fr.yaml home.last_week_syntheses
        self::assertNotFalse($todayPosition);
        self::assertNotFalse($synthesesPosition);
        self::assertLessThan($synthesesPosition, $todayPosition);
    }

    public function testHomeWithNoArticlesTodayShowsEmptyStateNotAnError(): void
    {
        $client = $this->bootClientWithSchema();

        $client->request('GET', '/fr/');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun article', $client->getResponse()->getContent()); // translations/messages.fr.yaml article_list.empty — adjust to its exact wording when writing this test
    }

    public function testHomeIgnoresLeftoverPageQueryParam(): void
    {
        $client = $this->bootClientWithSchema();

        $client->request('GET', '/fr/?page=2');

        self::assertResponseIsSuccessful();
    }

    public function testFeaturedArticleStillAppearsEvenWhenNotFromToday(): void
    {
        $client = $this->bootClientWithSchema();
        $sponsoredFeed = new Feed('https://example.com/sponsored.xml', Language::FRENCH);
        $sponsoredFeed->setSponsored(true);
        $this->entityManager->persist($sponsoredFeed);
        $featured = new Article('Article sponsorisé ancien', 'https://example.com/sponsored', $sponsoredFeed, new \DateTimeImmutable('-5 days'));
        $featured->setPublish(true);
        $this->entityManager->persist($featured);
        $this->entityManager->flush();

        $client->request('GET', '/fr/');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Article sponsorisé ancien', $client->getResponse()->getContent());
    }

    private function bootClientWithSchema(): KernelBrowser
    {
        $client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());

        return $client;
    }
}
```

Fix the two marked-up assertions before committing: assert the real ordering by comparing `strpos()` of two strings that actually appear in the rendered page for the two sections (e.g. the translated "Aujourd'hui" eyebrow text from Step 3 below, versus the translated `home.last_week_syntheses` copy, only emitted when a synthesis exists in the fixture — add one, reusing the existing `Synthesis::forCountry()->setContent()->publishAutomatically()` pattern), and assert on the actual translated empty-state copy (check `translations/messages.fr.yaml`'s `article_list.empty` value) rather than the raw key.

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/HomeControllerTest.php -v`
Expected: FAIL — current template still shows the old paginated list and old articles.

- [ ] **Step 3: Update translations**

`translations/messages.fr.yaml`, `home:` block — replace `latest_articles` with:

```yaml
home:
    today_eyebrow: "Aujourd'hui"
    today_title: "L'actualité du jour en continu"
    last_week_syntheses: "La semaine dernière"
    see_all_syntheses: "Voir toutes les synthèses"
```

`translations/messages.en.yaml`, matching:

```yaml
home:
    today_eyebrow: "Today"
    today_title: "Today's news, as it happens"
    last_week_syntheses: "Last week"
    see_all_syntheses: "See all summaries"
```

(`home.latest_articles` had no other caller — confirmed by `grep -rn "home.latest_articles" templates src`, so this is a rename, not an addition alongside a dead key.)

- [ ] **Step 4: Update the controller**

`src/Controller/ArticleController.php`:

```php
private const HOME_ARTICLES_LIMIT = 16;

#[Route('/', name: 'app_home')]
public function home(Request $request, SynthesisRepository $synthesisRepository): Response
{
    $language = Language::from($request->getLocale());

    return $this->render('public/home.html.twig', [
        'featuredArticle' => $this->articleRepository->findLatestSponsored($language),
        'todayArticles' => $this->articleRepository->publishedToday($language, self::HOME_ARTICLES_LIMIT),
        'latestSyntheses' => $synthesisRepository->findLatestPublished($language),
    ]);
}
```

Remove `HOME_ARTICLES_PER_PAGE`, the `$queryBuilder`/`$page`/`$this->paginator->paginate(...)` lines, and the now-unused `$page` variable — `QueryPaginator` stays injected only if another action in this controller still needs it (`byFeed()`/`byKeyword()` do; keep the constructor property).

- [ ] **Step 5: Reorder and rewrite the template**

`templates/public/home.html.twig`: move the `latestSyntheses` carousel block (currently second) to after the articles section (now third), and replace the paginated-list include with a direct grid:

```twig
<section class="section">
    <div class="section-head">
        <span class="eyebrow">{{ 'home.today_eyebrow'|trans }}</span>
        <span class="section-title">{{ 'home.today_title'|trans }}</span>
    </div>
    {% if todayArticles|length == 0 %}
        <p class="empty-state">{{ 'article_list.empty'|trans }}</p>
    {% else %}
        <div class="card-grid cols-3">
            {% for article in todayArticles %}
                {{ m.article_card(article) }}
            {% endfor %}
        </div>
    {% endif %}
</section>

{% if latestSyntheses|default([])|length > 0 %}
    {# ...unchanged carousel markup, moved here... #}
{% endif %}
```

No new CSS classes — `card-grid cols-3` and `empty-state` already exist (used by `_article_list.html.twig`).

- [ ] **Step 6: Run tests to verify they pass**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/HomeControllerTest.php -v`
Expected: PASS.

- [ ] **Step 7: Run the full suite**

Run: `docker compose exec -T php php bin/phpunit`
Expected: all green, including `PublicPagesTest`'s existing home-page smoke test.

- [ ] **Step 8: Commit**

```bash
git add src/Controller/ArticleController.php templates/public/home.html.twig translations/messages.fr.yaml translations/messages.en.yaml tests/Controller/HomeControllerTest.php
git commit -m "feat: restructure home page around today's continuous news"
```
