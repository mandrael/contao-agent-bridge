<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * mandrael/contao-autolink: Begriffe mit regex=1 laufen im Frontend ungeprüft als preg_replace() über jeden Textknoten
 * jeder Seite. Ein Muster, das nicht kompiliert oder am Backtracking-Limit scheitert, leert den Text (preg_replace()
 * liefert NULL), und die Seite landet so im HTTP-Cache (docs/recherche/eigene-bundles-messung-2026-10-04.md, Abschnitt 2).
 * ReDoS ist nicht verlässlich erkennbar: Ergibt ein Schreibvorgang (auch agent:undo) regex=1 und ist der Begriff danach
 * vorgemerkt (published, stop leer oder in der Zukunft; start egal, ein zukünftiger Start wird später ohne Bridge aktiv),
 * muss das Muster kompilieren (sonst validation) und der Aufruf braucht --force (sonst denied). Geprüft wird, wenn regex oder
 * tag im Aufruf stehen oder der Begriff vorher nicht vorgemerkt war; reine Rücknahmen (ausblenden, stop vergangen) und
 * Änderungen anderer Felder an einem schon vorgemerkten Begriff bleiben frei. Aktiv nur, wenn die DCA von tl_autolink die
 * Felder regex und tag kennt.
 */
class AutolinkGuard
{
    public const TABLE = 'tl_autolink';

    public function active(string $table): bool
    {
        return self::TABLE === $table && isset($GLOBALS['TL_DCA'][self::TABLE]['fields']['regex'], $GLOBALS['TL_DCA'][self::TABLE]['fields']['tag']);
    }

    /**
     * @param array<string, mixed> $before gespeicherter Stand unter Sperre (beim Anlegen die frisch angelegte Zeile)
     * @param array<string, mixed> $submit Werte, die Contao speichern wird (nur geänderte, nach den save_callbacks)
     */
    public function assertWrite(string $table, array $before, array $submit, bool $force): void
    {
        if (!$this->active($table)) {
            return;
        }

        $row = $submit + $before;

        // Nur was nach dem Schreiben im Frontend laufen wird (jetzt oder nach dem Start), ist gefährlich; Zurücknehmen bleibt
        // ohne Prüfung. Geprüft wird, wenn der Begriff neu vorgemerkt wird oder regex/tag sich ändern.
        $changesPattern = \array_key_exists('regex', $submit) || \array_key_exists('tag', $submit);

        if (!self::pending($row) || (!$changesPattern && self::pending($before))) {
            return;
        }

        $this->assertRow($row, $force);
    }

    /**
     * Ist der Begriff veröffentlicht und nicht abgelaufen (published, stop leer oder > jetzt)? start zählt nicht: AutolinkListener
     * aktiviert den Begriff zum Start von selbst, ohne dass die Bridge noch einmal prüft.
     *
     * @param array<string, mixed> $row
     */
    private static function pending(array $row): bool
    {
        $stop = (int) ($row['stop'] ?? 0);

        return \in_array($row['published'] ?? null, [true, 1, '1'], true) && ($stop <= 0 || $stop > time());
    }

    /**
     * agent:undo: wiederhergestellte Begriffe (auch Kinder eines gelöschten Begriffs) wie neu geschriebene prüfen.
     *
     * @param list<array<string, mixed>> $rows Zeilen von tl_autolink aus dem Undo-Eintrag
     */
    public function assertRestore(array $rows, bool $force): void
    {
        foreach ($rows as $row) {
            $this->assertRow($row, $force);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function assertRow(array $row, bool $force): void
    {
        if (!\in_array($row['regex'] ?? null, [true, 1, '1'], true)) {
            return;
        }

        $tag = (string) ($row['tag'] ?? '');

        // Wie AutolinkListener::buildPattern() (contao-autolink 0.5.3) für Regex-Begriffe; die Modifikatoren i und s
        // ändern die Kompilierbarkeit nicht, u (UTF-8) schon. Leerer Text: das Muster läuft so kurz wie möglich; scheitert
        // es schon dort (Backtracking-, JIT-Limit), scheitert es im Frontend an jedem Textknoten.
        error_clear_last();

        if (false === @preg_match('@('.str_replace('@', '\@', $tag).')@u', '')) {
            $warning = (string) (error_get_last()['message'] ?? '');

            if (str_contains($warning, 'Compilation failed')) {
                throw new AgentException('validation', \sprintf('The regular expression of tl_autolink.tag does not compile (%s); the frontend would remove the text of every page.', preg_replace('/^preg_match\(\): /', '', $warning)), ['tag' => 'invalid regular expression']);
            }

            throw new AgentException('validation', \sprintf('The regular expression of tl_autolink.tag compiles but fails even on an empty text (%s); the frontend would remove the text of every page.', '' !== $warning ? preg_replace('/^preg_match\(\): /', '', $warning) : preg_last_error_msg()), ['tag' => 'regular expression fails']);
        }

        if (!$force) {
            throw new AgentException('denied', 'A tl_autolink term with regex runs as a regular expression over the text of every page; a slow pattern (catastrophic backtracking) also removes text, which cannot be detected reliably. Pass --force only if a human explicitly checked the pattern.', ['tag' => 'needs --force']);
        }
    }
}
