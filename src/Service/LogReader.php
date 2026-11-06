<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Service;

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;

/**
 * Systemprotokoll (tl_log) für Agenten: neueste zuerst, Zeiten in Contaos Zeitzone. Text, URL und Benutzername werden
 * HTML- und URL-dekodiert und dann geschwärzt (Tokens, Signaturen, Schlüssel, Zugangsdaten, E-Mail- und IP-Adressen);
 * die Browserkennung erscheint nur als konfiguriertes Operator-Etikett dieses Bundles. record:list verweigert tl_log.
 * Nur lesend.
 */
class LogReader
{
    private const AGENT_PREFIX = 'contao-agent-bridge/';

    // Parameter- und Schlüsselnamen mit geheimen Werten (Teilwort genügt, z. B. api_key, client_secret, PHPSESSID, connect.sid).
    private const SECRET_NAME = '[\w.-]*(?:token|secret|key|hash|sig|auth|bearer|jwt|sess|sid|csrf|xsrf|code|pass|pw|nonce|ticket|state|otp|credential)[\w.-]*|rt';

    // Wert nach einem geheimen Namen: in Anführungszeichen (auch mit \" darin), als JSON-Liste oder -Objekt (eine Ebene)
    // oder bis zum nächsten Trennzeichen.
    private const SECRET_VALUE = '"(?:[^"\\\\]|\\\\.)*"?|\'(?:[^\'\\\\]|\\\\.)*\'?|\[[^\]]*\]?|\{[^}]*\}?|[^&#;\s,"\'<>(){}\[\]]*';

    // Namen, bei denen auch „name: wert“ ohne Anführungszeichen geschwärzt wird; bei allen anderen träfe das Prosa
    // („Session: abgelaufen“).
    private const STRICT_NAME = '[\w.-]*(?:token|secret|password|passwd|api[_-]?key|jwt|credential)[\w.-]*';

    /**
     * @param array<string, string> $operators Operator-Etikett => Backend-Benutzer (agent_bridge.operators)
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly array $operators,
    ) {
    }

    /**
     * @param array{operator?: string, action?: string, source?: string, since?: string, search?: string} $filters
     *
     * @return array<string, mixed>
     */
    public function list(array $filters, int $limit): array
    {
        // Setzt Contaos Zeitzone (timeZone) für --since und die Zeitangaben.
        $this->framework->initialize();

        $where = [];
        $params = [];

        foreach (['action', 'source'] as $column) {
            if (isset($filters[$column])) {
                $where[] = "$column = ?";
                $params[] = $filters[$column];
            }
        }

        if (isset($filters['operator'])) {
            $where[] = 'browser = ?';
            $params[] = self::AGENT_PREFIX.$filters['operator'];
        }

        if (isset($filters['since'])) {
            $where[] = 'tstamp >= ?';
            $params[] = (new \DateTimeImmutable($filters['since']))->getTimestamp();
        }

        if (isset($filters['search'])) {
            $where[] = 'text LIKE ?';
            $params[] = '%'.addcslashes($filters['search'], '%_\\').'%';
        }

        // Ohne Suche genügt ein Abruf. Mit Suche ist SQL-LIKE nur der Vorfilter auf dem rohen Text; entschieden wird auf dem
        // geschwärzten Text (matchesSearch), in Stapeln nach ID absteigend, bis limit+1 Treffer da sind oder die Zeilen enden.
        $batch = isset($filters['search']) ? 500 : $limit + 1;
        $rows = [];
        $last = null;

        do {
            $batchWhere = null === $last ? $where : [...$where, 'id < ?'];
            $batchRows = $this->connection->fetchAllAssociative(
                'SELECT id, tstamp, source, action, username, text, func, browser, uri, page FROM tl_log'.([] === $batchWhere ? '' : ' WHERE '.implode(' AND ', $batchWhere)).' ORDER BY id DESC LIMIT '.$batch,
                null === $last ? $params : [...$params, $last],
            );

            foreach ($batchRows as $row) {
                if (!isset($filters['search']) || self::matchesSearch((string) $row['text'], $filters['search'])) {
                    $rows[] = $row;
                }
            }

            $last = $batchRows[array_key_last($batchRows)]['id'] ?? null;
        } while (\count($batchRows) === $batch && \count($rows) <= $limit && isset($filters['search']));

        $entries = array_map(function (array $row): array {
            $operator = str_starts_with((string) $row['browser'], self::AGENT_PREFIX) ? substr((string) $row['browser'], \strlen(self::AGENT_PREFIX)) : null;

            return [
                'id' => (int) $row['id'],
                'time' => date('c', (int) $row['tstamp']),
                'source' => $row['source'],
                'action' => $row['action'],
                'username' => self::clean((string) $row['username']),
                // Nur konfigurierte Etiketten; eine fremde Browserkennung mit gleichem Präfix (oder ein entferntes
                // Etikett) erscheint nicht.
                'operator' => null !== $operator && \array_key_exists($operator, $this->operators) ? $operator : null,
                'text' => self::clean((string) $row['text']),
                'func' => $row['func'],
                'uri' => self::clean((string) $row['uri']),
                'page' => (int) $row['page'],
            ];
        }, \array_slice($rows, 0, $limit));

        return ['count' => \count($entries), 'more' => \count($rows) > $limit, 'entries' => $entries];
    }

    /**
     * Suche auf dem Text, den der Agent sieht: auf dem rohen Text ließe sich ein geschwärzter Wert über die Trefferzahl
     * erraten. Groß-/Kleinschreibung egal wie bei LIKE.
     */
    public static function matchesSearch(string $rawText, string $search): bool
    {
        return false !== mb_stripos(self::clean($rawText), $search);
    }

    /**
     * Contao speichert Text und URL HTML-kodiert (&quot;, &amp;), URLs zusätzlich prozentkodiert, Weiterleitungsziele
     * auch doppelt (redirect=%2Freset%3Ftoken%3D…). Bis zu dreimal dekodieren, damit die Schwärzung alles sieht, und vor
     * jeder Stufe schwärzen: Dekodierte Zeichen (%2F, %40) in Zugangsdaten verschöben sonst die Grenzen der Muster.
     */
    public static function clean(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        for ($i = 0; $i < 3; ++$i) {
            $text = self::redact($text);

            if (($decoded = rawurldecode($text)) === $text) {
                return $text;
            }

            $text = $decoded;
        }

        return self::redact($text);
    }

    /**
     * Datenbankmeldung „Duplicate entry '<Wert>' for key …“: der Wert kann ein Token sein und wird immer geschwärzt
     * (bis zum letzten „' for key“, ohne dieses bis zum Textende; lieber zu viel).
     */
    public static function withoutDuplicateValue(string $text): string
    {
        return (string) preg_replace("/(Duplicate entry ')(?:.*(?=' for key)|.*)/s", '$1[redacted]', $text);
    }

    /**
     * Schwärzt Werte geheimer Parameter (URL und Schlüssel-Wert-Paare), Zugangsdaten in URLs, E-Mail- und IP-Adressen.
     * Im Zweifel zu viel (z. B. Versionsnummern mit vier Teilen als [IP]).
     */
    public static function redact(string $text): string
    {
        $text = self::withoutDuplicateValue($text);

        // Kopfzeilen mit Zugangsdaten ganz, Bearer-Tokens auch frei im Text.
        $text = (string) preg_replace('/\b((?:proxy-)?authorization|(?:set-)?cookie)(\s*:\s*)[^\r\n]*/i', '$1$2***', $text);
        $text = (string) preg_replace('/\b(Bearer)\s+[^\s"\'<>,;]+/i', '$1 ***', $text);

        // Geheime Namen mit Wert, am Wortanfang: name=wert (auch ohne ?/& davor), "name": wert bzw. 'name' => wert und
        // name: "wert". Anführungszeichen bleiben stehen, damit JSON und PHP-Arrays lesbar bleiben.
        $mask = static fn (array $m): string => $m['keep'].match ($m['value'][0] ?? '') { '"' => '"***"', '\'' => "'***'", '[' => '[***]', '{' => '{***}', default => '***' };
        $quoted = '"(?:[^"\\\\]|\\\\.)*"?|\'(?:[^\'\\\\]|\\\\.)*\'?';

        foreach ([
            '/(?<keep>(?<![\w.-])(?:'.self::SECRET_NAME.')\s*=(?!>)\s*)(?<value>'.self::SECRET_VALUE.')/i',
            '/(?<keep>(?<![\w.-])(?<q>["\'])(?:'.self::SECRET_NAME.')\k<q>\s*(?:=>|:)\s*)(?<value>'.self::SECRET_VALUE.')/i',
            '/(?<keep>(?<![\w.-])(?:'.self::SECRET_NAME.')\s*(?:=>|:)\s*)(?<value>'.$quoted.')/i',
            '/(?<keep>(?<![\w.-])(?:'.self::STRICT_NAME.')\s*:\s*)(?<value>'.self::SECRET_VALUE.')/i',
            // Token in Meldungstext: Token "abc" …
            '/(?<keep>\btoken\s+)(?<value>'.$quoted.')/i',
        ] as $pattern) {
            $text = (string) preg_replace_callback($pattern, $mask, $text);
        }

        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://)[^/\s@]+@~i', '$1***@', $text);
        // Auch internationale Adressen: Contao protokolliert sie dekodiert (Idna::decodeEmail(), z. B. Registrierung).
        // Ungültiges UTF-8 lässt preg_replace() mit /u scheitern; dann bleibt nichts stehen.
        $text = (string) preg_replace('/[\p{L}\p{N}._%+-]+@(?:localhost\b|[\p{L}\p{N}.-]+\.\p{L}{2,})/iu', '[E-Mail]', $text);
        $text = (string) preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[IP]', $text);

        // IPv6 voll, mit „::“ verkürzt oder führend verkürzt (::1); Uhrzeiten (10:30:00) und PHP-Methoden
        // (DC_Table::create) bleiben stehen.
        return (string) preg_replace('/\b(?:[0-9a-f]{1,4}:){3,7}[0-9a-f]{1,4}\b|\b(?:[0-9a-f]{1,4}:){1,7}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?(?![\w:])|(?<![\w:])::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?(?![\w:])/i', '[IP]', $text);
    }
}
