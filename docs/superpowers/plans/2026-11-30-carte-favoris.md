# Carte interactive & favoris pays Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add a clickable Africa map and client-side country favorites to the home page's synthèses block, the `/pays` grid, and `/pays/{code}`, with favorited countries highlighted on the map and promoted to the top of the synthèses carousel.

**Architecture:** A decorative background SVG with one real, absolutely-positioned `<a href="/pays/{code}">` per active country on top of it (crawlable, keyboard-navigable, degrades to a plain link list without CSS/JS). A single shared vanilla-JS module (`favorites.js`, loaded from `base.html.twig` like the site's existing carousel/nav-toggle script) owns `localStorage` and exposes `isFavorite`/`toggle`/`onChange`; it reads country codes and region membership from `data-*` attributes already present in the server-rendered markup, so the server never needs to know a visitor's favorites. This project has no JS test runner (vanilla JS, no Node/bundler — the existing carousel and search-suggest scripts have none either), so JS *behavior* is verified manually in a browser per task, while the PHP/Twig markup and data it depends on stays under the project's normal PHPUnit/WebTestCase coverage.

**Tech Stack:** Symfony/Twig for the markup, vanilla JS + `localStorage` for favorites — no new dependency, no bundler.

**Spec:** [docs/superpowers/specs/2026-11-30-accueil-refonte-design.md](../specs/2026-11-30-accueil-refonte-design.md) — §7.1 (favoris-first sort), §7.3, §7.4. Builds on top of the home page layout from `docs/superpowers/plans/2026-11-30-accueil-actu-du-jour.md` (run that plan first, or at minimum have its `home.html.twig` reorder already in place) — this plan only touches the synthèses block's internals, plus `/pays` and `/pays/{code}`.

## Global Constraints

- Favorites live only in `localStorage` (key `afrique-actualites:favorite-countries`, a JSON array of ISO-2 codes) — no cookie, no server-side storage, no new route (spec §6.3, §7.4).
- Every country marker is a real `<a href>`, never a `<div onclick>` — crawlable and keyboard-navigable (spec §4, §7.3).
- A region-level synthesis card (no single country) carries `data-region-countries` (comma-separated codes of that region's active countries) instead of a single `data-scope-country`, and is promoted in the favorites-first sort if *any* of those codes is favorited (spec §7.1, resolved during the design doc's builder-check).
- The map's background shape is stylized, not geographically precise (spec §6.2, §9) — exact per-country marker positions are calibrated against whichever SVG asset is actually sourced; this plan ships the 11 positions already validated in the mockup and leaves the remaining ~43 as an explicit, scoped step (Task 3), not an open-ended one.
- No JS test runner exists in this codebase — do not introduce one for this plan alone; follow the existing convention (manual browser verification for JS behavior, automated tests only for the PHP/Twig surface).

## Review Focus

- A region-level synthesis card (`Synthesis::getCountry()` is `null`) must render without a `data-scope-country` attribute and without crashing the macro — it gets `data-scope-region`/`data-region-countries` instead.
- An inactive country (`Country::isActive()` false) must never get a map marker or a `/pays/{code}` link, even if it has a row in `country_map_positions.php` — `CountryController::show()` 404s for it today, and a marker pointing at a 404 would be a real regression.
- A country with no entry yet in the position table (one of the ~43 not yet calibrated) must not break the map's rendering for every other country — it is simply skipped, not a fatal error.
- The favorites panel's empty state and the "no favorites" case for the carousel sort must both be real, correct states (not just "whatever happens to render when the array is empty"), since a first-time visitor starts with zero favorites.
- Removing the last favorite on the map must put the UI back in the exact same empty state a first-time visitor sees — favoriting/un-favoriting must be symmetric, not leave stale highlighting or stale chips behind.

---

## Task 1: Backend data support (region fallback + active countries for the map)

**Files:**
- Modify: `src/Geography/Repository/CountryRepository.php`
- Modify: `templates/public/_macros.html.twig:46-64` (`synthesis_card` macro)
- Test: `tests/Geography/Repository/CountryRepositoryTest.php` (new), extend `tests/Controller/SynthesisControllerTest.php` for the macro's new attributes

**Interfaces:**
- Produces: `CountryRepository::findActiveByRegion(Region $region): array` (`list<Country>`, active countries in that region, name-ordered like `findActive()`).
- Produces: `synthesis_card(synthesis)` now renders `data-scope-country="{{ synthesis.country.code }}"` when `synthesis.country` is set, else `data-scope-region="{{ synthesis.region.value }}" data-region-countries="{{ ... }}"` — a comma-joined list of `findActiveByRegion(synthesis.region)` codes. This requires passing that lookup into the template; see Step 3.

- [ ] **Step 1: Write the failing test**

```php
// tests/Geography/Repository/CountryRepositoryTest.php
public function testFindActiveByRegionReturnsOnlyActiveCountriesInThatRegion(): void
{
    $senegal = new Country('SN', 'Sénégal', 'Senegal');
    $senegal->setActive(true);
    $senegal->setRegion(Region::WEST_AFRICA);
    $inactiveMali = new Country('ML', 'Mali', 'Mali');
    $inactiveMali->setRegion(Region::WEST_AFRICA);
    $kenya = new Country('KE', 'Kenya', 'Kenya');
    $kenya->setActive(true);
    $kenya->setRegion(Region::EAST_AFRICA);
    foreach ([$senegal, $inactiveMali, $kenya] as $country) {
        $this->entityManager->persist($country);
    }
    $this->entityManager->flush();

    $codes = array_map(static fn (Country $c) => $c->getCode(), $this->entityManager->getRepository(Country::class)->findActiveByRegion(Region::WEST_AFRICA));

    self::assertSame(['SN'], $codes);
}
```

(Set up `$this->entityManager` with the same `SchemaTool` create/drop pattern as `ArticleRepositoryTest` from the previous plan.)

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T php php bin/phpunit tests/Geography/Repository/CountryRepositoryTest.php -v`
Expected: FAIL — method doesn't exist.

- [ ] **Step 3: Implement `findActiveByRegion()`**

```php
/** @return list<Country> */
public function findActiveByRegion(Region $region): array
{
    return $this->findBy(['active' => true, 'region' => $region], ['nameFr' => 'ASC']);
}
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T php php bin/phpunit tests/Geography/Repository/CountryRepositoryTest.php -v`
Expected: PASS.

- [ ] **Step 5: Update the `synthesis_card` macro**

`templates/public/_macros.html.twig`, the `<article>` tag opening `synthesis_card`:

```twig
{% macro synthesis_card(synthesis, regionCountryCodes) %}
    <article class="article-card synthesis-card"
        {% if synthesis.country %}data-scope-country="{{ synthesis.country.code }}"{% else %}data-scope-region="{{ synthesis.region.value }}" data-region-countries="{{ regionCountryCodes[synthesis.region.value]|default([])|join(',') }}"{% endif %}>
```

`regionCountryCodes` is a `{region_value: list<string>}` map the caller builds once per page (not per card) from `findActiveByRegion()`, to avoid one query per regional card. Every existing caller of `synthesis_card` (home's carousel, `synthesis_show.html.twig`'s `scopeOptions`, if it uses the macro) must now pass this second argument — grep for `m.synthesis_card(` and update each call site; where a page never shows regional cards, pass `{}`.

- [ ] **Step 6: Build the map in the controller(s) that call the macro**

Wherever `synthesis_card` is called with a list that may include regional synthèses (today, that's `ArticleController::home()`'s `latestSyntheses`), build `regionCountryCodes` once:

```php
$regionCountryCodes = [];
foreach (Region::cases() as $region) {
    $regionCountryCodes[$region->value] = array_map(
        static fn (Country $c) => $c->getCode(),
        $countryRepository->findActiveByRegion($region),
    );
}
```

Pass `regionCountryCodes` to the template alongside the existing variables.

- [ ] **Step 7: Extend the existing synthesis-card test coverage**

In `tests/Controller/SynthesisControllerTest.php` (or wherever a page rendering a regional card is already exercised — check first), add an assertion that a regional synthesis's rendered card carries `data-scope-region` and a non-empty `data-region-countries`, and never `data-scope-country`.

- [ ] **Step 8: Run the full suite**

Run: `docker compose exec -T php php bin/phpunit`
Expected: all green, including every other template that calls `synthesis_card` and now must pass the second argument.

- [ ] **Step 9: Commit**

```bash
git add src/Geography/Repository/CountryRepository.php templates/public/_macros.html.twig tests/Geography/Repository/CountryRepositoryTest.php tests/Controller/SynthesisControllerTest.php
git commit -m "feat: expose region membership for favorites-aware synthesis cards"
```

---

## Task 2: Shared `favorites.js` module

**Files:**
- Modify: `templates/public/base.html.twig` (add the module inside the existing `<script>` block, §885-1051)
- Test: `tests/Controller/PublicPagesTest.php` (extend — assert the module's marker is present in the rendered `<script>`)

**Interfaces:**
- Produces: global `window.AfriqueFavorites` with `isFavorite(code: string): boolean`, `toggle(code: string): boolean` (returns the new state), `list(): string[]`, `onChange(callback: (codes: string[]) => void): void`. Dispatches a `favorites:changed` `CustomEvent` on `document` with `detail: { codes }` whenever `toggle()` changes the stored set.

- [ ] **Step 1: Write the failing test**

```php
public function testHomePageLoadsTheFavoritesModule(): void
{
    $client = $this->bootClientWithSchema();
    $client->request('GET', '/fr/');

    self::assertStringContainsString('AfriqueFavorites', $client->getResponse()->getContent());
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/PublicPagesTest.php --filter testHomePageLoadsTheFavoritesModule -v`
Expected: FAIL.

- [ ] **Step 3: Implement the module**

Add inside `base.html.twig`'s existing `<script>` block, near the other self-contained features (the carousel setup, the nav-toggle):

```js
window.AfriqueFavorites = (function () {
    var STORAGE_KEY = 'afrique-actualites:favorite-countries';
    var listeners = [];

    function read() {
        try {
            var raw = localStorage.getItem(STORAGE_KEY);
            return raw ? JSON.parse(raw) : [];
        } catch (e) {
            return [];
        }
    }

    function write(codes) {
        try {
            localStorage.setItem(STORAGE_KEY, JSON.stringify(codes));
        } catch (e) {
            // localStorage unavailable (private mode, quota) — favorites just won't persist.
        }
        document.dispatchEvent(new CustomEvent('favorites:changed', { detail: { codes: codes } }));
    }

    return {
        isFavorite: function (code) { return read().indexOf(code) !== -1; },
        list: function () { return read(); },
        toggle: function (code) {
            var codes = read();
            var index = codes.indexOf(code);
            if (index === -1) { codes.push(code); } else { codes.splice(index, 1); }
            write(codes);
            return index === -1;
        },
        onChange: function (callback) {
            document.addEventListener('favorites:changed', function (e) { callback(e.detail.codes); });
        },
    };
})();
```

- [ ] **Step 4: Run test to verify it passes**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/PublicPagesTest.php --filter testHomePageLoadsTheFavoritesModule -v`
Expected: PASS.

- [ ] **Step 5: Manual verification (no automated JS runner — see Global Constraints)**

In a browser: open the home page, run `AfriqueFavorites.toggle('SN')` in the console, confirm `localStorage.getItem('afrique-actualites:favorite-countries')` becomes `["SN"]`, and that calling it again empties the array. Confirm a private/incognito window with storage blocked doesn't throw (the empty-state and all later tasks' UI must still render).

- [ ] **Step 6: Commit**

```bash
git add templates/public/base.html.twig tests/Controller/PublicPagesTest.php
git commit -m "feat: add shared localStorage-backed country favorites module"
```

---

## Task 3: The map + "Mes pays favoris" panel on the home page

**Files:**
- Create: `src/Geography/CountryMapPositions.php`
- Create: `templates/public/_country_map.html.twig`
- Modify: `src/Controller/ArticleController.php` (pass `mapCountries` to `home.html.twig`)
- Modify: `templates/public/home.html.twig` (insert the map + favorites panel next to the synthèses carousel, per the validated mockup layout)
- Modify: `translations/messages.fr.yaml`, `translations/messages.en.yaml`
- Test: `tests/Controller/HomeControllerTest.php` (extend, from the previous plan)

**Interfaces:**
- Consumes: `CountryRepository::findActive()` (existing), Task 1's `regionCountryCodes`.
- Produces: `CountryMapPositions::forCode(string $code): ?array` (`['x' => float, 'y' => float]`, percentages on a 0–100 square, or `null` if not yet calibrated).

- [ ] **Step 1: Write the failing test**

```php
public function testHomeMapOnlyLinksActiveCountries(): void
{
    $client = $this->bootClientWithSchema();
    $active = new Country('SN', 'Sénégal', 'Senegal');
    $active->setActive(true);
    $inactive = new Country('ML', 'Mali', 'Mali');
    $inactive->setActive(false);
    $this->entityManager->persist($active);
    $this->entityManager->persist($inactive);
    $this->entityManager->flush();

    $client->request('GET', '/fr/');

    self::assertResponseIsSuccessful();
    $content = $client->getResponse()->getContent();
    self::assertStringContainsString('href="/fr/pays/SN"', $content);
    self::assertStringNotContainsString('href="/fr/pays/ML"', $content);
}

public function testHomeMapSkipsAnActiveCountryWithNoCalibratedPosition(): void
{
    $client = $this->bootClientWithSchema();
    $calibrated = new Country('SN', 'Sénégal', 'Senegal');
    $calibrated->setActive(true);
    // 'ZZ' is not a real country, but it stands in for "active, no entry yet in
    // CountryMapPositions::POSITIONS" — the exact state ~43 real active countries start in.
    $uncalibrated = new Country('ZZ', 'Zed', 'Zed');
    $uncalibrated->setActive(true);
    $this->entityManager->persist($calibrated);
    $this->entityManager->persist($uncalibrated);
    $this->entityManager->flush();

    $client->request('GET', '/fr/');

    self::assertResponseIsSuccessful(); // must not 500 on the missing entry
    $content = $client->getResponse()->getContent();
    self::assertStringContainsString('data-country-code="SN"', $content);
    self::assertStringNotContainsString('data-country-code="ZZ"', $content);
}

public function testFavoritesPanelDefaultsToEmptyStateBeforeAnyJavaScriptRuns(): void
{
    $client = $this->bootClientWithSchema();

    $client->request('GET', '/fr/');

    $crawler = $client->getCrawler();
    self::assertCount(0, $crawler->filter('[data-favorites-empty][hidden]'));
    self::assertCount(1, $crawler->filter('[data-favorites-chips][hidden]'));
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/HomeControllerTest.php -v`
Expected: FAIL — no map or favorites panel rendered yet.

- [ ] **Step 3: Implement `CountryMapPositions`**

`src/Geography/CountryMapPositions.php`:

```php
final class CountryMapPositions
{
    /**
     * Pourcentages (0–100) sur le même repère que `_country_map.html.twig`'s SVG `viewBox`.
     * Les 11 premières valeurs reprennent la maquette déjà validée ; les ~43 pays actifs restants
     * doivent être calibrés une fois le tracé SVG réel choisi (§8 du document de design) — ajouter
     * leur entrée ici au fur et à mesure, jamais les deviner à l'aveugle.
     *
     * @var array<string, array{x: float, y: float}>
     */
    private const POSITIONS = [
        'MA' => ['x' => 22, 'y' => 10], 'EG' => ['x' => 68, 'y' => 16],
        'SN' => ['x' => 10, 'y' => 30], 'ML' => ['x' => 27, 'y' => 28],
        'NG' => ['x' => 33, 'y' => 46], 'CI' => ['x' => 18, 'y' => 46],
        'CM' => ['x' => 42, 'y' => 52], 'CD' => ['x' => 52, 'y' => 62],
        'ET' => ['x' => 72, 'y' => 42], 'KE' => ['x' => 68, 'y' => 56],
        'ZA' => ['x' => 50, 'y' => 90],
    ];

    public function forCode(string $code): ?array
    {
        return self::POSITIONS[$code] ?? null;
    }
}
```

- [ ] **Step 4: Build `_country_map.html.twig`**

```twig
{# Attend `countries` (list<App\Geography\Entity\Country>, actifs) et `positions`
   (App\Geography\CountryMapPositions). Un pays sans position calibrée est simplement omis. #}
<div class="country-map" data-country-map>
    <svg viewBox="0 0 100 100" aria-hidden="true" class="country-map__bg">
        <path d="M30,4 C45,2 60,4 68,9 C78,12 86,16 90,23 C94,30 92,36 85,38 C90,45 88,52 84,57 C88,64 86,71 80,77 C76,84 68,89 60,93 C54,95 50,97 46,96 C42,95 40,92 41,87 C34,85 28,82 25,77 C18,75 13,69 12,62 C6,59 4,52 7,45 C3,39 3,32 8,27 C5,21 7,14 14,11 C18,7 24,5 30,4 Z" fill="var(--green-soft-2)" stroke="var(--green-border)" stroke-width="1"></path>
    </svg>
    {% for country in countries %}
        {% set position = positions.forCode(country.code) %}
        {% if position %}
            <a href="{{ path('app_country_show', {code: country.code}) }}"
               class="country-map__marker"
               data-country-marker
               data-country-code="{{ country.code }}"
               style="left: {{ position.x }}%; top: {{ position.y }}%;">
                <span class="vlabel">{{ app.request.locale == 'en' ? country.nameEn : country.nameFr }}</span>
            </a>
        {% endif %}
    {% endfor %}
</div>
```

- [ ] **Step 5: Wire it into `ArticleController::home()`**

Add `CountryRepository $countryRepository` and `CountryMapPositions $mapPositions` to the constructor; pass `'countries' => $countryRepository->findActive()` and `'mapPositions' => $mapPositions` to the template.

- [ ] **Step 6: Assemble the home template per the validated mockup**

In `home.html.twig`, replace the plain `latestSyntheses` carousel section with the two-column layout from the mockup: map (`{% include 'public/_country_map.html.twig' with {countries: countries, positions: mapPositions} %}`) + a "Mes pays favoris" panel on one side, the existing carousel markup (now carrying `data-scope-*` attributes from Task 1) on the other. Reuse the `.card`, `.section-title`, `.eyebrow` classes already defined in `base.html.twig`; no new layout primitive beyond a two-column flex wrapper (`display:flex; gap:28px; flex-wrap:wrap`, matching the mockup).

The favorites panel is a static shell — Task 4 wires it up, this task only renders the container and its two mutually-exclusive states, exactly:

```twig
<div class="favorites-panel" data-favorites-panel>
    <div class="favorites-panel__title">{{ 'home.favorites_title'|trans }}</div>
    <p class="empty-state" data-favorites-empty>{{ 'home.favorites_empty'|trans }}</p>
    <div class="favorites-panel__chips" data-favorites-chips hidden></div>
</div>
```

`data-favorites-empty` and `data-favorites-chips` both exist in the markup at all times; Task 4's JS toggles their `hidden` attribute, it never creates or removes these two elements.

Add translation keys `home.map_caption`, `home.favorites_title`, `home.favorites_empty` to both locale files.

- [ ] **Step 7: Run tests to verify they pass**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/HomeControllerTest.php -v`
Expected: PASS.

- [ ] **Step 8: Manual verification**

Open the home page in a browser: confirm the map renders with at least the 11 seeded markers wherever matching active countries exist in the dev database, each a real link to its `/pays/{code}` page.

- [ ] **Step 9: Commit**

```bash
git add src/Geography/CountryMapPositions.php templates/public/_country_map.html.twig src/Controller/ArticleController.php templates/public/home.html.twig translations/messages.fr.yaml translations/messages.en.yaml tests/Controller/HomeControllerTest.php
git commit -m "feat: add the interactive country map and favorites panel to the home page"
```

---

## Task 4: Favorite toggling, favorites-first sort, and map highlighting

**Files:**
- Modify: `templates/public/base.html.twig` (extend the `favorites.js` block from Task 2)
- Modify: `templates/public/_country_map.html.twig` (add the star toggle button per marker)
- Modify: `templates/public/home.html.twig` (make the "Mes pays favoris" panel live, wire the carousel sort)
- Modify: `templates/public/country_index.html.twig`, `templates/public/country_show.html.twig` (star toggle)
- Modify: `translations/messages.fr.yaml`, `translations/messages.en.yaml`
- Test: `tests/Controller/HomeControllerTest.php`, `tests/Controller/PublicPagesTest.php` (extend — markup/attribute assertions only, per the Global Constraints note on JS testing)

**Interfaces:**
- Consumes: `window.AfriqueFavorites` (Task 2), `[data-country-marker]`/`[data-country-code]` (Task 3), `[data-scope-country]`/`[data-scope-region]`/`[data-region-countries]` (Task 1).

- [ ] **Step 1: Write the failing tests (markup surface only)**

```php
public function testCountryMapMarkersCarryAFavoriteToggleButton(): void
{
    // ... seed one active country, GET /fr/ ...
    self::assertStringContainsString('data-favorite-toggle', $client->getResponse()->getContent());
}

public function testFavoritesPanelShellIsPresentOnHomePage(): void
{
    $client = $this->bootClientWithSchema();
    $client->request('GET', '/fr/');

    self::assertStringContainsString('data-favorites-panel', $client->getResponse()->getContent());
}

public function testCountryShowPageHasAFavoriteToggle(): void
{
    // reuse the existing seeded country from PublicPagesTest::seedSampleData() or this file's own
    $client->request('GET', '/fr/pays/SN');

    self::assertStringContainsString('data-favorite-toggle', $client->getResponse()->getContent());
}
```

- [ ] **Step 2: Run tests to verify they fail**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/HomeControllerTest.php tests/Controller/PublicPagesTest.php -v`
Expected: FAIL.

- [ ] **Step 3: Add the toggle button to each surface**

`_country_map.html.twig`, inside each marker `<a>`: a sibling `<button type="button" class="country-map__fav" data-favorite-toggle data-country-code="{{ country.code }}" aria-pressed="false" aria-label="{{ 'country_index.add_favorite'|trans({'%country%': ...}) }}">★</button>` — a `<button>` beside the `<a>`, never nested inside it (a control inside a link is invalid and unreachable by itself on some assistive tech).

`country_index.html.twig`'s country grid entries and `country_show.html.twig`'s `.page-hero__lead`: the same `<button data-favorite-toggle data-country-code="{{ country.code }}">` pattern.

- [ ] **Step 4: Run tests to verify they pass**

Run: `docker compose exec -T php php bin/phpunit tests/Controller/HomeControllerTest.php tests/Controller/PublicPagesTest.php -v`
Expected: PASS.

- [ ] **Step 5: Implement the behavior (manual verification — see Global Constraints)**

Extend the `favorites.js` block in `base.html.twig`:

```js
function paintFavoriteButtons() {
    document.querySelectorAll('[data-favorite-toggle]').forEach(function (button) {
        var code = button.getAttribute('data-country-code');
        var active = AfriqueFavorites.isFavorite(code);
        button.setAttribute('aria-pressed', String(active));
        button.classList.toggle('is-favorite', active);
        var marker = document.querySelector('[data-country-marker][data-country-code="' + code + '"]');
        if (marker) { marker.classList.toggle('is-favorite', active); }
    });
}

function paintFavoritesPanel() {
    var panel = document.querySelector('[data-favorites-panel]');
    if (!panel) { return; }
    var codes = AfriqueFavorites.list();
    panel.querySelector('[data-favorites-empty]').hidden = codes.length > 0;
    var chips = panel.querySelector('[data-favorites-chips]');
    chips.hidden = codes.length === 0;
    chips.innerHTML = '';
    codes.forEach(function (code) {
        var marker = document.querySelector('[data-country-marker][data-country-code="' + code + '"]');
        var name = marker ? marker.querySelector('.vlabel').textContent : code;
        var chip = document.createElement('button');
        chip.type = 'button';
        chip.className = 'favorites-panel__chip';
        chip.textContent = '★ ' + name;
        chip.addEventListener('click', function () { AfriqueFavorites.toggle(code); });
        chips.appendChild(chip);
    });
}

function sortSynthesesByFavorite() {
    var track = document.querySelector('[data-carousel-track]');
    if (!track) { return; }
    var favorites = AfriqueFavorites.list();
    var isFavoriteCard = function (card) {
        var country = card.getAttribute('data-scope-country');
        if (country) { return favorites.indexOf(country) !== -1; }
        var region = (card.getAttribute('data-region-countries') || '').split(',');
        return region.some(function (code) { return favorites.indexOf(code) !== -1; });
    };
    Array.prototype.slice.call(track.children)
        .sort(function (a, b) { return (isFavoriteCard(b.querySelector('[data-scope-country],[data-scope-region]')) ? 1 : 0) - (isFavoriteCard(a.querySelector('[data-scope-country],[data-scope-region]')) ? 1 : 0); })
        .forEach(function (card) { track.appendChild(card); });
}

document.addEventListener('click', function (e) {
    var button = e.target.closest('[data-favorite-toggle]');
    if (button) { AfriqueFavorites.toggle(button.getAttribute('data-country-code')); }
});
AfriqueFavorites.onChange(function () { paintFavoriteButtons(); paintFavoritesPanel(); sortSynthesesByFavorite(); });
paintFavoriteButtons();
paintFavoritesPanel();
sortSynthesesByFavorite();
```

Adjust selectors to whatever exact class names Task 3 ended up using for the carousel's card wrapper (`.carousel__item`, per the existing `home.html.twig` markup) — the card carrying `data-scope-*` is nested one level inside it, hence the `.querySelector('[data-scope-country],[data-scope-region]')` lookup when sorting.

- [ ] **Step 6: Manual verification**

In a browser, on the home page: toggle a favorite from the map, confirm the matching marker gets a visible ring, the "Mes pays favoris" panel updates immediately (including the empty state when the last favorite is removed — Review Focus's symmetry check), and the synthèses carousel re-orders so that country's card (or its region's, if it only has a regional synthesis that week) moves first. Confirm the same toggle from `/pays` and from a country's own page reflects back on the home page's map after a reload (same `localStorage` key).

- [ ] **Step 7: Commit**

```bash
git add templates/public/base.html.twig templates/public/_country_map.html.twig templates/public/home.html.twig templates/public/country_index.html.twig templates/public/country_show.html.twig translations/messages.fr.yaml translations/messages.en.yaml tests/Controller/HomeControllerTest.php tests/Controller/PublicPagesTest.php
git commit -m "feat: favorite toggling, favorites-first synthesis sort, and map highlighting"
```
