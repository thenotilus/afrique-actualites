<?php

namespace App\Tests\Article\Repository;

use App\Article\Entity\Article;
use App\Article\Repository\ArticleRepository;
use App\Feed\Entity\Feed;
use App\Shared\ValueObject\Language;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ArticleRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private ArticleRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->repository = self::getContainer()->get(ArticleRepository::class);

        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->createSchema($metadata);
    }

    protected function tearDown(): void
    {
        $schemaTool = new SchemaTool($this->entityManager);
        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool->dropSchema($metadata);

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

        $titles = array_map(static fn (Article $a) => $a->getTitle(), $this->repository->publishedToday(Language::FRENCH));

        self::assertSame(["À minuit aujourd'hui"], $titles);
    }

    public function testPublishedTodayReturnsEmptyArrayWhenNothingPublishedToday(): void
    {
        self::assertSame([], $this->repository->publishedToday(Language::FRENCH));
    }

    public function testPublishedTodayExcludesUnpublishedAndOtherLanguageArticles(): void
    {
        $feed = new Feed('https://example.com/rss.xml', Language::FRENCH);
        $this->entityManager->persist($feed);
        $englishFeed = new Feed('https://example.com/rss-en.xml', Language::ENGLISH);
        $this->entityManager->persist($englishFeed);

        $today = new \DateTimeImmutable('today');
        $unpublished = $this->makeArticle($feed, 'Pas publié', $today);
        $this->entityManager->persist($unpublished);
        $otherLanguage = $this->makeArticle($englishFeed, 'English today', $today);
        $otherLanguage->setPublish(true);
        $this->entityManager->persist($otherLanguage);
        $this->entityManager->flush();

        self::assertSame([], $this->repository->publishedToday(Language::FRENCH));
    }

    private function makeArticle(Feed $feed, string $title, \DateTimeImmutable $publicationDate): Article
    {
        static $n = 0;
        ++$n;

        return new Article($title, "https://example.com/a-$n", $feed, $publicationDate);
    }
}
