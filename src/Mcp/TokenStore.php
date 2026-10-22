<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp;

use Doctrine\DBAL\Connection;
use Mandrael\ContaoAgentBridgeBundle\AgentException;

/**
 * MCP-Zugangsschlüssel (tl_agent_bridge_token). Gespeichert wird nur SHA-256 und ein Präfix; der Klartext (256 Bit
 * Zufall) steht genau einmal in der Ausgabe von create. Schlüssel gibt es nur für Operatoren, deren Backend-Benutzer
 * Administrator ist: Lesebefehle der CLI prüfen keine Backend-Rechte (docs/grenzen.md), der Server prüft das bei jeder
 * Anfrage erneut.
 */
class TokenStore
{
    public const PREFIX = 'abm_';

    private const FORMAT = '/^abm_[A-Za-z0-9_-]{43}$/D';

    /**
     * @param array<string, string> $operators Operator-Etikett => Backend-Benutzer (agent_bridge.operators)
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly array $operators,
    ) {
    }

    /**
     * @return array{id: int, operator: string, prefix: string, expires: int, token: string}
     */
    public function create(string $operator, int $expires): array
    {
        $this->assertAdmin($operator);

        // Spalte int(10) unsigned
        if ($expires <= time() || $expires > 4294967295) {
            throw new AgentException('invalid_input', 'The expiry must lie in the future and fit the column.');
        }

        // assertAdmin() hat die Zeile gefunden; die Bindung an ID und Namen übersteht kein Umhängen des Etiketts.
        $username = $this->operators[$operator];
        $userId = (int) $this->connection->fetchOne('SELECT id FROM tl_user WHERE username = ?', [$username]);

        $token = self::PREFIX.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $prefix = substr($token, 0, 12);

        $this->connection->insert('tl_agent_bridge_token', [
            'operator' => $operator,
            'user_id' => $userId,
            'username' => $username,
            'token_hash' => hash('sha256', $token),
            'prefix' => $prefix,
            'expires' => $expires,
            'created' => time(),
        ]);

        return ['id' => (int) $this->connection->lastInsertId(), 'operator' => $operator, 'prefix' => $prefix, 'expires' => $expires, 'token' => $token];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $now = time();
        $rows = [];

        foreach ($this->connection->fetchAllAssociative('SELECT id, operator, username, prefix, expires, revoked, last_used, created FROM tl_agent_bridge_token ORDER BY id') as $row) {
            $rows[] = [
                'id' => (int) $row['id'],
                'operator' => $row['operator'],
                'user' => '' === (string) $row['username'] ? null : $row['username'],
                'prefix' => $row['prefix'],
                'status' => '' !== (string) $row['revoked'] ? 'revoked' : ((int) $row['expires'] <= $now ? 'expired' : 'active'),
                'expires' => self::utc((int) $row['expires']),
                'last_used' => 0 === (int) $row['last_used'] ? null : self::utc((int) $row['last_used']),
                'created' => self::utc((int) $row['created']),
            ];
        }

        return $rows;
    }

    public function revoke(int $id): void
    {
        if (false === $this->connection->fetchOne('SELECT id FROM tl_agent_bridge_token WHERE id = ?', [$id])) {
            throw new AgentException('not_found', \sprintf('Key %d does not exist.', $id));
        }

        $this->connection->update('tl_agent_bridge_token', ['revoked' => '1'], ['id' => $id]);
    }

    /**
     * Hash-Nachschlag, dann hash_equals; Ablauf, Widerruf und Benutzer werden bei jeder Anfrage geprüft.
     *
     * @return array{id: int, operator: string}|null
     */
    public function authenticate(string $bearer): array|null
    {
        if (!preg_match(self::FORMAT, $bearer)) {
            return null;
        }

        $hash = hash('sha256', $bearer);
        $row = $this->connection->fetchAssociative('SELECT id, operator, user_id, username, token_hash, expires, revoked, last_used FROM tl_agent_bridge_token WHERE token_hash = ?', [$hash]);

        if (false === $row || !hash_equals((string) $row['token_hash'], $hash) || '' !== (string) $row['revoked'] || (int) $row['expires'] <= time() || !$this->bound($row) || null !== $this->adminProblem((string) $row['operator'])) {
            return null;
        }

        // Höchstens einmal je Minute schreiben.
        if (time() - (int) $row['last_used'] >= 60) {
            $this->connection->update('tl_agent_bridge_token', ['last_used' => time()], ['id' => $row['id']]);
        }

        return ['id' => (int) $row['id'], 'operator' => (string) $row['operator']];
    }

    /**
     * Schlüssel gehört noch dem Benutzer, für den er ausgestellt wurde: das Etikett zeigt auf denselben Namen und es gibt
     * eine tl_user-Zeile mit genau dieser ID und diesem Namen (gelöscht und gleichnamig neu angelegt = andere ID).
     * Altzeilen ohne Bindung (user_id 0) lehnt es ab (fail-closed, neu ausstellen).
     *
     * @param array<string, mixed> $row
     */
    private function bound(array $row): bool
    {
        return (int) $row['user_id'] > 0
            && ($this->operators[(string) $row['operator']] ?? null) === (string) $row['username']
            && false !== $this->connection->fetchOne('SELECT id FROM tl_user WHERE id = ? AND username = ?', [(int) $row['user_id'], (string) $row['username']]);
    }

    public function assertAdmin(string $operator): void
    {
        if (null !== ($problem = $this->adminProblem($operator))) {
            throw new AgentException('denied', $problem);
        }
    }

    public function adminProblem(string $operator): string|null
    {
        $username = $this->operators[$operator] ?? null;

        if (null === $username) {
            return \sprintf('Operator "%s" is not allowed (agent_bridge.operators).', $operator);
        }

        $user = $this->connection->fetchAssociative('SELECT admin, disable, start, stop FROM tl_user WHERE username = ?', [$username]);
        $now = time();

        return match (true) {
            false === $user => \sprintf('The backend user of operator "%s" does not exist.', $operator),
            !empty($user['disable']) || (int) $user['start'] > $now || ((int) $user['stop'] > 0 && (int) $user['stop'] <= $now) => \sprintf('The backend user of operator "%s" is disabled or outside its active period.', $operator),
            '1' !== (string) $user['admin'] => \sprintf('The backend user of operator "%s" is not an administrator; MCP keys are only issued for administrators.', $operator),
            default => null,
        };
    }

    private static function utc(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $timestamp);
    }
}
