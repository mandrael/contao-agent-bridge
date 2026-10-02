<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\CoreBundle\Fragment\FragmentCompositor;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * Sprungmarken einer Seite, wie Contao sie rendert. Nur lesend.
 *
 * - Artikel immer: CSS-ID oder „article-<id>“ (ModuleArticle::compile()). Stehen mehrere sichtbare Artikel in einer
 *   Spalte (Controller::getArticle, multiMode) und zeigt einer nur den Teaser, gilt teaserCssID; seine Inhalte stehen
 *   dann nur auf der Artikelseite ({{article_url::<id>}}).
 * - Inhaltselemente nur mit CSS-ID, auch verschachtelte; HTML- und Schluss-Elemente (Akkordeon, Slider) rendern keinen
 *   Wrapper und keine ID. Alias- und Modul-Elemente ohne eigene CSS-ID übernehmen die des Ziels (ContentAlias.php:43,
 *   ContentModule.php:37). Nicht abgebildet: Kinder eines Alias auf ein Akkordeon (gerendert unter dem Alias).
 *   Kinder rendert Contao nur unter Typen mit verschachtelten Fragmenten (Akkordeon, Elementgruppe, Slider) und nur in
 *   deren erlaubten Typen (FragmentCompositor, Controller::getContentElement()).
 * - Leere CSS-ID und „0“ zählen wie in Contao (empty()) als nicht gesetzt.
 */
class PageAnchors
{
    private const NO_WRAPPER = ['html', 'unfiltered_html', 'accordionStop', 'sliderStop'];

    public function __construct(
        private readonly Connection $connection,
        private readonly FragmentCompositor $compositor,
    ) {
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
        // Wie Contaos Veröffentlichungsabfragen: auf die Minute abgerundet (Date::floorToMinute()).
        $now = time() - time() % 60;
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
                'anchor' => ($teaser ? self::teaserCssId($article['teaserCssID']) : self::cssId($article['cssID'])) ?? 'article-'.$id,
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

        // Verschachtelte Elemente Ebene für Ebene; leerer ptable sind Altdaten unter Artikeln. Je Elternteil: Link,
        // Sichtbarkeit und erlaubte Kindtypen ([] = alle).
        $link = $contentLink;
        $parentVisible = $contentVisible;
        $allowed = [];
        $ptables = ['tl_article', ''];

        while ([] !== $link) {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT id, pid, tstamp, type, invisible, start, stop, headline, cssID, cteAlias, module FROM tl_content WHERE ptable IN (?) AND pid IN (?) ORDER BY pid, sorting',
                [$ptables, array_keys($link)],
                [ArrayParameterType::STRING, ArrayParameterType::INTEGER],
            );
            $nextLink = [];
            $nextVisible = [];
            $nextAllowed = [];

            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $pid = (int) $row['pid'];

                if ([] !== ($allowed[$pid] ?? []) && !\in_array($row['type'], $allowed[$pid], true)) {
                    continue;
                }

                // Ungespeicherte Elemente (tstamp 0) rendert Contao nicht (ContentModel::findPublishedByPidAndTable(), #2708).
                $visible = $parentVisible[$pid] && !$row['invisible'] && 0 !== (int) $row['tstamp'] && self::inPeriod($row, $now);
                $identifier = 'contao.content_element.'.$row['type'];

                if ($this->compositor->supportsNesting($identifier)) {
                    $nextLink[$id] = $link[$pid];
                    $nextVisible[$id] = $visible;
                    $nextAllowed[$id] = $this->compositor->getAllowedTypes($identifier);
                }

                if (null === ($anchor = $this->renderedCssId($row))) {
                    continue;
                }

                $headline = @unserialize((string) $row['headline'], ['allowed_classes' => false]);
                $anchors[] = [
                    'anchor' => $anchor,
                    'kind' => 'content',
                    'id' => $id,
                    'type' => $row['type'],
                    'headline' => \is_array($headline) ? ($headline['value'] ?? '') : (string) $row['headline'],
                    'visible' => $visible,
                    'link' => $link[$pid],
                ];
            }

            $link = $nextLink;
            $parentVisible = $nextVisible;
            $allowed = $nextAllowed;
            $ptables = ['tl_content'];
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
     * CSS-ID, die Contao für ein Inhaltselement rendert, oder null.
     *
     * @param array<string, mixed> $row
     */
    private function renderedCssId(array $row): string|null
    {
        return $this->render($row)[1];
    }

    /**
     * Wie Contao ein Element rendert: [Wrapper mit ID?, CSS-ID]. Ein Alias rendert sein Ziel über
     * Controller::getContentElement() (ContentAlias.php:59), also auch Alias auf Alias oder Modul-Element; ein
     * Modul-Element das Modul (ContentModule.php:37). Die eigene CSS-ID ersetzt die des Ziels. Ohne Ziel rendert Contao
     * nichts; ponytail: mehr als fünf Stufen gelten als nicht gerendert (Contao selbst schützt nur vor Selbstverweisen).
     *
     * @param array<string, mixed> $row
     *
     * @return array{bool, string|null}
     */
    private function render(array $row, int $depth = 0): array
    {
        if (\in_array($row['type'], self::NO_WRAPPER, true)) {
            return [false, null];
        }

        $own = self::cssId($row['cssID']);

        if ('module' === $row['type']) {
            $module = $this->connection->fetchAssociative('SELECT type, cssID FROM tl_module WHERE id = ?', [(int) $row['module']]);

            // HTML-Module rendern nur ihren Inhalt (mod_html), ohne Wrapper und ID.
            return false === $module || \in_array($module['type'], self::NO_WRAPPER, true) ? [false, null] : [true, $own ?? self::cssId($module['cssID'])];
        }

        if ('alias' !== $row['type']) {
            return [true, $own];
        }

        $target = $depth < 5 ? $this->connection->fetchAssociative('SELECT type, cssID, cteAlias, module, invisible, start, stop FROM tl_content WHERE id = ?', [(int) $row['cteAlias']]) : false;

        // Das Ziel prüft beim Rendern seine eigene Sichtbarkeit (ContentElement::isHidden(), ohne Minutenrundung).
        if (false === $target || $target['invisible'] || !self::inPeriod($target, time())) {
            return [false, null];
        }

        [$wrapper, $css] = $this->render($target, $depth + 1);

        return $wrapper ? [true, $own ?? $css] : [false, null];
    }

    private static function teaserCssId(string|null $value): string|null
    {
        // ModuleArticle::compile(): die Teaser-ID gilt nur aus einem Paar [ID, Klasse], sonst article-<id>.
        $css = @unserialize((string) $value, ['allowed_classes' => false]);

        return \is_array($css) && 2 === \count($css) ? self::cssId($value) : null;
    }

    /**
     * Wie StringUtil::deserialize($value, true)[0] mit empty(): serialisiertes Array oder Altdaten als Text.
     */
    private static function cssId(string|null $value): string|null
    {
        $css = @unserialize((string) $value, ['allowed_classes' => false]);
        $id = (string) (\is_array($css) ? ($css[0] ?? '') : (false === $css && !str_starts_with((string) $value, 'a:') ? $value : ''));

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
