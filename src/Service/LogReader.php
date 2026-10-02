<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentCliBundle\Service;

use Contao\CoreBundle\Framework\ContaoFramework;
use Doctrine\DBAL\Connection;

/**
 * Systemprotokoll (tl_log) für Agenten: neueste zuerst, Zeiten in Contaos Zeitzone. Text, URL und Benutzername werden
 * HTML- und URL-dekodiert und dann geschwärzt (Tokens, Signaturen, Schlüssel, Zugangsdaten, E-Mail- und IP-Adressen);
 * die Browserkennung erscheint nur als Operator-Etikett dieses Bundles. record:list verweigert tl_log. Nur lesend.
 */
class LogReader
{
    private const AGENT_PREFIX = 'contao-agent-cli/';

    // Parameter- und Schlüsselnamen mit geheimen Werten (Teilwort genügt, z. B. api_key, client_secret, PHPSESSID).
    private const SECRET_NAME = '[\w.-]*(?:token|secret|key|hash|sig|auth|bearer|jwt|sess|csrf|code|pass|pw|nonce|ticket|state|otp|credential)[\w.-]*|rt';

    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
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

        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, tstamp, source, action, username, text, func, browser, uri, page FROM tl_log'.([] === $where ? '' : ' WHERE '.implode(' AND ', $where)).' ORDER BY id DESC LIMIT '.($limit + 1),
            $params,
        );

        $entries = array_map(static function (array $row): array {
            $operator = str_starts_with((string) $row['browser'], self::AGENT_PREFIX) ? substr((string) $row['browser'], \strlen(self::AGENT_PREFIX)) : null;

            return [
                'id' => (int) $row['id'],
                'time' => date('c', (int) $row['tstamp']),
                'source' => $row['source'],
                'action' => $row['action'],
                'username' => self::redact(self::decode((string) $row['username'])),
                // Nur Etiketten wie in der Operator-Zuordnung; eine fremde Browserkennung mit gleichem Präfix nicht.
                'operator' => null !== $operator && preg_match('/^[\w.-]{1,64}$/', $operator) ? $operator : null,
                'text' => self::redact(self::decode((string) $row['text'])),
                'func' => $row['func'],
                'uri' => self::redact(self::decode((string) $row['uri'])),
                'page' => (int) $row['page'],
            ];
        }, \array_slice($rows, 0, $limit));

        return ['count' => \count($entries), 'more' => \count($rows) > $limit, 'entries' => $entries];
    }

    /**
     * Contao speichert Text und URL HTML-kodiert (&quot;, &amp;), URLs zusätzlich prozentkodiert, Weiterleitungsziele
     * auch doppelt (redirect=%2Freset%3Ftoken%3D…). Bis zu dreimal dekodieren, damit die Schwärzung alles sieht.
     */
    public static function decode(string $text): string
    {
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        for ($i = 0; $i < 3 && ($decoded = rawurldecode($text)) !== $text; ++$i) {
            $text = $decoded;
        }

        return $text;
    }

    /**
     * Schwärzt Werte geheimer Parameter (URL und Schlüssel-Wert-Paare), Zugangsdaten in URLs, E-Mail- und IP-Adressen.
     * Im Zweifel zu viel (z. B. Versionsnummern mit vier Teilen als [IP]).
     */
    public static function redact(string $text): string
    {
        $text = (string) preg_replace('/([?&;#](?:'.self::SECRET_NAME.')=)[^&#\s"\'<>]*/i', '$1***', $text);
        $text = (string) preg_replace('/(["\']?\b(?:'.self::SECRET_NAME.')["\']?\s*(?:=>|:)\s*["\'])[^"\']*/i', '$1***', $text);
        $text = (string) preg_replace('~([a-z][a-z0-9+.-]*://)[^/\s@]+@~i', '$1***@', $text);
        $text = (string) preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[E-Mail]', $text);
        $text = (string) preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[IP]', $text);

        // IPv6 voll, mit „::“ verkürzt oder führend verkürzt (::1); Uhrzeiten (10:30:00) und PHP-Methoden
        // (DC_Table::create) bleiben stehen.
        return (string) preg_replace('/\b(?:[0-9a-f]{1,4}:){3,7}[0-9a-f]{1,4}\b|\b(?:[0-9a-f]{1,4}:){1,7}:(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?(?![\w:])|(?<![\w:])::(?:[0-9a-f]{1,4}(?::[0-9a-f]{1,4})*)?(?![\w:])/i', '[IP]', $text);
    }
}
