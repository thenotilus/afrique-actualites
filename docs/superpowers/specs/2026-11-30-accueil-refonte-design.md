# Refonte de la page d'accueil : actu du jour, carte pays, favoris, cache

Date : 2026-11-30
Statut : en attente d'approbation

## 1. Contexte et pourquoi

La page d'accueil est lente à charger, et s'aggrave avec le volume d'articles.
Indépendamment de la performance, l'accueil actuel (liste paginée générique
d'articles) ne met pas en valeur le produit éditorial différenciant du site :
les synthèses hebdomadaires par pays. L'objectif de ce projet est double :

- **Réorganiser l'accueil** autour de l'actualité du jour en continu (en
  premier, inchangé dans son principe) suivie d'un bloc immersif "synthèses
  par pays" avec une carte d'Afrique cliquable, et des favoris pays
  persistés côté client. Les articles plus anciens ne doivent plus
  apparaître sur l'accueil : ils restent accessibles via les archives/`
  recherche existantes (`/pays/{code}?view=archives`, `/recherche`).
- **Résoudre la lenteur** en mettant en place du cache, sans ajouter de
  nouvelle dépendance d'infrastructure.

Ordre de priorité visuelle validé avec le porteur produit : l'actualité du
jour en continu occupe le haut de page ; le bloc carte/synthèses vient
juste après.

Une maquette HTML interactive a été produite et validée (carte stylisée,
favoris fonctionnels, hiérarchie des blocs) avant la rédaction de ce
document — voir `## 9. Maquette` pour ce qu'elle couvre et ne couvre pas.

## 2. Objectifs

- Accueil nettement plus rapide (mesurable : temps de réponse, nombre de
  requêtes SQL), sans Redis/Memcached/CDN — l'infrastructure reste un
  serveur unique (Nginx + PHP-FPM + MySQL, déploiement Deployer).
- Nouvelle structure d'accueil : actu du jour (bornée au jour calendaire,
  sans pagination) puis bloc carte interactive + synthèses par pays.
- Carte d'Afrique cliquable, un marqueer par pays actif, menant à
  `/pays/{code}` (route existante).
- Favoris pays persistés en localStorage (pas de compte, pas de cookie
  serveur), utilisables depuis la carte, la grille `/pays` et la page
  `/pays/{code}`, mis en évidence sur la carte et remontés en priorité
  dans le bloc "Mes pays favoris" et dans le carrousel de synthèses.
- Les vieux articles disparaissent de l'accueil ; l'accès aux archives et à
  la recherche (déjà implémentés) n'est pas modifié.

## 3. Non-objectifs

- Pas de refonte du back-office, de la pipeline de crawl/classification, ou
  de la newsletter.
- Pas de compte utilisateur pour les favoris (pas de synchronisation
  multi-appareil) — explicitement demandé en localStorage/cookies.
- Pas de nouvelle infrastructure (Redis, Memcached, CDN, Varnish) : le cache
  repose sur ce que l'hébergement actuel permet nativement.
- Pas de moteur de recherche dédié (Elasticsearch, Meilisearch…) : la
  recherche actuelle (`ArticleRepository::bySearchQuery`) n'est pas
  modifiée par ce projet.
- Le tracé de la carte n'a pas besoin d'être cartographiquement parfait,
  seulement reconnaissable et correctement cliquable par pays.

## 4. Anti-objectifs

Ce qui ferait échouer ce projet même si le code "fonctionne" :

- Un cache qui affiche de l'actualité obsolète au-delà de quelques minutes,
  ou qui mélangerait les favoris d'un visiteur avec ceux d'un autre (le
  cache plein-page doit rester strictement anonyme/non personnalisé).
- Une carte illisible ou inutilisable au clic sur mobile.
- Une régression SEO ou d'accessibilité : les pays sur la carte doivent
  rester de vrais liens `<a href>` crawlables et navigables au clavier, pas
  uniquement des zones cliquables en JavaScript.
- Des favoris qui disparaissent sans que l'utilisateur comprenne pourquoi
  (il faut que l'UI indique qu'ils vivent dans le navigateur).

## 5. Contraintes

- Symfony (version courante du dépôt), Doctrine ORM, MySQL 8.
- Aucun bundler/framework JS : tout le front est CSS/JS vanilla inline dans
  les templates Twig (`templates/public/base.html.twig`) — la carte et les
  favoris suivent ce même style, aucune nouvelle dépendance front.
- Hébergement : un seul serveur (Nginx + PHP-FPM + MySQL), déployé via
  Deployer (`deploy.php`) — pas de Redis/Memcached disponible.
- Locales `fr`/`en`, déjà portées par le préfixe d'URL (`/{_locale}/...`) —
  pas de variation à gérer en plus pour le cache, la langue fait partie de
  l'URL.
- Aucune des pages concernées (accueil, `/pays`, `/pays/{code}` en lecture
  simple, `/syntheses`, `/synthese/{scope}/{semaine}`) n'a de
  personnalisation côté serveur **pour un visiteur anonyme (sans cookie de
  session)** — condition nécessaire au choix de cache plein-page retenu
  ci-dessous. Ce n'est en revanche pas vrai en général : `base.html.twig`
  affiche un en-tête différent pour un contributeur connecté (lien "Mes
  contributions"/"Déconnexion"), et une inscription à la newsletter
  (`NewsletterController::subscribe`) pose un message flash avant de
  rediriger vers l'accueil — les deux dépendent de la session. Voir §7.2(b)
  pour la règle qui évite que cet état fuite dans le cache plein-page.

## 6. Approches envisagées

### 6.1 Cache

| Option | Description | Compromis |
|---|---|---|
| A — Cache de requêtes | Symfony Cache (PSR-6, adaptateur fichier) autour des requêtes lourdes (accueil, pays, synthèses), invalidé à la publication. | Chirurgical, mais PHP/Twig tournent encore à chaque visite : économise la base, pas le rendu. |
| B — Cache HTTP plein-page | Kernel `HttpCache` intégré de Symfony (reverse-proxy local, store sur disque) servant la réponse HTML complète pour les GET anonymes des pages publiques. | Gain maximal (zéro PHP/DB sur un hit), possible ici car aucune personnalisation serveur sur ces pages. Nécessite d'activer le kernel décorateur et une invalidation ciblée. |
| C — Les deux combinés + index DB manquant | — | **Retenu.** L'index manquant (`sf_article (publish, language, publication_date)`) est la cause la plus probable de la lenteur actuelle et doit être corrigé quoi qu'il arrive ; B apporte le gain le plus net pour les pages publiques anonymes ; A reste utile pour ce que B ne couvre pas (recherche, suggestions). |

### 6.2 Carte interactive

| Option | Description | Compromis |
|---|---|---|
| A — SVG vanilla | Un marqueur HTML réel par pays, superposé à un fond SVG, stylé en CSS, clic → `/pays/{code}`. | Cohérent avec le style 100 % vanilla du site, aucune dépendance. Nécessite de sourcer/adapter un tracé Afrique en licence libre. |
| B — Librairie JS de cartographie | D3/topojson, jVectorMap, etc. | Plus de fonctionnalités (zoom, tooltips riches) mais introduit une dépendance front absente du reste du site. |
| C — Grille stylisée par région | Pas de carte géographique, vignettes groupées par `Region`. | Zéro risque technique mais ne répond pas à la demande explicite d'une carte immersive. |

**Retenu : A.** C'est ce qui a été demandé, et c'est cohérent avec le reste
du site.

### 6.3 Favoris

Demandés "cookies ou localStorage" — **retenu : localStorage**, plus simple
(aucun aller-retour serveur, aucune donnée personnelle à gérer côté
serveur) et suffisant puisqu'aucune synchronisation multi-appareil n'est
demandée.

## 7. Conception détaillée

### 7.1 Page d'accueil (`ArticleController::home`, `home.html.twig`)

- Nouvelle méthode de repository, par ex.
  `ArticleRepository::publishedToday(Language $language, int $limit = 16)` :
  filtre `publicationDate` sur le jour calendaire courant (minuit à minuit,
  heure du serveur), triée par date décroissante, **sans pagination**. Si
  le jour courant a trop peu d'articles pour remplir le bloc de façon
  satisfaisante, le développeur peut élargir à "aujourd'hui + hier" — voir
  §8 (laissé au développeur).
- `featuredArticle` (article sponsorisé) : logique actuelle conservée à
  l'identique.
- Nouvelles données pour le bloc carte/synthèses :
  - Liste des pays actifs : `CountryRepository::findActive()` (déjà
    existante, déjà utilisée par `/pays`).
  - Dernières synthèses publiées, toutes zones : `SynthesisRepository::
    findLatestPublished()` (déjà existante, déjà utilisée par l'accueil
    actuel pour le carrousel "la semaine dernière" — réutilisée telle
    quelle).
- Le tri "favoris d'abord" du carrousel de synthèses et la mise en
  évidence sur la carte se font **en JavaScript après le rendu** (relecture
  du localStorage, réordonnancement/stylage du DOM côté client) : le
  serveur ne connaît pas les favoris d'un visiteur, donc il n'y a pas de
  nouvelle route ni de paramètre serveur à ajouter pour ça — important pour
  que la page reste cacheable en plein-page (cf. §7.2).
- Repli régional (`Synthesis::getCountry()` à `null`, `getRegion()`
  renseigné, cf. `WeeklySelector`) : une synthèse de repli régional n'a pas
  un unique code pays. Chaque carte du carrousel porte donc soit
  `data-scope-country="{code}"` (synthèse de pays), soit
  `data-scope-region="{slug}" data-region-countries="{codes séparés par
  des virgules}"` (synthèse régionale, codes = tous les pays actifs de
  cette région). Le tri JS "favoris d'abord" promeut une carte régionale
  dès qu'un des pays favoris du visiteur fait partie de
  `data-region-countries`. La mise en évidence sur la carte, elle, ne
  dépend jamais de cette distinction : chaque marqueur pays est mis en
  évidence directement s'il est dans la liste de favoris, indépendamment
  de la synthèse (pays ou région) qui le concerne cette semaine-là.
- Template restructuré selon la maquette validée : bloc "Actu du jour"
  (vedette + grille, sans pagination) → bloc "Synthèses par pays" (carte +
  favoris + carrousel) → newsletter (`_newsletter.html.twig`, inchangé).

### 7.2 Cache

**(a) Index base de données.** Migration Doctrine ajoutant un index composite
sur `sf_article (publish, language, publication_date)` — c'est le
filtre+tri utilisé par `publishedQueryBuilder()`, donc par l'accueil, les
pages pays, mot-clé et flux. À mesurer après coup pour voir si les jointures
`MEMBER OF` (`byCountry`, `byKeyword`) ont aussi besoin d'un index dédié sur
les tables de liaison.

**(b) Cache HTTP plein-page.** Activer le kernel `HttpCache` intégré de
Symfony (classe `AppCache` décorant le kernel dans `public/index.php`,
recette standard Symfony, store sur disque local — pas de nouveau service)
pour les GET anonymes des routes : accueil, `/pays`, `/pays/{code}` (sans
query-string de recherche/archive — ces variantes restent non cachées ou
cachées séparément par leur URL complète, qui inclut déjà `?month=` /
`?view=`, donc aucune collision), `/syntheses`, `/synthese/{scope}/
{semaine}`. En-têtes `Cache-Control: public, s-maxage=<TTL>` posés par ces
contrôleurs. Pas de `Vary` nécessaire : la locale fait déjà partie de
l'URL (`/fr/...`, `/en/...`).

**Bascule connecté/anonyme.** Un visiteur connecté (contributeur) ou qui
vient de déclencher un message flash (ex. inscription à la newsletter,
§5) porte un cookie de session — c'est la condition qui distingue ces cas
des visiteurs anonymes. La règle retenue : une réponse n'est marquée
`Cache-Control: public, s-maxage=<TTL>` (donc éligible au cache
plein-page) que lorsque la requête **ne porte aucun cookie de session**
(`$request->cookies->has(<nom du cookie de session>)` à `false`, sans
jamais démarrer de session pour le vérifier). Dès qu'un cookie de session
est présent, la page est rendue normalement, sans passer par le cache —
comportement actuel inchangé pour ce sous-ensemble de trafic (contributeurs
connectés, visiteur qui vient de s'abonner), qui reste minoritaire face au
trafic anonyme que ce projet cherche à accélérer. Pas besoin d'ESI ni de
fragment séparé : c'est une vérification unique, centralisable dans un
petit event subscriber plutôt que répétée dans chaque contrôleur.

Invalidation ciblée plutôt qu'un TTL aveugle seul : un événement métier
"article publié" (déclenché au moment où `Article::publish` passe à
`true`) et "synthèse publiée" (passage à `SynthesisStatus::PUBLISHED`)
déclenchent l'invalidation, via l'API du store `HttpCache`
(`invalidate()`), des URLs concernées : l'accueil (fr + en), la page du
pays concerné, et les pages de synthèse concernées. Le store étant un
simple répertoire sur le disque du même serveur, cette invalidation est un
appel en process, sans réseau — faisable aussi bien depuis une commande CLI
(ingestion, classification) que depuis une action d'administration
(validation d'une synthèse dans EasyAdmin). Un TTL de secours court (ex. 5
minutes) complète l'invalidation ciblée, au cas où un déclencheur serait
manqué.

**(c) Cache de requêtes.** Symfony Cache (PSR-6, `TagAwareAdapter` sur
adaptateur fichier, nouveau pool dédié dans `config/packages/cache.yaml`,
par ex. `cache.page_data`) pour ce que (b) ne couvre pas : recherche et
suggestions (`/recherche`, `/recherche/suggestions`), qui varient par
requête utilisateur et ne sont donc pas cacheables en plein-page. Tags par
type de donnée (`articles`, `syntheses`) invalidés aux mêmes points que
(b).

### 7.3 Carte interactive

- Un fond SVG (décoratif, `aria-hidden="true"`) en licence libre
  (domaine public/CC0, par ex. un pack de type Natural Earth simplifié),
  adapté pour que chaque pays corresponde à un `data-country` avec le code
  ISO-2 utilisé par `countries.yaml`. À défaut d'un asset satisfaisant,
  construit à la main à partir de tracés ouverts.
- Par-dessus, un marqueur par pays **actif** (`Country::isActive()`),
  positionné en absolu : un vrai `<a href="/{locale}/pays/{code}">` (pas un
  `<div onclick>`) — navigable au clavier, crawlable, dégrade proprement
  sans JS.
- Une étoile de favori est un élément séparé (un `<button>`, pas un lien)
  superposé ou accolé au marqueur, togglant une classe visuelle
  (surbrillance) et persistant en localStorage.
- Un petit module JS vanilla partagé (ex. `favorites.js`, inline comme le
  reste du front) expose `isFavorite(code)` / `toggleFavorite(code)` et
  émet un événement custom pour que la carte, le bloc "Mes pays favoris",
  le carrousel de synthèses et la grille `/pays` se resynchronisent sans
  recharger la page.

### 7.4 Favoris — récapitulatif

- Stockage : `localStorage`, une seule clé (ex.
  `afrique-actualites:favorite-countries`), tableau de codes ISO-2.
- Points d'entrée pour (dé)favoriser : carte de l'accueil, grille `/pays`,
  page `/pays/{code}`.
- Effets : surbrillance sur la carte, remontée en premier dans "Mes pays
  favoris" (accueil) et dans l'ordre du carrousel de synthèses.
- Aucune donnée favoris ne transite vers le serveur ; aucun impact sur le
  cache plein-page (§7.2b).

## 8. Ce qui reste au développeur

- Le TTL exact du filet de sécurité (proposé : 5 minutes, à ajuster après
  mesure).
- Le fournisseur exact du tracé SVG Afrique (licence libre obligatoire).
- Le comportement de repli si le bloc "Actu du jour" est trop peu rempli un
  jour donné (élargir à J-1, ou accepter un bloc plus court ce jour-là).
- Le contenu exact d'un survol/focus sur un pays de la carte (nom seul, ou
  nom + une statistique courte).
- Organisation précise des fichiers CSS/JS ajoutés — suit les conventions
  déjà en place dans `base.html.twig`.

## 9. Maquette

Une maquette HTML interactive a été produite et validée avant ce document :
hiérarchie des blocs (actu du jour → carte/synthèses → newsletter), carte
cliquable avec panneau de détail, favoris fonctionnels (ajout/retrait,
état vide), carrousel de synthèses trié favoris-d'abord. Le tracé y est
volontairement stylisé (pas géographiquement précis) — seul le §7.3 ci-dessus
engage la version réelle. La maquette ne couvre pas le cache (non visible
dans une maquette statique) ni les index DB.

## 10. Risques et points de vigilance

- Un en-tête différent pour un contributeur connecté et un message flash
  après inscription newsletter dépendent bien de la session aujourd'hui
  (relevé en relecture du document) — traité par la règle "pas de cookie de
  session ⇒ éligible au cache" du §7.2(b). Toute évolution future de ces
  pages qui introduirait un autre état dépendant de la session devra
  passer par la même règle (ou en sortir explicitement de la liste des
  pages cachées).
- Mesurer avant/après (temps de réponse, nombre de requêtes SQL) pour
  valider le gain plutôt que de le supposer.
- S'assurer que l'invalidation ciblée (§7.2b) couvre bien tous les points
  où `publish` ou le statut d'une synthèse changent (ingestion,
  classification, actions d'administration), pas seulement le chemin
  principal.
