<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentCliBundle\AgentException;

/**
 * Sprungmarken einer Seite, wie Contao sie rendert. Nur lesend.
 *
 * - Artikel immer: CSS-ID oder „article-<id>“ (ModuleArticle::compile()). Stehen mehrere sichtbare Artikel in einer
 *   Spalte (Controller::getArticle, multiMode) und zeigt einer nur den Teaser, gilt teaserCssID; seine Inhalte stehen
 *   dann nur auf der Artikelseite ({{article_url::<id>}}).
 * - Inhaltselemente nur mit eigener CSS-ID, auch verschachtelte; HTML-Elemente rendern keinen Wrapper und keine ID.
 * - Leere CSS-ID und „0“ zählen wie in Contao (empty()) als nicht gesetzt.
 */
class PageAnchors
{
    private const NO_WRAPPER = ['html', 'unfiltered_html'];

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function anchors(string $ref): array
    {
        $pages = ctype_digit($ref)
            ? $this->connection->fetchAllAssociative('SELECT id, alias, title FROM tl_page WHERE id = ?', [(int) $ref])
            : $this->connection->fetchAllAssociative('SELECT id, alias, title FROM tl_page WHERE alias = ?', [$ref]);

        if (1 !== \count($pages)) {
            throw new AgentException([] === $pages ? 'not_found' : 'invalid_input', [] === $pages ? 'Page not found.' : 'Alias is ambiguous, use the page ID.', [] === $pages ? [] : ['candidates' => implode(',', array_column($pages, 'id'))]);
        }

        $page = (int) $pages[0]['id'];
        $pageLink = '{{link_url::'.$page.'}}';
        $now = time();
        $anchors = [];
        $articles = $this->connection->fetchAllAssociative('SELECT id, title, inColumn, cssID, teaserCssID, showTeaser, published, start, stop FROM tl_article WHERE pid = ? ORDER BY sorting', [$page]);
        $visibleInColumn = array_count_values(array_map(static fn (array $a): string => (string) $a['inColumn'], array_filter($articles, static fn (array $a): bool => self::visible($a, $now))));

        // Je Artikel: wo stehen seine Inhaltselemente (Seite oder eigene Artikelseite) und sind sie sichtbar?
        $contentLink = [];
        $contentVisible = [];

        foreach ($articles as $article) {
            $visible = self::visible($article, $now);
            $teaser = $visible && $article['showTeaser'] && ($visibleInColumn[(string) $article['inColumn']] ?? 0) > 1;
            $id = (int) $article['id'];

            $anchors[] = [
                'anchor' => ($teaser ? self::cssId($article['teaserCssID']) : self::cssId($article['cssID'])) ?? 'article-'.$id,
                'kind' => 'article',
                'id' => $id,
                'title' => $article['title'],
                'column' => $article['inColumn'],
                'teaser' => $teaser,
                'visible' => $visible,
                'link' => $pageLink,
            ];

            $contentLink[$id] = $teaser ? '{{article_url::'.$id.'}}' : $pageLink;
            $contentVisible[$id] = $visible;
        }

        // Verschachtelte Elemente (z. B. Akkordeon, Slider) Ebene für Ebene; leerer ptable sind Altdaten unter Artikeln.
        $parents = array_keys($contentLink);
        $ptables = ['tl_article', ''];
        $link = $contentLink;
        $parentVisible = $contentVisible;

        while ([] !== $parents) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, pid, type, invisible, start, stop, headline, cssID FROM tl_content WHERE ptable IN (?) AND pid IN (?) ORDER BY pid, sorting',
                [$ptables, $parents],
                [ArrayParameterType::STRING, ArrayParameterType::INTEGER],
            );
            $nextLink = [];
            $nextVisible = [];

            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $nextLink[$id] = $link[(int) $row['pid']];
                $nextVisible[$id] = $parentVisible[(int) $row['pid']] && !$row['invisible'] && self::inPeriod($row, $now);

                if (\in_array($row['type'], self::NO_WRAPPER, true) || null === ($anchor = self::cssId($row['cssID']))) {
                    continue;
                }

                $headline = @unserialize((string) $row['headline'], ['allowed_classes' => false]);
                $anchors[] = [
                    'anchor' => $anchor,
                    'kind' => 'content',
                    'id' => $id,
                    'type' => $row['type'],
                    'headline' => \is_array($headline) ? ($headline['value'] ?? '') : (string) $row['headline'],
                    'visible' => $nextVisible[$id],
                    'link' => $nextLink[$id],
                ];
            }

            $parents = array_keys($nextLink);
            $ptables = ['tl_content'];
            $link = $nextLink;
            $parentVisible = $nextVisible;
        }

        foreach ($anchors as &$anchor) {
            $anchor['link'] .= '#'.$anchor['anchor'];
        }

        unset($anchor);

        // Gleiche ID auf derselben Zielseite ist ungültiges HTML; der Browser springt nur zur ersten.
        $counts = array_count_values(array_map(static fn (array $a): string => $a['link'], $anchors));

        return [
            'page' => ['id' => $page, 'alias' => $pages[0]['alias'], 'title' => $pages[0]['title']],
            'anchors' => $anchors,
            'duplicates' => array_map('strval', array_keys(array_filter($counts, static fn (int $count): bool => $count > 1))),
        ];
    }

    /**
     * Wie StringUtil::deserialize($value, true)[0] mit empty(): serialisiertes Array oder Altdaten als Text.
     */
    private static function cssId(string|null $value): string|null
    {
        $css = @unserialize((string) $value, ['allowed_classes' => false]);
        $id = trim((string) (\is_array($css) ? ($css[0] ?? '') : (false === $css && !str_starts_with((string) $value, 'a:') ? $value : '')));

        return '' === $id || '0' === $id ? null : $id;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function visible(array $row, int $now): bool
    {
        return (bool) $row['published'] && self::inPeriod($row, $now);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function inPeriod(array $row, int $now): bool
    {
        return ('' === (string) $row['start'] || (int) $row['start'] <= $now) && ('' === (string) $row['stop'] || (int) $row['stop'] > $now);
    }
}
