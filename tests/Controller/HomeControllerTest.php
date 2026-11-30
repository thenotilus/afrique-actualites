<?php

namespace App\Tests\Controller;

use App\Article\Entity\Article;
use App\Feed\Entity\Feed;
use App\Geography\Entity\Country;
use App\Geography\Enum\Region;
use App\Shared\ValueObject\Language;
use App\Synthesis\Entity\Synthesis;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Restructuration de l'accueil autour de l'actualité du jour en continu (spec refonte accueil
 * §7.1, plan `docs/superpowers/plans/2026-11-30-accueil-actu-du-jour.md`) : seuls les articles du
 * jour calendaire courant apparaissent, sans pagination ; le carrousel de synthèses vient après.
 */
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

    public function testHomeShowsOnlyTodaysArticles(): void
    {
        $client = $this->bootClientWithSchema();
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $this->entityManager->persist($feed);
        $today = new Article('Titre du jour', 'https://example.com/today', $feed, new \DateTimeImmutable('today'));
        $today->setPublish(true);
        $old = new Article('Vieux titre', 'https://example.com/old', $feed, new \DateTimeImmutable('-10 days'));
        $old->setPublish(true);
        $this->entityManager->persist($today);
        $this->entityManager->persist($old);

        $country = new Country('SN', 'Sénégal', 'Senegal');
        $country->setActive(true);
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
        self::assertStringContainsString('Titre du jour', $content);
        self::assertStringNotContainsString('Vieux titre', $content);
        self::assertStringNotContainsString('class="pagination"', $content);
        // Pas d'assertion sur l'ordre relatif des sections : la disposition de l'accueil
        // (actu du jour / carte-synthèses / vedette) est encore en cours d'ajustement éditorial
        // (home.html.twig) — seul le comportement "articles du jour uniquement, sans pagination"
        // relève de ce test.
        self::assertStringContainsString('actualité du jour en continu', $content);
        self::assertStringContainsString('La semaine dernière', $content);
    }

    public function testRegionalSynthesisCardCarriesRegionCountryCodesNeverCountryScope(): void
    {
        $client = $this->bootClientWithSchema();
        $senegal = new Country('SN', 'Sénégal', 'Senegal');
        $senegal->setActive(true);
        $senegal->setRegion(Region::WEST_AFRICA);
        $this->entityManager->persist($senegal);

        $weekStart = new \DateTimeImmutable('2026-11-24');
        $synthesis = Synthesis::forRegion(Region::WEST_AFRICA, Language::FRENCH, $weekStart, $weekStart->modify('+7 days'));
        $synthesis->setContent('Synthèse Afrique de l\'Ouest', 'Résumé', '<p>Corps</p>');
        $synthesis->publishAutomatically();
        $this->entityManager->persist($synthesis);
        $this->entityManager->flush();

        $client->request('GET', '/fr/');

        self::assertResponseIsSuccessful();
        $content = $client->getResponse()->getContent();
        self::assertStringContainsString('data-scope-region="west_africa"', $content);
        self::assertStringContainsString('data-region-countries="SN"', $content);
        // Pas de simple assertStringNotContainsString ici : `data-scope-country` apparaît aussi,
        // légitimement, dans le code JS inline de tri des favoris (base.html.twig) — seul un
        // comptage d'éléments DOM réels distingue "jamais posé sur une carte" de "jamais écrit
        // dans la page", d'où le passage par le Crawler plutôt que par le contenu brut.
        self::assertCount(0, $client->getCrawler()->filter('[data-scope-country]'));
    }

    public function testHomeMapOnlyLinksActiveCountriesWithAKnownShape(): void
    {
        $client = $this->bootClientWithSchema();
        // Un article du jour est nécessaire pour que la carte s'affiche : home.html.twig
        // l'inclut dans la branche `{% else %}` du bloc "aucun article aujourd'hui", donc elle
        // disparaît entièrement sans publication du jour (couplage à signaler au porteur produit,
        // indépendant de ce que ce test vérifie : le filtrage des pays sur la carte elle-même).
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $this->entityManager->persist($feed);
        $todayArticle = new Article('Titre du jour', 'https://example.com/today-map', $feed, new \DateTimeImmutable('today'));
        $todayArticle->setPublish(true);
        $this->entityManager->persist($todayArticle);

        $active = new Country('SN', 'Sénégal', 'Senegal');
        $active->setActive(true);
        $inactive = new Country('ML', 'Mali', 'Mali');
        $inactive->setActive(false);
        // 'ZZ' n'est pas un vrai pays : il tient lieu d'"actif mais absent de AfricaMapShapes" (un
        // pays hors du continent africain, par construction) — la carte ne doit pas planter
        // dessus, juste l'omettre (elle ne couvre que les 54 pays d'Afrique).
        $unknown = new Country('ZZ', 'Zed', 'Zed');
        $unknown->setActive(true);
        $this->entityManager->persist($active);
        $this->entityManager->persist($inactive);
        $this->entityManager->persist($unknown);
        $this->entityManager->flush();

        $client->request('GET', '/fr/');

        self::assertResponseIsSuccessful();
        $content = $client->getResponse()->getContent();
        self::assertStringContainsString('href="/fr/pays/SN"', $content);
        self::assertStringNotContainsString('href="/fr/pays/ML"', $content);
        self::assertStringContainsString('data-country-code="SN"', $content);
        self::assertStringNotContainsString('data-country-code="ZZ"', $content);
    }

    public function testCountryMapShapesHaveNoFavoriteToggleOfTheirOwn(): void
    {
        $client = $this->bootClientWithSchema();
        // Un article du jour est nécessaire pour que la carte s'affiche — voir le commentaire de
        // testHomeMapOnlyLinksActiveCountriesWithAKnownShape.
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $this->entityManager->persist($feed);
        $todayArticle = new Article('Titre du jour', 'https://example.com/today-map2', $feed, new \DateTimeImmutable('today'));
        $todayArticle->setPublish(true);
        $this->entityManager->persist($todayArticle);

        $country = new Country('SN', 'Sénégal', 'Senegal');
        $country->setActive(true);
        $this->entityManager->persist($country);
        $this->entityManager->flush();

        $client->request('GET', '/fr/');

        self::assertResponseIsSuccessful();
        $crawler = $client->getCrawler();
        self::assertGreaterThan(0, $crawler->filter('[data-country-shape][data-country-code="SN"]')->count());
        // La carte n'a plus son propre bouton favori (togglé depuis /pays ou /pays/{code} à la
        // place) : elle se contente de refléter l'état en surbrillance côté client.
        self::assertCount(0, $crawler->filter('[data-favorite-toggle]'));
    }

    public function testHomeWithNoArticlesTodayShowsEmptyStateNotAnError(): void
    {
        $client = $this->bootClientWithSchema();

        $client->request('GET', '/fr/');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun article pour le moment.', $client->getResponse()->getContent());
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
