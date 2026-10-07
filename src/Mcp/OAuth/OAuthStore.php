<?php

declare(strict_types=1);

namespace Mandrael\ContaoAgentBridgeBundle\Mcp\OAuth;

use Doctrine\DBAL\Connection;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Mandrael\ContaoAgentBridgeBundle\Mcp\McpAudit;
use Mandrael\ContaoAgentBridgeBundle\Mcp\TokenStore;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Alle league-Repositories in einer Klasse (Spike O1). Grants in tl_agent_bridge_oauth, Codes/Access/Refresh in
 * tl_agent_bridge_oauth_token nur als SHA-256 der league-Kennung. Codes und Refresh-Tokens werden atomar verbraucht
 * (UPDATE … WHERE revoked=''), ein wiederverwendetes Refresh-Token widerruft den ganzen Grant.
 */
class OAuthStore implements ClientRepositoryInterface, AccessTokenRepositoryInterface, ScopeRepositoryInterface, AuthCodeRepositoryInterface, RefreshTokenRepositoryInterface
{
    public const SCOPE = 'mcp';

    private const CIMD_MAX = 65536;

    // Obergrenze wie bei den festen Schlüsseln (agent:mcp:token)
    public const MAX_GRANT_DAYS = 1826;

    /**
     * @param array<string, string> $operators   agent_bridge.operators
     * @param list<string>          $clientHosts erlaubte CIMD-Hosts (exakt, Kleinschreibung)
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly TokenStore $tokens,
        private readonly McpAudit $audit,
        private readonly HttpClientInterface $httpClient,
        private readonly CacheItemPoolInterface $cache,
        private readonly array $operators,
        private readonly array $clientHosts,
        private readonly int $grantDays,
    ) {
    }

    // ---- Client (CIMD) ----

    public function getClientEntity(string $clientIdentifier): ClientEntityInterface|null
    {
        $doc = $this->clientDocument($clientIdentifier);

        return null === $doc || '' === $clientIdentifier ? null : new OAuthClient($clientIdentifier, $doc['client_name'], $doc['redirect_uris']);
    }

    public function validateClient(string $clientIdentifier, string|null $clientSecret, string|null $grantType): bool
    {
        return false; // nur öffentliche Clients; league ruft das bei ihnen nicht auf
    }

    /**
     * URL-Regeln (nur https, Port 443, keine Userinfo, kein IP-Literal, Host exakt erlaubt), dann Abruf ohne private Ziele.
     *
     * @return array{client_name: string, redirect_uris: list<string>}|null
     */
    public function clientDocument(string $url): array|null
    {
        $u = parse_url($url);

        if (false === $u || 'https' !== ($u['scheme'] ?? null) || isset($u['user']) || isset($u['pass']) || isset($u['fragment']) || !isset($u['host']) || ($u['port'] ?? 443) !== 443 || '' === trim($u['path'] ?? '', '/')
            || false !== filter_var(trim($u['host'], '[]'), FILTER_VALIDATE_IP) || !\in_array($u['host'], $this->clientHosts, true)) {
            return null;
        }

        $item = $this->cache->getItem('agent_bridge_cimd_'.hash('sha256', $url));

        if ($item->isHit() && \is_array($doc = $item->get())) {
            /** @var array{client_name: string, redirect_uris: list<string>} $doc */
            return $doc;
        }

        try {
            $response = (new NoPrivateNetworkHttpClient($this->httpClient))->request('GET', $url, [
                'timeout' => 5,
                'max_redirects' => 0,
                'headers' => ['Accept' => 'application/json'],
                'on_progress' => static function (int $downloaded): void {
                    if ($downloaded > self::CIMD_MAX) {
                        throw new \RuntimeException('CIMD too large');
                    }
                },
            ]);

            if (200 !== $response->getStatusCode()) {
                return null;
            }

            $data = json_decode($response->getContent(), true, 16);
        } catch (\Throwable) {
            return null;
        }

        if (!\is_array($data) || ($data['client_id'] ?? null) !== $url || !\is_array($data['redirect_uris'] ?? null) || !array_is_list($data['redirect_uris'])) {
            return null;
        }

        $uris = array_values(array_filter($data['redirect_uris'], 'is_string'));

        if ([] === $uris || \count($uris) !== \count($data['redirect_uris'])) {
            return null;
        }

        $doc = ['client_name' => \is_string($data['client_name'] ?? null) ? mb_substr($data['client_name'], 0, 100) : '', 'redirect_uris' => $uris];
        $this->cache->save($item->set($doc)->expiresAfter(3600));

        return $doc;
    }

    // ---- Scopes ----

    public function getScopeEntityByIdentifier(string $identifier): ScopeEntityInterface|null
    {
        return \in_array($identifier, [self::SCOPE, 'offline_access'], true) ? new OAuthId($identifier) : null;
    }

    public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, string|null $userIdentifier = null, string|null $authCodeId = null): array
    {
        return [new OAuthId(self::SCOPE)];
    }

    // ---- Grants ----

    /**
     * @return non-empty-string öffentliche Grant-Kennung
     */
    public function createGrant(string $clientId, string $clientName, string $operator, int $userId, string $username, string $resource): string
    {
        if ($this->grantDays < 1 || $this->grantDays > self::MAX_GRANT_DAYS) {
            throw new \RuntimeException(\sprintf('agent_bridge.mcp.oauth.grant_days must be between 1 and %d.', self::MAX_GRANT_DAYS));
        }

        $grantId = bin2hex(random_bytes(16));
        $this->connection->insert('tl_agent_bridge_oauth', [
            'grant_id' => $grantId,
            'client_id' => $clientId,
            'client_name' => $clientName,
            'operator' => $operator,
            'user_id' => $userId,
            'username' => $username,
            'scopes' => self::SCOPE,
            'resource' => $resource,
            'created' => time(),
            'expires' => time() + $this->grantDays * 86400,
        ]);

        return $grantId;
    }

    /**
     * Grant gültig: nicht widerrufen, nicht abgelaufen, Client-Host weiter erlaubt, Etikett zeigt noch auf denselben
     * Benutzer (Name und ID), Benutzer aktiv und Administrator.
     *
     * @return array<string, mixed>|null
     */
    public function validGrant(string $grantId): array|null
    {
        $grant = $this->connection->fetchAssociative('SELECT * FROM tl_agent_bridge_oauth WHERE grant_id = ?', [$grantId]);

        if (false === $grant || '' !== (string) $grant['revoked'] || (int) $grant['expires'] <= time()
            || !\in_array(parse_url((string) $grant['client_id'], PHP_URL_HOST), $this->clientHosts, true)
            || ($this->operators[(string) $grant['operator']] ?? null) !== (string) $grant['username']
            || null !== $this->tokens->adminProblem((string) $grant['operator'])
            || false === $this->connection->fetchOne('SELECT id FROM tl_user WHERE id = ? AND username = ?', [(int) $grant['user_id'], (string) $grant['username']])) {
            return null;
        }

        return $grant;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listGrants(): array
    {
        $now = time();
        $rows = [];

        foreach ($this->connection->fetchAllAssociative('SELECT * FROM tl_agent_bridge_oauth ORDER BY id') as $row) {
            $rows[] = [
                'grant_id' => $row['grant_id'],
                'client_host' => parse_url((string) $row['client_id'], PHP_URL_HOST),
                'client_name' => $row['client_name'],
                'operator' => $row['operator'],
                'user' => $row['username'],
                'status' => '' !== (string) $row['revoked'] ? 'revoked' : ((int) $row['expires'] <= $now ? 'expired' : 'active'),
                'expires' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['expires']),
                'last_used' => 0 === (int) $row['last_used'] ? null : gmdate('Y-m-d\TH:i:s\Z', (int) $row['last_used']),
                'created' => gmdate('Y-m-d\TH:i:s\Z', (int) $row['created']),
            ];
        }

        return $rows;
    }

    public function grantExists(string $grantId): bool
    {
        return false !== $this->connection->fetchOne('SELECT id FROM tl_agent_bridge_oauth WHERE grant_id = ?', [$grantId]);
    }

    public function revokeGrant(string $grantId, string $reason): void
    {
        $this->connection->update('tl_agent_bridge_oauth_token', ['revoked' => '1'], ['grant_id' => $grantId]);

        if (1 === $this->connection->executeStatement("UPDATE tl_agent_bridge_oauth SET revoked = '1' WHERE grant_id = ? AND revoked = ''", [$grantId])) {
            $this->audit->log('oauth', \sprintf('grant %s revoked (%s)', $grantId, $reason));
        }
    }

    /**
     * Prüfung am MCP-Endpunkt.
     *
     * @return array{id: string, operator: string, scopes: list<string>}|null
     */
    public function authenticateAccess(string $bearer, string $resource): array|null
    {
        if (!preg_match('/^abo_[0-9a-f]{80}$/D', $bearer)) {
            return null;
        }

        $hash = hash('sha256', substr($bearer, 4));
        $row = $this->connection->fetchAssociative("SELECT token_hash, grant_id, expires, revoked FROM tl_agent_bridge_oauth_token WHERE token_hash = ? AND kind = 'access'", [$hash]);

        if (false === $row || !hash_equals((string) $row['token_hash'], $hash) || '' !== (string) $row['revoked'] || (int) $row['expires'] <= time()
            || null === ($grant = $this->validGrant((string) $row['grant_id'])) || $grant['resource'] !== $resource) {
            return null;
        }

        if (time() - (int) $grant['last_used'] >= 60) {
            $this->connection->update('tl_agent_bridge_oauth', ['last_used' => time()], ['grant_id' => $grant['grant_id']]);
        }

        // Der Scope wird im Controller geprüft (403 insufficient_scope statt 401).
        return ['id' => 'oauth:'.$grant['grant_id'], 'operator' => (string) $grant['operator'], 'scopes' => explode(' ', (string) $grant['scopes'])];
    }

    // ---- Access-Tokens ----

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, string|null $userIdentifier = null): AccessTokenEntityInterface
    {
        $token = new OAuthAccessToken();
        $token->setClient($clientEntity);

        foreach ($scopes as $scope) {
            $token->addScope($scope);
        }

        if (null !== $userIdentifier) {
            $token->setUserIdentifier($userIdentifier);
        }

        return $token;
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->insertToken('access', $accessTokenEntity->getIdentifier(), (string) $accessTokenEntity->getUserIdentifier(), $accessTokenEntity->getExpiryDateTime()->getTimestamp());
        // Aufräumen: Zeilen, die seit mehr als einem Tag abgelaufen sind
        $this->connection->executeStatement('DELETE FROM tl_agent_bridge_oauth_token WHERE expires < ?', [time() - 86400]);
    }

    public function revokeAccessToken(string $tokenId): void
    {
        $this->connection->update('tl_agent_bridge_oauth_token', ['revoked' => '1'], ['token_hash' => hash('sha256', $tokenId)]);
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return '' !== (string) $this->connection->fetchOne('SELECT revoked FROM tl_agent_bridge_oauth_token WHERE token_hash = ?', [hash('sha256', $tokenId)]);
    }

    // ---- Codes ----

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new OAuthAuthCode();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->insertToken('code', $authCodeEntity->getIdentifier(), (string) $authCodeEntity->getUserIdentifier(), $authCodeEntity->getExpiryDateTime()->getTimestamp());
    }

    public function revokeAuthCode(string $codeId): void
    {
        $this->connection->update('tl_agent_bridge_oauth_token', ['revoked' => '1'], ['token_hash' => hash('sha256', $codeId)]);
    }

    /**
     * Verbraucht den Code atomar; nur wer die Zeile selbst umschaltet, bekommt false. Danach Grant prüfen.
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        return null === $this->consume('code', $codeId);
    }

    // ---- Refresh-Tokens ----

    public function getNewRefreshToken(): RefreshTokenEntityInterface|null
    {
        return new OAuthRefreshToken();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $this->insertToken('refresh', $refreshTokenEntity->getIdentifier(), (string) $refreshTokenEntity->getAccessToken()->getUserIdentifier(), $refreshTokenEntity->getExpiryDateTime()->getTimestamp());
    }

    public function revokeRefreshToken(string $tokenId): void
    {
        $this->connection->update('tl_agent_bridge_oauth_token', ['revoked' => '1'], ['token_hash' => hash('sha256', $tokenId)]);
    }

    /**
     * Atomarer Verbrauch; ein schon verbrauchtes Refresh-Token (Replay, RFC 9700 4.14.2) widerruft den Grant.
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return null === $this->consume('refresh', $tokenId);
    }

    /**
     * @return non-empty-string|null Grant-Kennung, wenn das Token frisch war und der Grant gültig ist
     */
    private function consume(string $kind, string $id): string|null
    {
        $hash = hash('sha256', $id);
        $row = $this->connection->fetchAssociative('SELECT grant_id, revoked FROM tl_agent_bridge_oauth_token WHERE token_hash = ? AND kind = ?', [$hash, $kind]);

        if (false === $row) {
            return null;
        }

        if (1 !== $this->connection->executeStatement("UPDATE tl_agent_bridge_oauth_token SET revoked = '1' WHERE token_hash = ? AND kind = ? AND revoked = ''", [$hash, $kind])) {
            if ('refresh' === $kind) {
                $this->revokeGrant((string) $row['grant_id'], 'refresh token reused');
            }

            return null;
        }

        $grantId = (string) $row['grant_id'];

        return '' !== $grantId && null !== $this->validGrant($grantId) ? $grantId : null;
    }

    private function insertToken(string $kind, string $id, string $grantId, int $expires): void
    {
        $this->connection->insert('tl_agent_bridge_oauth_token', [
            'kind' => $kind,
            'token_hash' => hash('sha256', $id),
            'grant_id' => $grantId,
            'expires' => $expires,
        ]);
    }
}
