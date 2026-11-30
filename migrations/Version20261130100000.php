<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Index composite sur `sf_article (publish, language, publication_date)` : c'est exactement le
 * filtre + tri de `ArticleRepository::publishedQueryBuilder()`, point de départ commun des pages
 * publiques (accueil, pays, mot-clé, flux, recherche — voir son docblock), donc probablement la
 * cause la plus directe de lenteur sur ces listes à mesure que la table grossit. Écrite à la main
 * comme les migrations précédentes (aucune base MySQL joignable dans cet environnement de
 * développement pour générer un diff, voir `docs/architecture.md`).
 */
final class Version20261130100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Ajoute un index composite (publish, language, publication_date) sur sf_article pour accélérer les listes publiques';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_article_publish_language_pubdate ON sf_article (publish, language, publication_date)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_article_publish_language_pubdate ON sf_article');
    }
}
