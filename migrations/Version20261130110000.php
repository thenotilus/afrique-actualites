<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Deux index manquants, tous deux tapés en boucle par `app:classification:run` (toutes les 5
 * minutes, fenêtre glissante §10) et responsables d'un CPU cron qui grimpe avec la volumétrie :
 *
 * - `sf_article (created_at)` : {@see \App\Article\Repository\ArticleRepository::findCreatedSince()}
 *   fait un scan complet de la table à chaque tick pour isoler la fenêtre des 6 dernières heures.
 * - `sf_taxonomy (label, language)` : {@see \App\Taxonomy\Repository\TaxonomyRepository::findOneByLabelAndLanguage()}
 *   était jusqu'ici appelée une fois par token du lot (voir l'ancien
 *   `ClassificationService::classifyLanguageBatch()`, remplacé par une requête groupée dans le
 *   même correctif) et faisait un scan complet de `sf_taxonomy` à chaque appel.
 *
 * Contrainte unique plutôt que simple index sur `sf_taxonomy` : l'entité porte déjà
 * `#[UniqueEntity(['label', 'language'])]` côté validation applicative, jamais traduit en
 * contrainte DB — l'absence de verrou en base, combinée au N+1 ci-dessus, a laissé s'accumuler de
 * vrais doublons (ex. deux taxonomies « continue »/fr). Avant de poser la contrainte, cette
 * migration les fusionne : pour chaque groupe (label, language) en double, l'exemplaire conservé
 * est le plus abouti (validé > suggéré > archivé > rejeté, puis le plus ancien à égalité), les
 * rattachements articles↔taxonomie et articles↔mot-clé des doublons sont reportés dessus (`UPDATE
 * IGNORE`, les éventuels conflits de clé primaire — un article déjà rattaché aux deux doublons —
 * sont simplement ignorés), puis les doublons sont supprimés (la cascade `ON DELETE CASCADE` des
 * tables de jointure purge le reliquat).
 *
 * Avant cette fusion générique, un premier passage réécrit les libellés contenant encore un
 * ligature « œ »/« æ » (ex. « œuvre », « sœur ») vers leur forme décomposée « oe »/« ae » : ce
 * sont deux lettres Unicode à part entière, sans décomposition canonique, qu'une forme NFKD ne
 * touche pas (contrairement à « é ») — {@see \App\Classification\Pipeline\UnicodeNormalizer},
 * corrigée dans le même correctif, ne les laissait donc jamais converger vers un même token. Or le
 * collation par défaut de MySQL (`utf8mb4_0900_ai_ci`) les considère déjà équivalentes pour la
 * comparaison/unicité : sans ce passage, poser la contrainte expose immédiatement ce décalage
 * (tentative d'insertion d'« oeuvre » en conflit avec « œuvre » déjà en base), ce qui ferait
 * échouer `app:classification:run` en production dès qu'un article mentionne un des deux mots.
 * Réécrire d'abord les libellés fait retomber ce cas dans la fusion générique ci-dessus si un
 * doublon apparaît.
 *
 * Non réversible (fusion/réécriture de données) : `down()` ne fait que retirer les index.
 *
 * Écrite à la main comme la migration précédente (aucune base MySQL joignable depuis l'agent qui a
 * rédigé celle-ci pour générer un diff).
 */
final class Version20261130110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Fusionne les taxonomies en double puis ajoute un index sur sf_article.created_at et une contrainte unique sur sf_taxonomy (label, language)';
    }

    public function isTransactional(): bool
    {
        // Mélange tables temporaires + DML + DDL (un ALTER/CREATE INDEX MySQL commite
        // implicitement) : plus sûr de désactiver l'enrobage en transaction unique.
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE sf_taxonomy
            SET label = REPLACE(REPLACE(label, 'œ', 'oe'), 'æ', 'ae')
            WHERE label LIKE '%œ%' OR label LIKE '%æ%'
            SQL);

        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE tmp_taxonomy_rank AS
            SELECT
                id, label, language,
                ROW_NUMBER() OVER (
                    PARTITION BY label, language
                    ORDER BY CASE status
                        WHEN 'validated' THEN 1
                        WHEN 'suggested' THEN 2
                        WHEN 'archived' THEN 3
                        ELSE 4
                    END, id
                ) AS rn
            FROM sf_taxonomy
            SQL);

        // MySQL refuse qu'une table temporaire soit référencée deux fois dans la même requête
        // (erreur 1137 « Can't reopen table »), d'où deux tables distinctes plutôt qu'un
        // auto-jointure de `tmp_taxonomy_rank`.
        $this->addSql('CREATE TEMPORARY TABLE tmp_taxonomy_canonical AS SELECT id, label, language FROM tmp_taxonomy_rank WHERE rn = 1');
        $this->addSql('CREATE TEMPORARY TABLE tmp_taxonomy_duplicate AS SELECT id, label, language FROM tmp_taxonomy_rank WHERE rn > 1');

        $this->addSql(<<<'SQL'
            CREATE TEMPORARY TABLE tmp_taxonomy_merge AS
            SELECT d.id AS duplicate_id, c.id AS canonical_id
            FROM tmp_taxonomy_duplicate d
            JOIN tmp_taxonomy_canonical c ON c.label = d.label AND c.language = d.language
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE IGNORE sf_article_taxonomy at
            JOIN tmp_taxonomy_merge m ON at.taxonomy_id = m.duplicate_id
            SET at.taxonomy_id = m.canonical_id
            SQL);

        $this->addSql(<<<'SQL'
            UPDATE IGNORE sf_article_keyword ak
            JOIN tmp_taxonomy_merge m ON ak.taxonomy_id = m.duplicate_id
            SET ak.taxonomy_id = m.canonical_id
            SQL);

        $this->addSql(<<<'SQL'
            DELETE t FROM sf_taxonomy t JOIN tmp_taxonomy_merge m ON t.id = m.duplicate_id
            SQL);

        $this->addSql('DROP TEMPORARY TABLE tmp_taxonomy_merge');
        $this->addSql('DROP TEMPORARY TABLE tmp_taxonomy_duplicate');
        $this->addSql('DROP TEMPORARY TABLE tmp_taxonomy_canonical');
        $this->addSql('DROP TEMPORARY TABLE tmp_taxonomy_rank');

        $this->addSql('CREATE INDEX idx_article_created_at ON sf_article (created_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_taxonomy_label_language ON sf_taxonomy (label, language)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_article_created_at ON sf_article');
        $this->addSql('DROP INDEX uniq_taxonomy_label_language ON sf_taxonomy');
    }
}
