<?php

namespace App\Tests\Controller;

use App\Article\Entity\Article;
use App\Feed\Entity\Feed;
use App\Shared\ValueObject\Language;
use App\Taxonomy\Entity\Taxonomy;
use App\User\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Cache des suggestions de recherche (§7.2c du document de design "Refonte de la page d'accueil :
 * actu du jour, carte pays, favoris, cache") : `/recherche/suggestions`, qui varie par requête
 * utilisateur et ne peut donc pas être caché en plein-page (voir `PublicPageCacheSubscriber`),
 * passe par un pool de cache dédié (`cache.page_data`) plutôt que de retaper la base à chaque frappe.
 */
final class SearchControllerTest extends WebTestCase
{
    private ?EntityManagerInterface $entityManager = null;
    private ?Taxonomy $keyword = null;

    protected function tearDown(): void
    {
        if (null !== $this->entityManager) {
            $schemaTool = new SchemaTool($this->entityManager);
            $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
            $schemaTool->dropSchema($metadata);
        }

        parent::tearDown();
    }

    public function testSuggestResponseIsServedFromCacheOnSecondIdenticalRequest(): void
    {
        $client = $this->bootClientWithSchema();
        $this->seedSampleData();

        $client->request('GET', '/fr/recherche/suggestions?q=economie');
        $first = $client->getResponse()->getContent();
        self::assertStringContainsString('economie', (string) $first);

        // Supprime la donnée sous-jacente sans invalider le cache, pour prouver que la seconde
        // réponse vient bien du cache plutôt que d'une requête fraîche (désormais vide).
        $this->entityManager->remove($this->keyword);
        $this->entityManager->flush();

        $client->request('GET', '/fr/recherche/suggestions?q=economie');
        self::assertSame($first, $client->getResponse()->getContent());
    }

    /**
     * Un caractère réservé PSR-6 (`{}()/\@:`) dans la requête ne doit jamais faire échouer l'appel
     * au cache : la clé dérivée (jamais la requête brute) doit rester valide quel que soit l'input.
     */
    public function testSuggestAcceptsAQueryWithCacheKeyReservedCharacters(): void
    {
        $client = $this->bootClientWithSchema();

        $client->request('GET', '/fr/recherche/suggestions?q='.urlencode('a/b@c{d}'));

        self::assertResponseIsSuccessful();
    }

    private function bootClientWithSchema(): KernelBrowser
    {
        $client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->createSchema($metadata);

        return $client;
    }

    private function seedSampleData(): void
    {
        $admin = new User('admin@afrique-actualites.com');
        $admin->setRoles([User::ROLE_ADMIN]);
        $this->entityManager->persist($admin);

        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $this->entityManager->persist($feed);

        $article = new Article('Un titre sur l\'économie', 'https://example.com/article-1', $feed, new \DateTimeImmutable('-1 day'));
        $article->setPublish(true);
        $this->entityManager->persist($article);

        $keyword = new Taxonomy('economie', Language::FRENCH);
        $keyword->validate($admin);
        $article->addKeyword($keyword);
        $this->entityManager->persist($keyword);
        $this->keyword = $keyword;

        $this->entityManager->flush();
    }
}
